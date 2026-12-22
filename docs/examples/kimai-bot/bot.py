import os
import re
import time
import threading
from collections import defaultdict
from datetime import datetime, timedelta
import requests
import telebot
from telebot.apihelper import ApiTelegramException
from telebot.types import ForceReply, InlineKeyboardButton, InlineKeyboardMarkup
from dotenv import load_dotenv

load_dotenv()

BOT_TOKEN = os.getenv("TELEGRAM_TOKEN")
ALLOWED_ID = int(os.getenv("ALLOWED_CHAT_ID", "0"))
KIMAI_URL = os.getenv("KIMAI_URL", "").rstrip("/")
KIMAI_TOKEN = os.getenv("KIMAI_TOKEN")

REMINDER_MAX_HOURS = float(os.getenv("REMINDER_MAX_HOURS", "4"))
REMINDER_WORK_END = os.getenv("REMINDER_WORK_END", "17:00")

bot = telebot.TeleBot(BOT_TOKEN)
HEADERS = {
    "Authorization": f"Bearer {KIMAI_TOKEN}",
    "Content-Type": "application/json",
    "Accept": "application/json",
}

# State sementara untuk input catatan & tracking notifikasi pengingat
PENDING_NOTE = {}
ALERTED_DURATION = set()
ALERTED_WORK_END = set()


def is_authorized(chat_id):
    return chat_id == ALLOWED_ID


import html


def esc_html(text):
    if text is None:
        return "-"
    return html.escape(str(text), quote=False)


def extract_api_error(resp, max_len=300, escape_html=False):
    """Ambil pesan error API polos; escape HTML hanya bila diminta (setelah pemotongan)."""
    messages = []
    try:
        data = resp.json()
    except Exception:
        data = None

    if isinstance(data, dict):
        errors = data.get("errors")
        if isinstance(errors, dict):
            top = errors.get("errors")
            if isinstance(top, list):
                messages.extend(str(x) for x in top if x)
            children = errors.get("children")
            if isinstance(children, dict):
                for child in children.values():
                    if isinstance(child, dict):
                        ce = child.get("errors")
                        if isinstance(ce, list):
                            messages.extend(str(x) for x in ce if x)
                        elif ce:
                            messages.append(str(ce))
        elif isinstance(errors, list):
            messages.extend(str(x) for x in errors if x)
        for key in ("message", "error", "detail"):
            val = data.get(key)
            if isinstance(val, list):
                messages.extend(str(x) for x in val if x)
            elif val:
                messages.append(str(val))
    elif isinstance(data, str) and data.strip():
        messages.append(data.strip())

    if not messages:
        raw = getattr(resp, "text", "") or ""
        raw = re.sub(r"<[^>]+>", " ", str(raw))
        raw = html.unescape(raw)
        messages.append(" ".join(raw.split()) or f"HTTP {getattr(resp, 'status_code', '?')}")

    seen = set()
    unique = []
    for msg in messages:
        clean = " ".join(str(msg).split())
        if clean and clean not in seen:
            seen.add(clean)
            unique.append(clean)

    text = "; ".join(unique) or "Tanpa pesan error"
    text = text[:max_len]
    return esc_html(text) if escape_html else text


def clip_popup(text, max_len=200):
    """Batasi popup answer_callback_query (plain text, maks 200 karakter)."""
    text = str(text)
    if len(text) <= max_len:
        return text
    return text[:max_len - 3] + "..."

def format_seconds(total_sec):
    total_sec = max(0, int(total_sec))
    h, rem = divmod(total_sec, 3600)
    m, s = divmod(rem, 60)
    return f"{h:02d}:{m:02d}:{s:02d}"


def calc_elapsed_seconds(begin_iso, end_iso=None):
    start_dt = datetime.fromisoformat(begin_iso)
    end_dt = datetime.fromisoformat(end_iso) if end_iso else datetime.now(start_dt.tzinfo)
    return max(0, int((end_dt - start_dt).total_seconds()))


def safe_edit(chat_id, message_id, text, reply_markup=None):
    try:
        bot.edit_message_text(
            text,
            chat_id=chat_id,
            message_id=message_id,
            parse_mode="HTML",
            reply_markup=reply_markup,
        )
    except ApiTelegramException as e:
        if "message is not modified" not in str(e):
            raise


