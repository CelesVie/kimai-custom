# Kimai Bot Telegram

Bot Telegram ringan untuk mengontrol timer Kimai dari HP. Berjalan sebagai service
Docker terpisah di samping container Kimai dan berbicara ke Kimai lewat JSON API.

> **Catatan repo publik:** panduan ini hanya memuat nama variabel dan placeholder.
> Jangan pernah menulis token, chat ID, URL internal, atau nilai `.env` asli ke repo.

## Arsitektur

```text
  Telegram (HP)
      │  long polling
      ▼
  kimai-bot (Python, pyTelegramBotAPI / telebot)
      │  HTTP JSON + Bearer token
      ▼
  Kimai API  →  KIMAI_URL/api/timesheets, /api/projects, /api/activities
```

| Komponen | Peran |
| --- | --- |
| `bot.py` | Satu file Python: command handler, inline keyboard, handler catatan, worker pengingat |
| `.env` | Rahasia & konfigurasi (tidak ikut repo) |
| `Dockerfile` + `docker-compose.yml` | Menjalankan bot sebagai container yang restart otomatis |
| `requirements.txt` | `pyTelegramBotAPI`, `requests`, `python-dotenv` |
| `docs/examples/kimai-bot/` | Source `bot.py` + contoh deployment generik (Dockerfile, requirements, compose, `.env.example`) tanpa nilai rahasia |

> Source `bot.py` tersedia di `docs/examples/kimai-bot/bot.py`. File ini hanya membaca
> konfigurasi dari environment; isi nilai sebenarnya (`.env`) hanya di mesin deployment
> dan tidak ikut repo.

### Variabel Lingkungan

Nama key di `.env` (nilai diisi di mesin deployment, bukan di repo):

| Key | Keterangan |
| --- | --- |
| `TELEGRAM_TOKEN` | Token bot dari BotFather |
| `ALLOWED_CHAT_ID` | Satu chat ID yang diizinkan memakai bot |
| `KIMAI_URL` | Base URL API Kimai, mis. `https://<domain-kimai-anda>` (tanpa slash akhir) |
| `KIMAI_TOKEN` | Token Bearer API Kimai (user bot) |
| `REMINDER_MAX_HOURS` | Batas jam timer sebelum pengingat pertama (default `4`) |
| `REMINDER_WORK_END` | Jam pulang untuk pengingat timer lupa stop, format `HH:MM` (default `17:00`) |

Hanya `ALLOWED_CHAT_ID` yang lolos; pesan dan callback dari chat lain diabaikan.

## Format Pesan

Semua pesan keluar memakai `parse_mode="HTML"`, bukan Markdown v1.

- Teks dinamis (nama project/activity, catatan, nama user) selalu dilewatkan ke
  `esc_html()` = `html.escape(str(text), quote=False)` sebelum disisipkan.
- Dengan begitu karakter seperti `[`, `]`, `_`, `*` tampil apa adanya dan tidak
  memicu backslash liar atau error parsing Telegram.
- Tanpa escaping, nama seperti `[Proyek] Laporan_2026*` akan merusak pesan Markdown.
- Sisa penulisan `_(...)_` pada baris info timer berjalan di `/rekap` tampil
  literal (underscore ikut tercetak) karena parse mode HTML; sifatnya kosmetik.

## Menu & Tombol

Menu utama dibangun dinamis oleh `main_menu_markup()` setelah mengecek
`/api/timesheets/active`:

**Timer aktif:**

```text
[ 🔀 Ganti Tugas ]  [ ⏹️ Stop Timer ]
[ ⏱️ Cek Status ]   [ 📊 Rekap ]
```

**Tidak ada timer:**

```text
[ ▶️ Mulai Timer ]  [ ⏱️ Cek Status ]
[ 📊 Rekap Jam Kerja ]
```

Tampilan status timer aktif (`build_status_view`) memuat:

```text
[ 🔄 Refresh ]      [ ✏️ Catatan ]
[ ⏹️ Stop Timer ]   [ 🔀 Ganti Tugas ]
[ 📊 Rekap ]        [ 🏠 Menu ]
```

Label tombol edit catatan sengaja ringkas, **`✏️ Catatan`**, agar tidak terpotong
di layar HP.

Alur pilih project/activity: `pick_proj` → daftar project → daftar activity →
`go:<project_id>:<activity_id>`. Memilih activity otomatis menghentikan timer yang
sedang berjalan (quick-switch) lalu memulai timer baru.

## Perintah

| Perintah | Perilaku |
| --- | --- |
| `/menu` (juga `/start`, `/help`) | Menampilkan menu dinamis dan mereset `PENDING_NOTE` |
| `/status` | Menampilkan timer aktif (project, activity, durasi `HH:MM:SS`, catatan) + tombol aksi |
| `/rekap` | Ringkasan durasi kerja hari ini; tombol `Hari Ini` / `Minggu Ini` untuk ganti periode |
| `/mulai <project_id> <activity_id> [catatan]` | Quick-switch via ID numerik: hentikan timer aktif, lalu mulai timer baru |
| `/stop` | Menghentikan semua timer aktif tanpa menghapus entri |
| `/batal` | Membatalkan input catatan yang sedang ditunggu (`PENDING_NOTE`), lalu kembali ke tampilan status timer aktif (`build_status_view`). **Timer yang berjalan tetap jalan** — command ini tidak menghapus/menghentikan entri |