def main_menu_markup():
    try:
        active = requests.get(f"{KIMAI_URL}/api/timesheets/active", headers=HEADERS, timeout=5).json()
        if not isinstance(active, list):
            active = []
    except Exception:
        active = []

    kb = InlineKeyboardMarkup(row_width=2)
    if active and isinstance(active[0], dict) and "id" in active[0]:
        kb.add(
            InlineKeyboardButton("🔀 Ganti Tugas", callback_data="pick_proj"),
            InlineKeyboardButton("⏹️ Stop Timer", callback_data=f"stop:{active[0]['id']}"),
        )
        kb.add(
            InlineKeyboardButton("⏱️ Cek Status", callback_data="status"),
            InlineKeyboardButton("📊 Rekap", callback_data="rekap:today"),
        )
    else:
        kb.add(
            InlineKeyboardButton("▶️ Mulai Timer", callback_data="pick_proj"),
            InlineKeyboardButton("⏱️ Cek Status", callback_data="status"),
        )
        kb.add(InlineKeyboardButton("📊 Rekap Jam Kerja", callback_data="rekap:today"))
    return kb


def stop_all_active():
    """Hentikan semua timer aktif; kembalikan tuple (stopped, failed)."""
    active = requests.get(f"{KIMAI_URL}/api/timesheets/active", headers=HEADERS, timeout=10).json()
    stopped = []
    failed = []
    for rec in active:
        rec_id = rec["id"]
        dur_str = format_seconds(calc_elapsed_seconds(rec["begin"]))
        resp = requests.patch(f"{KIMAI_URL}/api/timesheets/{rec_id}/stop", headers=HEADERS, timeout=10)
        if resp.status_code == 200:
            stopped.append((rec_id, dur_str))
        else:
            failed.append((rec_id, dur_str, resp.status_code, extract_api_error(resp)))
    return stopped, failed


def build_status_view(banner=""):
    res = requests.get(
        f"{KIMAI_URL}/api/timesheets/active",
        params={"full": "true"},
        headers=HEADERS,
        timeout=10,
    ).json()

    prefix = f"{banner}\n\n" if banner else ""
    if not res:
        return f"{prefix}Tidak ada timer yang sedang berjalan.", main_menu_markup()

    rec = res[0]
    durasi = format_seconds(calc_elapsed_seconds(rec["begin"]))
    proj_name = esc_html(rec["project"]["name"] if isinstance(rec.get("project"), dict) else f"ID {rec.get('project')}")
    act_name = esc_html(rec["activity"]["name"] if isinstance(rec.get("activity"), dict) else f"ID {rec.get('activity')}")
    desc = esc_html(rec.get("description") or "-")

    teks = (
        f"{prefix}🟢 <b>Timer Sedang Berjalan</b>\n"
        f"• Project: <b>{proj_name}</b>\n"
        f"• Activity: <b>{act_name}</b>\n"
        f"• Durasi: <code>{durasi}</code>\n"
        f"• Catatan: {desc}"
    )
    kb = InlineKeyboardMarkup(row_width=2)
    kb.add(
        InlineKeyboardButton("🔄 Refresh", callback_data="status"),
        InlineKeyboardButton("✏️ Catatan", callback_data=f"note:{rec['id']}"),
    )
    kb.add(
        InlineKeyboardButton("⏹️ Stop Timer", callback_data=f"stop:{rec['id']}"),
        InlineKeyboardButton("🔀 Ganti Tugas", callback_data="pick_proj"),
    )
    kb.add(
        InlineKeyboardButton("📊 Rekap", callback_data="rekap:today"),
        InlineKeyboardButton("🏠 Menu", callback_data="menu"),
    )
    return teks, kb


def build_rekap_view(period="today"):
    now = datetime.now()
    if period == "week":
        start_dt = (now - timedelta(days=now.weekday())).replace(hour=0, minute=0, second=0, microsecond=0)
        judul = f"🗓️ <b>Rekap Minggu Ini</b> (<code>{start_dt.strftime('%d/%m')}</code> – <code>{now.strftime('%d/%m/%Y')}</code>)"
    else:
        start_dt = now.replace(hour=0, minute=0, second=0, microsecond=0)
        judul = f"📅 <b>Rekap Hari Ini</b> (<code>{now.strftime('%d/%m/%Y')}</code>)"

    params = {
        "begin": start_dt.strftime("%Y-%m-%dT%H:%M:%S"),
        "end": now.strftime("%Y-%m-%dT%H:%M:%S"),
        "full": "true",
        "size": 250,
    }
    records = requests.get(f"{KIMAI_URL}/api/timesheets", params=params, headers=HEADERS, timeout=10).json()

    total_sec = 0
    grouped = defaultdict(int)
    has_running = False

    for r in records:
        sec = calc_elapsed_seconds(r["begin"], r.get("end"))
        if not r.get("end"):
            has_running = True
        total_sec += sec
        p_name = r["project"]["name"] if isinstance(r.get("project"), dict) else f"Project {r.get('project')}"
        a_name = r["activity"]["name"] if isinstance(r.get("activity"), dict) else f"Activity {r.get('activity')}"
        grouped[(p_name, a_name)] += sec

    lines = [judul, f"Total Durasi: <b>{format_seconds(total_sec)}</b> ({len(records)} sesi)"]
    if has_running:
        lines.append("_(termasuk timer yang masih berjalan)_")
    lines.append("")

    if not grouped:
        lines.append("Belum ada catatan waktu pada periode ini.")
    else:
        for (p_name, a_name), sec in sorted(grouped.items(), key=lambda x: x[1], reverse=True):
            lines.append(f"• <b>{esc_html(p_name)}</b> — {esc_html(a_name)}: <code>{format_seconds(sec)}</code>")

    kb = InlineKeyboardMarkup(row_width=2)
    kb.add(
        InlineKeyboardButton("📅 Hari Ini", callback_data="rekap:today"),
        InlineKeyboardButton("🗓️ Minggu Ini", callback_data="rekap:week"),
    )
    kb.add(
        InlineKeyboardButton("⏱️ Cek Status", callback_data="status"),
        InlineKeyboardButton("🏠 Menu Utama", callback_data="menu"),
    )
    return "\n".join(lines), kb


# --- Command Handlers ---

@bot.message_handler(commands=["start", "help", "menu"])
def cmd_menu(message):
    if not is_authorized(message.chat.id):
        return
    PENDING_NOTE.pop(message.chat.id, None)
    teks = (
        "<b>Kimai Remote Control v2</b>\n"
        "Pilih aksi lewat tombol di bawah, atau gunakan:\n"
        "• <code>/status</code> — Pantau &amp; ubah catatan timer aktif\n"
        "• <code>/rekap</code> — Ringkasan durasi kerja harian &amp; mingguan\n"
        "• <code>/mulai &lt;project_id&gt; &lt;activity_id&gt; [catatan]</code> — Quick-switch timer"
    )
    bot.send_message(message.chat.id, teks, parse_mode="HTML", reply_markup=main_menu_markup())


@bot.message_handler(commands=["status"])
def cmd_status(message):
    if not is_authorized(message.chat.id):
        return
    teks, kb = build_status_view()
    bot.send_message(message.chat.id, teks, parse_mode="HTML", reply_markup=kb)


@bot.message_handler(commands=["rekap"])
def cmd_rekap(message):
    if not is_authorized(message.chat.id):
        return
    teks, kb = build_rekap_view("today")
    bot.send_message(message.chat.id, teks, parse_mode="HTML", reply_markup=kb)


@bot.message_handler(commands=["batal"])
def cmd_cancel(message):
    if not is_authorized(message.chat.id):
        return
    if PENDING_NOTE.pop(message.chat.id, None) is not None:
        teks, kb = build_status_view(banner="↩️ Input catatan dibatalkan.")
        bot.send_message(message.chat.id, teks, parse_mode="HTML", reply_markup=kb)
    else:
        bot.reply_to(message, "Tidak ada aksi yang sedang dibatalkan.")