Catatan:

- Callback tombol `Menu` (`data == "menu"`) juga mereset `PENDING_NOTE`.
- `/batal` hanya bereaksi kalau ada input catatan yang tertunda; tanpa itu bot
  membalas "Tidak ada aksi yang sedang dibatalkan."
- Tombol `✏️ Catatan` menyimpan ID timesheet di `PENDING_NOTE[chat_id]`, lalu balasan
  teks berikutnya di-`PATCH` ke `/api/timesheets/{id}` sebagai `description`.

## Worker Pengingat

Thread daemon `reminder_worker` berjalan tiap 60 detik dan mengirim pengingat ke
`ALLOWED_CHAT_ID` bila:

- timer aktif sudah berjalan lebih dari `REMINDER_MAX_HOURS` jam, atau
- waktu lokal sudah melewati `REMINDER_WORK_END` dan timer masih aktif.

Tiap kondisi diingat per timesheet (dan per tanggal untuk pengingat jam pulang)
supaya tidak spam. Tombol pengingat: `⏹️ Stop Sekarang` dan `⏱️ Cek Status`.

## Deployment

Source `bot.py` dan contoh file generik ada di [`docs/examples/kimai-bot/`](examples/kimai-bot/).
Salin `bot.py`, `Dockerfile`, `requirements.txt`, dan `docker-compose.example.yml` ke
direktori deployment, buat `.env` dari `.env.example` (jangan salin `.env` ke repo), lalu
isi nilai sebenarnya di mesin produksi. Pastikan nama env var & dependensi cocok dengan
`requirements.txt`.

Bot berbicara ke REST API Kimai. Pada contoh compose, `network_mode: host` dipakai agar
`KIMAI_URL` dapat menunjuk alamat internal yang tidak diekspos ke publik; alternatifnya
gunakan jaringan Docker bersama dan sesuaikan `KIMAI_URL`.

Jika `bot.py` **disalin ke dalam image Docker** (tanpa bind mount volume), perubahan kode wajib diikuti rebuild
image:

```bash
cd /opt/kimai-bot
docker compose up -d --build
```

`docker compose restart` saja **tidak cukup** — container akan tetap memakai `bot.py`
lama yang sudah ada di image. Kalau memakai bind mount, restart biasa cukup.

Bila kapasitas disk terbatas, build cache lama bisa dirapikan setelah rebuild:

```bash
docker system df
docker builder prune -f
```

`docker builder prune -f` hanya menghapus build cache (bukan image/volume/data Kimai).
Verifikasi container tetap `Up` setelahnya.

## Penanganan Error Validasi API

- `extract_api_error(resp, max_len=300, escape_html=False)` membaca error JSON validasi
  Symfony/Kimai (`errors.errors`, `errors.children.*.errors`, `message`/`error`/`detail`),
  fallback ke teks respons yang tag HTML-nya dibuang **lalu `html.unescape()`** (agar entitas
  seperti `&amp;` tidak ter-escape ganda saat nanti di-escape), dipotong maksimal `max_len`
  karakter, dan mengembalikan **plain text** secara default; `esc_html(...)` hanya dipakai
  pemanggil yang mengirim dengan `parse_mode="HTML"` (diterapkan setelah pemotongan).
- `stop_all_active()` mengembalikan tuple `(stopped, failed)`; `failed` menyimpan alasan
  **plain text** `(id, durasi, status_code, pesan_error)`.
- Semua `answer_callback_query()` memakai plain text; popup yang memuat pesan error dipotong
  `clip_popup(...)` maksimal 200 karakter tanpa `esc_html()`. Pesan/edit mode `HTML` membungkus
  alasan error dengan `esc_html(...)`.
- `/stop`: bila timer gagal dihentikan (mis. HTTP 400 `Maximum 12:00:00 hours allowed.`),
  bot menampilkan bahwa timer **masih berjalan** beserta kode HTTP dan alasan yang sudah
  di-escape, plus saran menyesuaikan waktu selesai/batas durasi di Web UI Kimai. Bila
  sebagian berhasil dan sebagian gagal, keduanya dilaporkan.
- Callback `go:<project_id>:<activity_id>`: bila `failed` tidak kosong, bot **membatalkan timer
  baru** (tidak memanggil endpoint start), melaporkan status HTTP + alasan error, dan
  menyebut timer yang sempat `stopped` bila ada; `/mulai` mengganti `resp.text` mentah dengan
  `extract_api_error(resp)` agar tidak memicu error parse HTML Telegram.

## Keamanan

- Hanya satu `ALLOWED_CHAT_ID`; jangan bagikan token bot.
- `KIMAI_TOKEN` sebaiknya milik user khusus bot dengan hak secukupnya.
- Jangan pernah commit `.env`, `bot.py.bak-*`, log server, atau screenshot berisi
  chat ID/token ke repo publik.