@bot.message_handler(commands=["stop"])
def cmd_stop(message):
    if not is_authorized(message.chat.id):
        return
    stopped, failed = stop_all_active()
    if not stopped and not failed:
        bot.reply_to(message, "Tidak ada timer aktif untuk dihentikan.", reply_markup=main_menu_markup())
        return
    parts = []
    if stopped:
        ringkas = ", ".join([f"ID <code>{rid}</code> (<code>{dur}</code>)" for rid, dur in stopped])
        parts.append(f"⏹️ Timer dihentikan: {ringkas}")
    if failed:
        baris = ["⚠️ Timer <b>masih berjalan</b> — gagal dihentikan:"]
        for rid, dur, code, err in failed:
            baris.append(f"• ID <code>{rid}</code> (<code>{dur}</code>) — HTTP {code}: {esc_html(err)}")
        baris.append("Sesuaikan waktu selesai atau batas durasi di Web UI Kimai sebelum stop.")
        parts.append("\n".join(baris))
    bot.reply_to(
        message,
        "\n\n".join(parts),
        parse_mode="HTML",
        reply_markup=main_menu_markup(),
    )


@bot.message_handler(commands=["mulai"])
def cmd_start_manual(message):
    if not is_authorized(message.chat.id):
        return
    parts = message.text.split(maxsplit=3)
    if len(parts) < 3 or not parts[1].isdigit() or not parts[2].isdigit():
        bot.reply_to(message, "Format: <code>/mulai &lt;project_id&gt; &lt;activity_id&gt; [catatan]</code>", parse_mode="HTML")
        return

    stopped, _failed = stop_all_active()
    payload = {
        "begin": datetime.now().strftime("%Y-%m-%dT%H:%M:%S"),
        "project": int(parts[1]),
        "activity": int(parts[2]),
        "description": parts[3] if len(parts) > 3 else "",
    }
    resp = requests.post(f"{KIMAI_URL}/api/timesheets", json=payload, headers=HEADERS, timeout=10)
    if resp.status_code in (200, 201):
        banner = f"⚡ Quick-switch: timer sebelumnya otomatis dihentikan (<code>{stopped[0][1]}</code>)." if stopped else ""
        teks, kb = build_status_view(banner=banner)
        bot.send_message(message.chat.id, teks, parse_mode="HTML", reply_markup=kb)
    else:
        bot.reply_to(
            message,
            f"Gagal memulai timer ({resp.status_code}): {esc_html(extract_api_error(resp))}",
            parse_mode="HTML",
        )


# --- Handler Balasan Catatan (Description) ---

@bot.message_handler(func=lambda m: is_authorized(m.chat.id) and m.chat.id in PENDING_NOTE and bool(m.text) and not m.text.startswith("/"))
def handle_note_input(message):
    rec_id = PENDING_NOTE.pop(message.chat.id)
    new_note = message.text.strip()
    resp = requests.patch(
        f"{KIMAI_URL}/api/timesheets/{rec_id}",
        json={"description": new_note},
        headers=HEADERS,
        timeout=10,
    )
    if resp.status_code == 200:
        teks, kb = build_status_view(banner="✅ Catatan berhasil diperbarui.")
        bot.send_message(message.chat.id, teks, parse_mode="HTML", reply_markup=kb)
    else:
        bot.reply_to(
            message,
            f"Gagal menyimpan catatan ({resp.status_code}): {resp.text}",
            reply_markup=main_menu_markup(),
        )


# --- Inline Button Callbacks ---

@bot.callback_query_handler(func=lambda call: True)
def handle_callbacks(call):
    if not is_authorized(call.message.chat.id):
        bot.answer_callback_query(call.id, "Akses ditolak.", show_alert=True)
        return

    data = call.data
    chat_id = call.message.chat.id
    msg_id = call.message.message_id

    if data == "menu":
        PENDING_NOTE.pop(chat_id, None)
        bot.answer_callback_query(call.id)
        safe_edit(
            chat_id,
            msg_id,
            "<b>Kimai Remote Control v2</b>\nPilih aksi lewat tombol di bawah:",
            reply_markup=main_menu_markup(),
        )

    elif data == "pick_proj":
        bot.answer_callback_query(call.id)
        projects = requests.get(f"{KIMAI_URL}/api/projects", headers=HEADERS, timeout=10).json()
        if not projects:
            safe_edit(chat_id, msg_id, "Belum ada Project tersedia di Kimai.", reply_markup=main_menu_markup())
            return

        kb = InlineKeyboardMarkup(row_width=1)
        for p in projects:
            kb.add(InlineKeyboardButton(f"📁 {p['name']}", callback_data=f"proj:{p['id']}"))
        kb.add(InlineKeyboardButton("⬅️ Kembali", callback_data="menu"))
        safe_edit(chat_id, msg_id, "Langkah 1/2 — Pilih <b>Project</b>:", reply_markup=kb)

    elif data.startswith("proj:"):
        bot.answer_callback_query(call.id)
        proj_id = int(data.split(":")[1])
        activities = requests.get(
            f"{KIMAI_URL}/api/activities",
            params={"project": proj_id},
            headers=HEADERS,
            timeout=10,
        ).json()

        if not activities:
            safe_edit(chat_id, msg_id, "Tidak ada Activity untuk project ini.", reply_markup=main_menu_markup())
            return

        kb = InlineKeyboardMarkup(row_width=1)
        for a in activities:
            kb.add(InlineKeyboardButton(f"⚡ {a['name']}", callback_data=f"go:{proj_id}:{a['id']}"))
        kb.add(InlineKeyboardButton("⬅️ Ganti Project", callback_data="pick_proj"))
        safe_edit(chat_id, msg_id, "Langkah 2/2 — Pilih <b>Activity</b> untuk mulai timer:", reply_markup=kb)

    elif data.startswith("go:"):
        _, proj_id_str, act_id_str = data.split(":")
        stopped, failed = stop_all_active()
        if failed:
            first_rid, first_dur, first_code, first_err = failed[0]
            popup = clip_popup(
                f"Gagal menghentikan timer sebelumnya (HTTP {first_code}): {first_err}"
            )
            bot.answer_callback_query(call.id, popup, show_alert=True)
            baris = ["⚠️ <b>Timer sebelumnya masih berjalan</b> — gagal dihentikan:"]
            for rid, dur, code, err in failed:
                baris.append(f"• ID <code>{rid}</code> (<code>{dur}</code>) — HTTP {code}: {esc_html(err)}")
            if stopped:
                ringkas = ", ".join(f"ID <code>{rid}</code> (<code>{dur}</code>)" for rid, dur in stopped)
                baris.append(f"Sebagian timer sempat berhenti: {ringkas}")
            baris.append("Timer baru dibatalkan. Sesuaikan waktu selesai atau batas durasi di Web UI Kimai sebelum stop.")
            safe_edit(chat_id, msg_id, "\n".join(baris), reply_markup=main_menu_markup())
            return
        payload = {
            "begin": datetime.now().strftime("%Y-%m-%dT%H:%M:%S"),
            "project": int(proj_id_str),
            "activity": int(act_id_str),
            "description": "",
        }
        resp = requests.post(f"{KIMAI_URL}/api/timesheets", json=payload, headers=HEADERS, timeout=10)
        if resp.status_code in (200, 201):
            bot.answer_callback_query(call.id, "Timer dimulai (00:00:00)!")
            banner = f"⚡ Quick-switch: timer lama dihentikan pada <code>{stopped[0][1]}</code>." if stopped else ""
            teks, kb = build_status_view(banner=banner)
            safe_edit(chat_id, msg_id, teks, reply_markup=kb)
        else:
            bot.answer_callback_query(call.id, "Gagal memulai timer.", show_alert=True)

    elif data == "status":
        bot.answer_callback_query(call.id, "Status diperbarui")
        teks, kb = build_status_view()
        safe_edit(chat_id, msg_id, teks, reply_markup=kb)

    elif data.startswith("note:"):
        rec_id = int(data.split(":")[1])
        PENDING_NOTE[chat_id] = rec_id
        bot.answer_callback_query(call.id)
        bot.send_message(
            chat_id,
            "✏️ Ketik catatan/deskripsi untuk timer aktif ini (atau kirim <code>/batal</code> untuk membatalkan):",
            parse_mode="HTML",
            reply_markup=ForceReply(selective=True),
        )

    elif data.startswith("rekap:"):
        period = data.split(":")[1]
        bot.answer_callback_query(call.id, "Rekap dimuat")
        teks, kb = build_rekap_view(period)
        safe_edit(chat_id, msg_id, teks, reply_markup=kb)

    elif data.startswith("stop:"):
        rec_id = int(data.split(":")[1])
        PENDING_NOTE.pop(chat_id, None)
        active = requests.get(f"{KIMAI_URL}/api/timesheets/active", headers=HEADERS, timeout=10).json()
        durasi = format_seconds(calc_elapsed_seconds(active[0]["begin"])) if active else "00:00:00"
        resp = requests.patch(f"{KIMAI_URL}/api/timesheets/{rec_id}/stop", headers=HEADERS, timeout=10)
        if resp.status_code == 200:
            bot.answer_callback_query(call.id, "Timer dihentikan!")
            safe_edit(
                chat_id,
                msg_id,
                f"⏹️ <b>Timer Dihentikan</b>\nTotal durasi tercatat: <code>{durasi}</code>",
                reply_markup=main_menu_markup(),
            )
        else:
            reason = extract_api_error(resp)
            popup = clip_popup(f"Gagal menghentikan timer (HTTP {resp.status_code}): {reason}")
            bot.answer_callback_query(call.id, popup, show_alert=True)
            safe_edit(
                chat_id,
                msg_id,
                f"⚠️ <b>Timer masih berjalan</b>\nHTTP {resp.status_code}: {esc_html(reason)}\n"
                "Sesuaikan waktu selesai atau batas durasi di Web UI Kimai sebelum stop.",
                reply_markup=main_menu_markup(),
            )


# --- Background Thread: Pengingat Lupa Stop Timer ---

def reminder_worker():
    try:
        end_h, end_m = [int(x) for x in REMINDER_WORK_END.split(":")]
    except ValueError:
        end_h, end_m = 17, 0

    while True:
        time.sleep(60)
        try:
            if not ALLOWED_ID:
                continue
            active = requests.get(
                f"{KIMAI_URL}/api/timesheets/active",
                params={"full": "true"},
                headers=HEADERS,
                timeout=10,
            ).json()
            if not active:
                continue

            now = datetime.now()
            today_str = now.strftime("%Y-%m-%d")

            for rec in active:
                rec_id = rec["id"]
                elapsed = calc_elapsed_seconds(rec["begin"])
                dur_str = format_seconds(elapsed)
                proj_name = esc_html(rec["project"]["name"] if isinstance(rec.get("project"), dict) else f"ID {rec.get('project')}")
                act_name = esc_html(rec["activity"]["name"] if isinstance(rec.get("activity"), dict) else f"ID {rec.get('activity')}")

                reason = None
                if elapsed >= int(REMINDER_MAX_HOURS * 3600) and rec_id not in ALERTED_DURATION:
                    ALERTED_DURATION.add(rec_id)
                    reason = f"Timer sudah berjalan lebih dari <b>{REMINDER_MAX_HOURS:g} jam</b> (<code>{dur_str}</code>)."
                elif (now.hour, now.minute) >= (end_h, end_m) and (rec_id, today_str) not in ALERTED_WORK_END:
                    ALERTED_WORK_END.add((rec_id, today_str))
                    reason = f"Sudah melewati jam pulang kerja (<code>{REMINDER_WORK_END}</code> WIB) dan timer masih aktif (<code>{dur_str}</code>)."

                if reason:
                    kb = InlineKeyboardMarkup(row_width=2)
                    kb.add(
                        InlineKeyboardButton("⏹️ Stop Sekarang", callback_data=f"stop:{rec_id}"),
                        InlineKeyboardButton("⏱️ Cek Status", callback_data="status"),
                    )
                    msg = (
                        f"🔔 <b>Pengingat Timer Kimai</b>\n"
                        f"{reason}\n"
                        f"• Project: <b>{proj_name}</b>\n"
                        f"• Activity: <b>{act_name}</b>"
                    )
                    bot.send_message(ALLOWED_ID, msg, parse_mode="HTML", reply_markup=kb)
        except Exception as e:
            print(f"[ReminderWorker] Error: {e}")


if __name__ == "__main__":
    threading.Thread(target=reminder_worker, daemon=True).start()
    print("Kimai Telegram Bot v2 berjalan...")
    bot.infinity_polling(timeout=30, long_polling_timeout=30)
