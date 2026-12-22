# Panduan Final — Kimai Custom `HH:MM:SS`

> Dokumen serah-terima untuk tim dan mentor. Mencakup arsitektur, detail kustomisasi,
> cara mencoba di mesin lain, dan prosedur operasional VM kantor.
>
> **Versi:** 2.74.0-custom · **Terakhir diperbarui:** 22 Desember 2026

---

## TL;DR

| | |
|---|---|
| **Apa ini** | Fork Kimai yang menampilkan durasi sebagai `HH:MM:SS`, dikemas sebagai image Docker sendiri |
| **Kenapa fork** | Format durasi **hardcoded** di source; Kimai tidak menyediakan setting untuk mengubahnya |
| **Fitur kustom** | Durasi `HH:MM:SS` (tabel/timer) + kolom **Mulai dari** dengan detik realtime di modal Buat Baru |
| **Integrasi** | Bot Telegram `kimai-bot` via REST API (source di `docs/examples/kimai-bot/bot.py`, panduan di `docs/KIMAI-BOT.md`) |
| **Invoice/Laporan** | Template Twig kustom PDF + HTML; data perusahaan dinamis dari Invoice Templates + Customer penerbit |
| **Backup** | Harian lokal (DB + data) + salinan off-site terenkripsi + arsip offline GPG |
| **Repo** | [`CelesVie/kimai-custom`](https://github.com/CelesVie/kimai-custom) (public) — branch `custom-hhmmss` |
| **Image** | `kimai-custom:2.74.0-hhmmss` (PHP 8.5.13 · Apache 2.4.71 · Debian) |
| **Server** | VM kantor `<IP_VM_KANTOR>` (LAN) / `<IP_TAILSCALE>` (Tailscale) |
| **Repo resmi** | remote `upstream` → `github.com/kimai/kimai` (sumber tag rilis) |
| **Update versi** | `cd ~/kimai-src && ./rebuild.sh <versi>` — satu perintah |
| **Startup container** | **2–4 menit** sampai `healthy` (normal, bukan error) |
| **Sisa disk VM** | terbatas (< ~1 GB dari volume kecil) — pantau sebelum update |

**Untuk yang buru-buru:** bagian [Operasional](#5-operasional--update-vm-kantor) cukup untuk
sehari-hari. Bagian lain untuk yang perlu mengubah atau memulihkan sesuatu.

---

## 1. Arsitektur Final

### 1.1 Alur lengkap

```text
  ┌─────────────────────────────────────────────────────────────────┐
  │  GitHub                                                         │
  │                                                                 │
  │  CelesVie/kimai-custom  ── origin ──┐                           │
  │    branch: custom-hhmmss            │                           │
  │    tag:    2.74.0                   │                           │
  │                                     │                           │
  │  kimai/kimai  ──────── upstream ────┤  (sumber tag rilis baru)  │
  └─────────────────────────────────────┼───────────────────────────┘
                                        │ git clone / fetch
                                        ▼
  ┌─────────────────────────────────────────────────────────────────┐
  │  LAPTOP DEVELOPER (WSL Ubuntu)                                  │
  │                                                                 │
  │  ~/kimai-src              source + patch + rebuild.sh           │
  │      │                                                          │
  │      ├─ pnpm run build    Encore -> public/build + SRI otomatis │
  │      └─ docker build      -> kimai-custom:<versi>-hhmmss        │
  │                                                                 │
  │  streaming:  docker save | gzip | ssh 'gunzip | docker load'    │
  └─────────────────────────────────────┬───────────────────────────┘
                                        │ SSH (LAN / Tailscale)
                                        ▼
  ┌─────────────────────────────────────────────────────────────────┐
  │  VM KANTOR  (hostname: <HOST_VM>, KVM)                          │
  │  <host-internal>  ·  akses privat via Tailscale/HTTPS           │
  │                                                                 │
  │  /opt/kimai/docker-compose.yml                                  │
  │    ├─ kimai-app   image: kimai-custom:2.74.0-hhmmss  :<APP_PORT>      │
  │    │                └─ ./kimai-data  -> /opt/kimai/var/data     │
  │    └─ kimai-db    image: mariadb:10.11                          │
  │                     └─ ./mysql-data  -> /var/lib/mysql          │
  │  /opt/kimai-bot/docker-compose.yml                              │
  │    └─ kimai-bot   → REST API Kimai (tanpa port publik dibuka)   │
  │                                                                 │
  │  Disk: volume kecil · sisa terbatas (pantau sebelum update)     │
  └─────────────────────────────────────────────────────────────────┘
                                        │
                                        ▼
        Akses pengguna:  http://localhost:<APP_PORT>        (Windows, lewat tunnel WSL)
                         http://<IP_TAILSCALE>:<APP_PORT>  (tailnet, HP/laptop)
                         http://<IP_VM_KANTOR>:<APP_PORT>  (LAN kantor)
```

### 1.2 Pembagian tanggung jawab

| Lokasi | Perannya | Yang disimpan |
|---|---|---|
| GitHub `origin` | Sumber kebenaran kode | branch `custom-hhmmss`, tag `2.74.0`, `rebuild.sh` |
| GitHub `upstream` | Sumber tag rilis resmi | dibaca saja, tidak pernah dipush |
| WSL `~/kimai-src` | Dapur build | source, patch, `node_modules`, image lokal |
| VM `/opt/kimai` | Produksi | `docker-compose.yml`, `mysql-data`, `kimai-data`, backup |

> [!IMPORTANT]
> **Data pengguna hanya ada di VM** (`/opt/kimai/mysql-data` dan `/opt/kimai/kimai-data`).
> Image bisa dibangun ulang kapan saja; data tidak. Semua prosedur di dokumen ini
> dirancang untuk tidak pernah menyentuh dua direktori itu.

### 1.2b Direktori aplikasi: `/opt/kimai`

Direktori produksi di VM sekarang **`/opt/kimai`** (sebelumnya `/home/<USER>/kimai`), sesuai
standar Linux. Kalau memakai versi lama `rebuild.sh` atau backup prosedur lama, path itu sudah
tidak ada.

| Hal | Nilai |
|---|---|
| Working dir compose | `/opt/kimai` (label container `com.docker.compose.project.working_dir`) |
| Volume | `./mysql-data` -> `/var/lib/mysql` (UID `999`), `./kimai-data` -> `/opt/kimai/var/data` (UID `33`) |
| Cron backup | `/opt/kimai/backup.sh` (02:15), log `/opt/kimai/backup.log` |
| Cron invoice | `cd /opt/kimai && docker compose exec -T -u www-data kimai …` (tiap jam) |
| Backup harian | tetap di `~/backup` (di luar `/opt/kimai`, sengaja) |

> [!WARNING]
> Jangan pernah `sudo chown -R <USER>:<USER> /opt/kimai`. Dua volume di dalamnya harus tetap
> `999:999` (`mysql-data`) dan `33:33` (`kimai-data`). `chown` hanya top-level dan file milik
> `<USER>`.

### 1.3 Endpoint produksi

| Klien | URL | Prasyarat |
|---|---|---|
| Klien tepercaya | `https://<domain-privat>` atau `http://localhost:<APP_PORT>` | akses lewat HTTPS privat/Tailscale atau tunnel lokal |
| Perangkat tim lain | `http://<host-internal>:<APP_PORT>` | hanya jika berada di jaringan internal |

---

## 2. Detail Kustomisasi Teknis

### 2.1 File yang diubah

```text
src/Utils/Duration.php                    ← format server-side (PHP)
assets/js/plugins/KimaiDateUtils.js       ← formatter client-side (timer berjalan)
assets/js/forms/KimaiDurationForm.js      ← formatter input durasi
assets/js/forms/KimaiTimesheetForm.js     ← nilai input durasi + ticker mode buat
assets/js/plugins/KimaiActiveRecords.js   ← interval refresh timer
src/Form/TimesheetEditForm.php            ← begin_time pakai detik (with_seconds)
src/Form/Type/TimePickerType.php          ← opsi with_seconds + attr step
src/Utils/FormFormatConverter.php         ← token ss -> PHP s + pattern detik
```

Patch awal `HH:MM:SS`: **37 baris ditambah, 16 dihapus** (5 file). Patch detik pada modal
menambah **4 file** (`86` baris ditambah, `8` dihapus). Semua aditif — tidak ada fitur Kimai
yang dihapus atau diubah perilakunya.

### 2.2 `src/Utils/Duration.php` — lapisan server

```diff
- public const FORMAT_DEFAULT = '%h:%m';
+ public const FORMAT_DEFAULT = '%h:%m:%s';
```

```php
  $hour   = (int) floor($seconds / 3600);
  $minute = (int) floor((int) ($seconds / 60) % 60);
  $minute = $minute > 9 ? $minute : '0' . $minute;

+ $second     = (int) ($seconds % 60);
+ $second     = $second > 9 ? $second : '0' . $second;
+ $paddedHour = $hour > 9 ? (string) $hour : '0' . $hour;

- $formatted = str_replace('%h', (string) $hour, $format);
- return str_replace('%m', (string) $minute, $formatted);
+ $formatted = str_replace('%h', $paddedHour, $format);
+ $formatted = str_replace('%m', (string) $minute, $formatted);
+ return str_replace('%s', (string) $second, $formatted);
```

Jam di-pad dua digit (`01:00:00`, bukan `1:00:00`), tapi durasi >99 jam tetap utuh
(`120:05:09`) — tidak dipotong.

### 2.3 `assets/js/plugins/KimaiDateUtils.js` — lapisan client

```js
formatLuxonDuration(duration)
{
    duration = duration.shiftTo('hours', 'minutes', 'seconds');
    return this.formatAsDuration(duration.hours, duration.minutes, duration.seconds);
}
```

```js
formatAsDuration(hours, minutes, seconds)
{
    let format = this.durationFormat;

    // Luxon mengembalikan pecahan pada unit terkecil (detik). Tanda negatif HARUS
    // diambil dari nilai asli sebelum pembulatan, kalau tidak milidetik bocor ke
    // kolom dua digit (45.68 -> "68").
    if (hours < 0 || minutes < 0 || seconds < 0) {
        hours = Math.abs(hours);
        minutes = Math.abs(minutes);
        format = '-' + format;
    }

    seconds = Math.floor(Math.abs(seconds || 0));

    return format
        .replace('%h', hours > 9 ? hours.toString() : '0' + hours)
        .replace('%m', ('0' + minutes).slice(-2))
        .replace('%s', ('0' + seconds).slice(-2));
}
```

> [!WARNING]
> `Math.floor()` **wajib di luar** cabang `if` negatif. Kalau ditaruh di dalam, detik positif
> tidak pernah dibulatkan dan bug aslinya kembali.

### 2.4 Penanganan float detik Luxon

Bukti dari Luxon sendiri, bukan asumsi:

```js
Duration.fromISO('PT45.68S').shiftTo('hours', 'minutes', 'seconds')
// { hours: 0, minutes: 0, seconds: 45.68 }

DateTime.now().plus({milliseconds: 3661780}).diff(DateTime.now())
  .shiftTo('hours', 'minutes', 'seconds')
// { hours: 1, minutes: 1, seconds: 1.7800000000002 }
```

`hours` dan `minutes` selalu integer; **hanya `seconds` yang pecahan**. Itulah sebabnya
pembulatan hanya perlu pada parameter detik.

| Input | Tanpa floor (bug) | Dengan floor |
|---|---|---|
| `45.68` | `68` | `45` |
| `7.84` | `84` | `07` |
| `0.4` | `.4` | `00` |
| `59.99` | `99` | `59` |

### 2.5 `assets/js/plugins/KimaiActiveRecords.js` — detik harus bergerak

```diff
- this._updatesHandler = setInterval(handle, 10000);   // 10 detik
+ this._updatesHandler = setInterval(handle, 1000);    // 1 detik
```

Tanpa ini, tampilan `HH:MM:SS` melompat 10 detik sekali — terlihat seperti aplikasi rusak.

### 2.6 Kolom "Mulai dari" dengan detik (modal Buat Baru)

Sejak patch ini, kolom **Mulai dari** di modal `+ Buat` menampilkan `HH:MM:SS` dan berjalan
realtime sampai user menyentuhnya. Sebelumnya hanya `HH:MM`, sehingga timer baru langsung
tampil `00:00:51` (jam mulai tersimpan di menit penuh, jam dinding sudah jalan).

Empat perubahan yang saling bergantung:

```php
// 1. src/Form/Type/TimePickerType.php — opsi baru
'with_seconds' => false,                       // default: kompatibel dengan pemakai lama
// aktif -> time_format 'HH:mm:ss' (24h) atau 'h:mm:ss a' (12h), plus attr step="1"

// 2. src/Utils/FormFormatConverter.php — token detik
'ss' => 's',
public const PATTERN_SECONDS = '([0-5][0-9])';

// 3. src/Form/TimesheetEditForm.php — begin_time pakai detik
'with_seconds' => true,
// SUBMIT: $seconds = (int) $time->format('s');   // bukan dipaksa 0
```

```js
// 4. assets/js/forms/KimaiTimesheetForm.js — ticker hanya di mode buat
if (this._isCreateMode(form) && this._endTime.value === '') {
    this._beginTicker = setInterval(() => {
        if (this._endTime.value !== '') { this._stopBeginTicker(); return; }
        this._applyDateToField(DateTime.now(), this._beginDate, this._beginTime);
    }, 1000);
}
```

Ticker **berhenti** pada `focus`/`input`/`keydown`/`change` kolom begin atau end (supaya input
manual tidak tertimpa), dan dibersihkan di `destroyForm()` saat modal ditutup.

| Perilaku | Mode buat baru | Mode edit record lama |
|---|---|---|
| Detik tampil | ya | ya |
| Jam berjalan sendiri | ya, selama `end` kosong | **tidak** |
| Berhenti saat disentuh | ya | n/a |
| Detik tersimpan | ya | ya |

> [!NOTE]
> **Rounding bawaan Kimai tetap berlaku.** Default `timesheet.rounding.default.begin/end = 1`
> membulatkan jam mulai/selesai ke menit penuh saat record **di-stop**. Itu perilaku upstream,
> bukan efek patch ini. Ingin detik bertahan setelah stop? Atur kedua nilai itu ke `0` di
> *System configuration*. Selama timer masih berjalan, jam mulai tetap presisi.

### 2.7 Kewajiban `pnpm run build`

> [!CAUTION]
> **Dockerfile resmi Kimai tidak menjalankan build asset.** Sudah diperiksa:
>
> ```bash
> grep -nE 'pnpm|npm|node|encore|webpack' Dockerfile
> # -> kosong
> ```
>
> Dockerfile hanya `COPY . /opt/kimai`, jadi `public/build` yang dipakai adalah hasil build
> yang **sudah ter-commit di repo**. Tanpa `pnpm run build`, image akan tetap menyajikan
> JavaScript lama dan semua patch `assets/` tidak berefek apa pun.

Kabar baiknya, justru inilah yang menyelesaikan masalah SRI:

| Pendekatan lama (bind-mount) | Pendekatan sekarang (build) |
|---|---|
| Hash SHA-384 dihitung tangan dengan `openssl` | Encore menghitung sendiri |
| Rawan salah → browser menolak eksekusi JS | Valid by construction |
| Tidak reproducible | Konsisten dengan source |

`rebuild.sh` melakukan ini otomatis. Kalau build manual, urutannya tidak boleh dibalik:

```bash
pnpm run build      # WAJIB dulu — menghasilkan bundle + entrypoints.json baru
docker build ...    # baru image
```

### 2.8 Hash bundle berubah tiap versi

| Versi | Bundle |
|---|---|
| 2.74.0 (sebelum patch detik) | `app.e5db79ff.js` |
| 2.74.0 (setelah patch detik) | `app.ba80b50e.js` |
| 2.75.0 (uji cherry-pick) | `app.e1d40e02.js` |

Nama file mengandung hash isi, jadi selalu berbeda. **Jangan pernah** menuliskan nama bundle
di dokumentasi prosedur atau skrip — ambil dari `public/build/entrypoints.json`.

---

## 3. Setup di Laptop / Mesin Baru (Clean Clone)

Panduan untuk rekan tim atau mentor yang ingin mencoba di komputer sendiri, **tanpa menyentuh
VM kantor**.

### 3.1 Prasyarat

| Kebutuhan | Versi saat diuji | Catatan |
|---|---|---|
| Git | 2.34.1 | untuk clone |
| Docker + daemon | 29.10.2 | build image |
| Node.js | 26.12.0 | hanya kalau build asset manual |
| pnpm | 12.15.0 | hanya kalau build asset manual |
| SSH ke VM | opsional | hanya untuk kirim image |

> [!TIP]
> Kalau hanya ingin **mencoba jalan** tanpa mengubah apa pun, cukup Git + Docker.
> `rebuild.sh --build-only` sudah menangani `pnpm` dan build asset.

### 3.2 Clone

```bash
git clone --branch custom-hhmmss https://github.com/CelesVie/kimai-custom.git ~/kimai-custom
cd ~/kimai-custom

# repo ini public — clone langsung, tidak butuh login
# (opsional) pakai SSH kalau punya akses push:
# git clone --branch custom-hhmmss git@github.com:CelesVie/kimai-custom.git ~/kimai-custom
```

### 3.3 Tambahkan remote upstream resmi

Klon baru hanya punya `origin` (fork). `rebuild.sh` menambahkan ini otomatis, tapi kalau mau
manual:

```bash
git remote add upstream https://github.com/kimai/kimai.git
git fetch --tags upstream
git tag --sort=-v:refname | head -5     # daftar versi yang tersedia
```

### 3.4 Build image

```bash
./rebuild.sh 2.74.0 --build-only
```

Atau manual, kalau ingin memahami tiap langkah:

```bash
pnpm install --frozen-lockfile
pnpm run build

docker build \
  --build-arg BASE=apache \
  --build-arg KIMAI=2.74.0 \
  --build-arg TIMEZONE=Asia/Jakarta \
  -t kimai-custom:2.74.0-hhmmss .
```

### 3.5 Jalankan lokal — terpisah dari VM

Buat direktori kerja **sendiri**, jangan pakai `/opt/kimai` milik VM:

```bash
mkdir -p ~/coba-kimai && cd ~/coba-kimai
cat > docker-compose.yml <<'YAML'
services:
  sqldb:
    image: mariadb:10.11
    container_name: coba-kimai-db
    environment:
      MYSQL_DATABASE: kimai
      MYSQL_USER: kimai
      MYSQL_PASSWORD: ganti-saya
      MYSQL_ROOT_PASSWORD: ganti-saya-juga
      TZ: Asia/Jakarta
    volumes:
      - ./coba-mysql:/var/lib/mysql
    restart: unless-stopped

  kimai:
    image: kimai-custom:2.74.0-hhmmss
    container_name: coba-kimai-app
    pull_policy: never
    ports:
      - "<LOCAL_PORT>:<APP_PORT>"   # port lokal pilihan, beda dari port aplikasi
    environment:
      ADMINMAIL: admin@example.test
      ADMINPASS: ganti-saya
      DATABASE_URL: mysql://kimai:ganti-saya@sqldb:3306/kimai?charset=utf8mb4&serverVersion=10.11.2-MariaDB
      TRUSTED_HOSTS: ^(localhost|127\.0\.0\.1)$
      TZ: Asia/Jakarta
    volumes:
      - ./coba-kimai-data:/opt/kimai/var/data
    depends_on:
      - sqldb
    restart: unless-stopped
YAML

docker compose up -d
```

Buka `http://localhost:<LOCAL_PORT>`, login dengan `ADMINMAIL` / `ADMINPASS` di atas.

> [!WARNING]
> Ini environment percobaan. Ganti semua password, pakai nama container berbeda
> (`coba-*`) seperti contoh, dan jangan arahkan `DATABASE_URL` ke database kantor.
> Menghapus percobaan cukup dengan `docker compose down -v` di direktori itu —
> tidak menyentuh apa pun di VM.

### 3.6 Verifikasi bahwa kustomisasi benar-benar aktif

```bash
# 1. Konstanta PHP
docker exec coba-kimai-app php -r \
  'require "/opt/kimai/vendor/autoload.php";
   echo App\Utils\Duration::FORMAT_DEFAULT, PHP_EOL;
   $d = new App\Utils\Duration();
   echo $d->format(45296), PHP_EOL;'
# harus: %h:%m:%s  lalu  12:34:56

# 2. Bundle yang disajikan memuat perbaikan
docker exec coba-kimai-app php -r 'echo "ok", PHP_EOL;'
curl -s http://localhost:<LOCAL_PORT>/ | grep -oE 'app\.[a-f0-9]+\.js' | head -1

# 3. Uji di UI: mulai timer, durasi harus menampilkan detik dan berdetak tiap detik
```

Kalau durasi tampil `12:34` (tanpa detik), yang salah biasanya salah satu dari dua ini:

1. `pnpm run build` belum dijalankan sebelum `docker build` → bundle lama ikut terpakai.
2. `FORMAT_DEFAULT` di `entrypoints.json` bukan sumbernya; cek konstanta PHP-nya.

---

## 4. Struktur Repo

```text
~/kimai-src
├── rebuild.sh                    ← otomatisasi update (executable, di-track)
├── docs/
│   ├── BEFORE-VS-AFTER.md        ← perbandingan sebelum vs sesudah
│   ├── CHANGELOG-2026-12-15.md   ← log pekerjaan
│   ├── PANDUAN-FINAL-KIMAI.md    ← dokumen ini
│   ├── img/                      ← screenshot before/after (6 PNG, 1280×800)
│   └── tools/screenshot.js       ← Playwright script pengambil screenshot
├── Dockerfile                    ← upstream, tidak dimodifikasi
├── assets/js/                    ← 4 file dipatch
├── src/Utils/Duration.php        ← format durasi server-side
├── src/Form/TimesheetEditForm.php ← begin_time dengan detik
├── src/Form/Type/TimePickerType.php
├── src/Utils/FormFormatConverter.php
└── public/build/                 ← hasil Encore, ikut di-commit
```

Branch dan tag:

```bash
git log --oneline 2.74.0..custom-hhmmss
```

Riwayat branch `custom-hhmmss` memuat commit kustom di atas tag `2.74.0` (lihat `git log --oneline 2.74.0..custom-hhmmss`), mencakup:

| Bagian | Isi |
|---|---|
| `src/Utils/Duration.php` | `FORMAT_DEFAULT = '%h:%m:%s'` + padding jam/detik |
| `assets/js/**` | formatter `HH:MM:SS`, `Math.floor` detik Luxon, tick 1 detik |
| `src/Form/**`, `src/Utils/FormFormatConverter.php` | `with_seconds` pada `begin_time` + token `ss` |
| `assets/js/forms/KimaiTimesheetForm.js` | ticker realtime mode buat + stop listeners + cleanup |
| `public/build/**` | hasil Encore (`app.ba80b50e.js`) + SRI otomatis |
| `rebuild.sh` | otomatisasi build/kirim/deploy, target dari `.deploy.env` |
| `docs/` | panduan final + changelog |
| `docs/templates/` | salinan template Twig tersanitasi + panduan operasional template |
| `docs/KIMAI-BOT.md` | panduan bot Telegram `kimai-bot` |
| `docs/examples/` | source `bot.py` + contoh deployment generik main stack & bot (placeholder) |

---

## 5. Operasional & Update VM Kantor

### 5.1 Perintah utama

```bash
cd ~/kimai-src

./rebuild.sh 2.75.0                 # build + kirim + deploy + verifikasi
./rebuild.sh 2.75.0 --build-only    # berhenti setelah image lokal (tanpa VM)
./rebuild.sh 2.75.0 --no-deploy     # kirim ke VM, compose tidak disentuh
./rebuild.sh                        # pakai tag terbaru dari upstream
```

`rebuild.sh` membaca target SSH dari **`.deploy.env`** (file lokal, di-ignore Git) supaya host
VM tidak perlu tertulis di repo:

```bash
# isi .deploy.env di mesin yang punya akses SSH ke VM
VM_HOST=<host_ssh_vm>
REMOTE_DIR=/opt/kimai
```

Override dari environment tetap menang: `VM_HOST=<host> ./rebuild.sh <versi>`. Tanpa
`.deploy.env` dan tanpa `VM_HOST`, deploy berhenti di preflight dengan pesan yang jelas;
`--build-only` tetap jalan.

### 5.2 Kapan pakai mode yang mana

| Situasi | Mode | Alasan |
|---|---|---|
| Rutin update versi di VM kantor | `./rebuild.sh <versi>` | Lengkap dengan verifikasi |
| Coba dulu tanpa risiko ke produksi | `--build-only` | Image lokal, VM tidak disentuh |
| Siapkan malam hari, deploy besok | `--no-deploy` | Image sudah di VM, deploy manual nanti |
| VM sedang dipakai ramai | Tunggu, jangan deploy | Startup 2–4 menit tidak melayani request |

### 5.3 Yang dilakukan skrip, berurutan

```text
1. preflight        cek git/pnpm/node/docker/ssh, git identity,
                    REMOTE_DIR (/opt/kimai) ada + cocok working_dir container
2. fetch tag        dari remote 'upstream' (auto-tambah kalau belum ada)
3. cari commit      patch by subject 'custom: render durations'
4. branch baru      custom-hhmmss-<versi> dari tag
5. cherry-pick      hanya commit source; asset dibangun ulang
6. pnpm run build   Encore -> bundle + SRI baru
7. docker build     BASE=apache, tag kimai-custom:<versi>-hhmmss
8. verifikasi       FORMAT_DEFAULT, floor marker, tick 1e3, SRI cocok
9. cek disk VM      sisa vs kebutuhan (+200 MB margin)
10. streaming       docker save | gzip | ssh 'gunzip | docker load'
11. edit compose     image + pull_policy: never, backup otomatis
12. deploy           up -d, tunggu healthy (poll 45x10 detik)
13. verifikasi       image, health, mount, HTTP, SRI, data, disk
```

### 5.4 Manajemen disk VM — aturan paling penting

> [!CAUTION]
> **VM hanya punya ruang sisa terbatas (< ~1 GB dari volume kecil). Satu image = ~1.3 GB.**
>
> Dua image **tidak bisa** muat bersamaan. Ini bukan peringatan teoretis — sudah terukur:
>
> ```text
> sisa ruang terbatas, perkiraan kebutuhan >1 GB
> error ruang VM tidak cukup
> ```

Cara skrip menangani (otomatis, hanya kalau deploy menyusul):

```text
image lama  → docker save | gzip > rollback di WSL  (~315 MB)
            → dititip juga ke VM, ukurannya diperiksa (bukan hanya exit code)
container   → docker compose stop, lalu docker rm  (container berhenti masih pegang image!)
image lama  → docker rmi                            (ruang sisa bertambah)
image baru  → streaming masuk
```

Aturan manual yang perlu diingat:

| Jangan | Lakukan |
|---|---|
| `docker rmi -f` selagi container ada | `docker rm <container>` dulu, baru `docker rmi` |
| `docker system prune -a --volumes` | `docker image prune -f` saja — `--volumes` bisa menghapus data Kimai |
| `docker pull kimai/kimai2:apache` untuk "bandingkan" | Jangan; 1.34 GB langsung habis |
| `--no-deploy` saat disk kurang | Skrip menolak dengan benar; jalankan deploy penuh atau kosongkan ruang |

Kandidat pembersihan yang aman (belum dieksekusi):

```bash
docker images            # nginx:alpine 103 MB — tampak tidak terpakai
docker image prune -a    # hapus image tanpa container
```

### 5.5 Startup / cache warmup: 2–4 menit itu normal

Container **bukan** langsung `healthy` setelah `up -d`. Entrypoint Kimai menjalankan install,
migrasi database, `cache:clear`, dan `cache:warmup` di setiap start.

```text
t+0s      starting
t+80s     unhealthy      ← JANGAN panik, healthcheck belum punya start_period
t+220s    healthy
```

Konsekuensi healthcheck: image tidak menyetel `start_period`, jadi probe gagal beberapa kali
lebih dulu (`Failing=1..4`). Itu wajar, bukan tanda patch gagal.

Kalau ingin memantau sendiri:

```bash
for i in $(seq 1 40); do
  echo "t+$((i*10))s: $(ssh <HOST_VM> 'docker inspect kimai-app --format "{{.State.Health.Status}}"')"
  sleep 10
done
```

### 5.6 Verifikasi setelah deploy

```bash
ssh <HOST_VM> '
  docker inspect kimai-app --format "image={{.Config.Image}} health={{.State.Health.Status}}"
  curl -s -o /dev/null -w "login=%{http_code}\n" http://127.0.0.1:<APP_PORT>/en/login
  df -h / | tail -1
'
```

Yang harus benar:

| Cek | Nilai benar |
|---|---|
| `image` | `kimai-custom:<versi>-hhmmss` |
| `health` | `healthy` |
| `login` | `200` |
| SRI | hash pada tag `<script>` JS = hash bundle yang disajikan (lihat 6.4 — jangan pakai `integrity` pertama, itu CSS) |
| data | jumlah timesheet & user tidak berubah |

### 5.7 Rollback

Tiga lapis, dari paling cepat ke paling menyeluruh:

**Lapis 1 — compose saja** (image masih ada di VM):

```bash
ssh <HOST_VM> 'cd /opt/kimai && ls docker-compose.yml.bak-*'
ssh <HOST_VM> 'cd /opt/kimai && cp docker-compose.yml.bak-rebuild-<stamp> docker-compose.yml && docker compose up -d'
```

**Lapis 2 — image lama di VM** (kalau `docker rmi` sudah terjadi tapi tar rollback ada):

```bash
ssh <HOST_VM> 'cd /opt/kimai && gunzip -c .rollback-image.tar.gz | docker load'
```

**Lapis 3 — image lama di WSL** (jaring terakhir):

```bash
# file dari migrasi awal
ls -lh ~/kimai-old-image-backup.tar.gz          # 315 MB
docker load < ~/kimai-old-image-backup.tar.gz   # -> kimai/kimai2:apache

# atau rollback yang dibuat rebuild.sh
ls -lh ~/kimai_kimai2_apache-backup.tar.gz
```

Catatan: image lama `kimai/kimai2:apache` **belum** punya patch `HH:MM:SS` — rollback berarti
kembali ke tampilan `HH:MM`, dan butuh bind-mount patch lama (arsip di `/opt/kimai/patch/`) kalau
fitur itu masih diinginkan.

### 5.8 Kalau skrip gagal di tengah

`rebuild.sh` punya `trap` yang otomatis, tapi hanya aktif **setelah** tahap deploy dimulai:

```text
ROLLBACK dimulai
  compose dikembalikan dari backup
  image lama dimuat ulang
  compose up -d dijalankan ulang
```

Sebelum tahap itu (fetch, build, verifikasi image), kegagalan tidak menyentuh produksi sama
sekali — cukup perbaiki penyebabnya lalu jalankan ulang.

Pesan error yang perlu dikenali:

| Pesan | Arti | Tindakan |
|---|---|---|
| `cherry-pick KONFLIK` | Source upstream berubah di file yang dipatch | Ikuti instruksi di pesan; selesaikan manual lalu commit |
| `ruang VM tidak cukup` | Disk tidak cukup untuk dua image | Deploy penuh (skrip melepas lama) atau kosongkan ruang |
| `branch ... sudah ada` | Sisa percobaan sebelumnya | `git branch -D custom-hhmmss-<versi>` |
| `container tidak healthy setelah 450s` | Startup lebih lama dari perkiraan | Cek `docker logs kimai-app`, sering karena migrasi DB |

### 5.9 Rutin yang berjalan sendiri di VM

| Jadwal | Yang terjadi |
|---|---|
| 02:15 harian | Backup lokal: `mariadb-dump` + tar `kimai-data`, retensi 14 hari di `~/backup` |
| 02:30 harian | Salinan off-site terenkripsi (retensi 30 hari) + notifikasi status |
| Tiap jam | `kimai:invoice:create` untuk user `admin` dan `<USER2>` (jika ada data yang cocok) |
| Saat VM reboot | Container naik sendiri (`restart: unless-stopped` + Docker `enabled`) |

---

## 6. Troubleshooting

### 6.1 Durasi masih `HH:MM` setelah update

```bash
# 1. Konstanta PHP di image
docker exec kimai-app php -r 'require "/opt/kimai/vendor/autoload.php";
  echo App\Utils\Duration::FORMAT_DEFAULT, PHP_EOL;'
# harus %h:%m:%s

# 2. Bundle yang benar-benar disajikan
curl -s http://127.0.0.1:<APP_PORT>/en/login | grep -oE 'app\.[a-f0-9]+\.js'
docker exec kimai-app ls /opt/kimai/public/build/app.*.js
# dua nama ini harus sama
```

Penyebab tersering: `pnpm run build` terlewat sebelum `docker build`, sehingga image berisi
bundle lama. Solusi: jalankan `./rebuild.sh` (bukan `docker build` manual).

### 6.2 Detik menampilkan angka aneh (`68`, `84`)

Itu bug lama yang sudah diperbaiki. Kalau muncul lagi, berarti bundle yang disajikan belum
memuat perbaikan:

```bash
curl -s http://127.0.0.1:<APP_PORT>/build/$(curl -s http://127.0.0.1:<APP_PORT>/en/login | grep -oE 'app\.[a-f0-9]+\.js' | head -1) | grep -c 'Math.floor(Math.abs'
# harus 1
```

### 6.3 Detik tidak bergerak / melompat 10 detik

```bash
curl -s http://127.0.0.1:<APP_PORT>/build/$(curl -s http://127.0.0.1:<APP_PORT>/en/login | grep -oE 'app\.[a-f0-9]+\.js' | head -1) | grep -c ',1e3)'
# harus 1 — kalau 0, interval masih 10000
```

### 6.3b Kolom "Mulai dari" di modal Buat Baru tidak menampilkan detik

```bash
# 1. Form type punya opsi detik?
docker exec kimai-app grep -c with_seconds /opt/kimai/src/Form/TimesheetEditForm.php
# harus >= 1

# 2. Bundle memuat ticker mode buat?
docker exec kimai-app sh -c 'grep -c _isCreateMode /opt/kimai/public/build/app.*.js'
# harus 1

# 3. Konversi format menghasilkan detik?
docker exec kimai-app php -r 'require "/opt/kimai/vendor/autoload.php";
  echo (new App\Utils\FormFormatConverter())->convert("h:mm:ss a"), PHP_EOL;'
# harus g:i:s A
```

Penyebab tersering: `pnpm run build` terlewat, atau container masih memakai image lama.
Periksa `docker inspect kimai-app --format '{{.Config.Image}}'` dan bandingkan bundle yang
disajikan dengan isi image.

### 6.4 Browser menolak menjalankan JS (aplikasi blank / error integrity)

Hash SRI di `entrypoints.json` tidak cocok dengan file bundle. Ini muncul kalau bundle diedit
manual tanpa rebuild:

```bash
docker exec kimai-app sh -c '
  SRI=$(grep -o "sha384-[A-Za-z0-9+/=]*" /opt/kimai/public/build/entrypoints.json | sed -n 2p)
  CALC="sha384-$(openssl dgst -sha384 -binary /opt/kimai/public/build/app.*.js | base64)"
  [ "$SRI" = "$CALC" ] && echo cocok || echo MISMATCH'
```

Solusi: jangan edit `public/build` langsung — ubah `assets/`, lalu `pnpm run build`.

> [!WARNING]
> Saat membandingkan SRI dari HTML, **jangan ambil atribut `integrity` pertama di halaman** —
> itu milik file CSS (`app.<hash>.css`), bukan JS, dan hasilnya selalu terlihat seperti
> MISMATCH palsu. Ambil dari tag `<script>` yang menunjuk bundle JS:
>
> ```bash
> PAGE=$(curl -s http://127.0.0.1:<APP_PORT>/en/login)
> JS=$(echo "$PAGE" | grep -oE '<script src="/build/app\.[a-f0-9]+\.js" integrity="sha384-[^"]*"' \
>      | grep -oE '/build/app\.[a-f0-9]+\.js' | head -1)
> SRI=$(echo "$PAGE" | grep -oE '<script src="/build/app\.[a-f0-9]+\.js" integrity="sha384-[^"]*"' \
>      | grep -oE 'sha384-[A-Za-z0-9+/=]+' | head -1)
> CALC="sha384-$(curl -s http://127.0.0.1:<APP_PORT>$JS | openssl dgst -sha384 -binary | base64)"
> [ "$SRI" = "$CALC" ] && echo "SRI cocok ($JS)" || echo MISMATCH
> ```

### 6.5 Container `Up` tapi `unhealthy`

| Periksa | Perintah | Arti |
|---|---|---|
| Probe terakhir | `docker inspect kimai-app --format '{{range .State.Health.Log}}exit={{.ExitCode}} {{.Output}}{{println}}{{end}}' \| tail -20` | `Connection refused` / `500` / kosong |
| DB hidup | `docker ps \| grep kimai-db` | kalau mati → semua request 500 |
| Disk | `df -h /` | sisa < 200 MB bikin PHP error |
| Log | `docker logs --tail 50 kimai-app \| grep -iE 'error\|fatal\|refused'` | penyebab sebenarnya |

> [!NOTE]
> Container `unhealthy` **tidak** di-restart otomatis oleh `restart: unless-stopped` —
> Docker hanya restart container yang *exit*, bukan yang gagal healthcheck. Jadi harus
> ditindak manual.

### 6.6 Lupa urutan diagnosa

```bash
tailscale status                                   # node online?
tailscale ping <IP_TAILSCALE>                     # jalur ke VM?
ssh <HOST_VM> 'docker ps'                           # container hidup?
ssh <HOST_VM> 'docker inspect kimai-app --format "{{.State.Health.Status}}"'
ssh <HOST_VM> 'curl -s -o /dev/null -w "%{http_code}\n" http://127.0.0.1:<APP_PORT>/en/login'
curl -s -o /dev/null -w '%{http_code}\n' http://localhost:<APP_PORT>/en/login
```

Berhenti di baris pertama yang gagal — itu akar masalahnya.

---

## 7. Yang Perlu Dipantau & Batasan yang Diketahui

### 7.1 Disk VM

| Metrik | Nilai sekarang | Ambang bahaya |
|---|---|---|
| Terpakai | sebagian besar volume kecil | > 90% |
| Sisa | terbatas (< ~1 GB) | < 200 MB → PHP error, backup gagal |
| Kebutuhan update | ~1.4 GB sementara | tidak muat tanpa melepas image lama |

### 7.2 Ketergantungan pada satu mesin build

Image hanya bisa dibangun di mesin dengan Docker + Node. VM kantor tidak sanggup (disk).
Kalau laptop build hilang, image terakhir masih ada di VM, tapi update versi berikutnya butuh
mesin lain — repo GitHub sudah memuat semua yang diperlukan untuk itu.

### 7.3 Build tidak reproducible

Tiga build dari source identik menghasilkan image ID berbeda, karena BuildKit menyertakan
attestation manifest + timestamp:

```text
344db6d8262f  ·  fff61d56da9f  ·  d92c038bfbc2
```

Perbandingan ID hanya bermakna **dalam satu run** (hasil `docker build` vs hasil `docker load`).
Jangan pernah membandingkan dengan ID lama atau ID yang ditulis di dokumentasi.

### 7.4 Security advisory dari dependency upstream

`composer audit` saat build melaporkan **3 advisory** yang memengaruhi 2 package. Ini berasal
dari dependency Kimai 2.74.0, **bukan** dari patch kustomisasi. Belum ditinjau; kalau ingin
ditangani, jalankan:

```bash
docker run --rm --entrypoint sh kimai-custom:2.74.0-hhmmss -c 'cd /opt/kimai && composer audit'
```

### 7.5 Maintenance saat Kimai rilis versi baru

Langkah minimal:

```bash
cd ~/kimai-src
./rebuild.sh <versi-baru> --build-only     # uji dulu, VM tidak disentuh
# kalau lolos dan ada waktu sepi:
./rebuild.sh <versi-baru>                  # build + kirim + deploy
```

Kalau cherry-pick konflik (kemungkinan besar kalau Kimai mengubah file JS formatter), pesan
error akan memberi instruksi. Selesaikan manual, commit, lalu jalankan ulang.

### 7.6 Template invoice, laporan, dan Rates

- **Invoice PDF/HTML dinamis:** kop, NPWP, kontak, dan instruksi pembayaran dibaca dari
  field **Invoices → Templates** (`contact`, `payment_details`, `payment_terms`) dan
  Customer yang dipilih sebagai **Penerbit faktur** (`sending_company`: company, address,
  vat_id). Tidak ada data perusahaan yang di-hardcode di template. Kosong = baris/blok
  opsional disembunyikan.
- **Label pajak:** `{{ taxRow['name']|upper }} ({{ taxRow['rate'] }}%)` menampilkan
  `VAT (0%)` (bukan `vat` huruf kecil).
- **Export PDF (`custom-laporan-id`):** renderer Export Kimai hanya mengirim daftar
  timesheet + query; tidak ada variabel perusahaan. Kop diisi manual di file VM.
  CSV/XLSX bawaan memakai format durasi `H:MM` / `[hh]:mm`, sedangkan PDF kustom
  menampilkan `HH:MM:SS`.
- **Pratinjau PDF inline:** core Kimai 2.74.0 mengirim `Content-Disposition: inline`;
  jika browser mengunduh, ubah setelan browser. Template HTML `custom-invoice-id`
  tersedia sebagai alternatif pratinjau.
- **Garis tanda tangan:** di template invoice, `.sig-line` memakai CSS `border-top`
  dengan isi `&nbsp;` (atau `customer.contact` bila ada) sehingga tampil satu garis rapi;
  teks `___________________` sudah dihapus.
- **Rates tidak retroaktif:** tarif dihitung saat timesheet disimpan. `hourly_rate = 0`
  dianggap eksplisit; kirim `PATCH /api/timesheets/{id}` dengan `{"hourlyRate": null}`
  untuk memicu hitung ulang. Prioritas Rates: **Activity → Project → Customer**;
  `Budget` = pagu uang, `Hourly quota` = kuota jam.

### 7.7 Rekomendasi keamanan & operasional

- **Backup terenkripsi + `umask 077`:** backup lokal dibuat dengan `umask 077`; salinan
  off-site wajib terenkripsi (crypt) dan retensi dibatasi. Arsip offline dokumen sensitif
  memakai GPG/AES-256 dan kuncinya disimpan terpisah.
- **Batasi akses port host:** jangan biarkan port aplikasi/agent manajemen terbuka ke
  semua antarmuka. Bind ke loopback/Tailscale atau batasi firewall; akses pengguna lewat
  HTTPS privat.
- **Kuota `journald`:** batasi ukuran journal/log agar disk kecil tidak cepat penuh;
  bersihkan build cache Docker secara berkala (`docker builder prune -f`, jangan
  `--volumes`).
- **Restore drill:** lakukan uji restore penuh database + data volume secara berkala ke
  lingkungan sementara; jangan hanya menguji dekripsi arsip. Catat hasilnya.
- **Healthcheck & pemantauan:** pertimbangkan healthcheck untuk DB dan bot, serta
  pemeriksaan berkala status container, error log, sisa disk, dan versi image.
- **Privasi repo publik:** jangan pernah commit `.env`, token, chat ID, domain/IP privat,
  log runtime, dump database, atau data pelanggan. Gunakan placeholder dan
  `docs/examples/` untuk contoh konfigurasi.

### 7.8 Perilaku Dashboard & Pengaman Input Timesheet

- **Grafik vs ringkasan (bawaan Kimai 2.74.0):** grafik harian
  `DailyWorkingTimeChart` memfilter `t.date` (`date_tz`) dalam rentang + `t.user` +
  `t.end IS NOT NULL`, tanpa batas `t.end <= akhir periode`. Ringkasan memakai
  `TimesheetRepository::queryTimeRange()` dengan `t.begin >= :from` dan
  `t.end <= :to`, sehingga entri yang `end`-nya melewati akhir hari/minggu/bulan/tahun
  tidak masuk ringkasan.
- **Cakupan user berbeda:** strip `PaginatedWorkingTimeChart` ("My working hours")
  menghitung user yang sedang login, sedangkan 4 kartu `DurationToday/Week/Month/Year`
  memanggil `getDurationForTimeRange(..., null)` = semua user. Selisih antar keduanya
  wajar (bukan bug data/cache); tidak ada cache statistik dan query dashboard tidak
  diubah oleh patch `custom-hhmmss`.
- **Pengaturan Web UI (System → Settings → Time tracking):**
  - `Allow time entries in the future` → **No** (`timesheet.rules.allow_future_times=0`)
    mencegah input `begin`/`end` masa depan.
  - `Maximum duration of a timesheet record in minutes before saving is rejected`
    (`timesheet.rules.long_running_duration`) → mis. **720** menit (12 jam), sesuaikan
    kebijakan tim. Validasi berlaku saat simpan/stop; timer berjalan dilewati dan batas
    keras 1 tahun tetap ada.
  - Opsional: set `rounding.default.begin`/`end` = **0** bila ingin detik tersimpan
    presisi tanpa pembulatan menit (default `1`).
- **Catatan operasional:** setelah mengubah nilai lewat DB/console, bersihkan cache
  (`cache:clear --env=prod` sebagai UID `33:33`) karena konfigurasi di-cache.
  `debug:config kimai` hanya membaca config bundle; verifikasi runtime lewat
  `/api/config/timesheet` atau uji validasi API. Timer yang sudah berjalan melewati
  batas harus disesuaikan `end`-nya atau limit dinaikkan sementara sebelum stop.

---

## 8. Referensi Cepat

### 8.1 Tujuh perintah yang layak dihafal

```bash
cd ~/kimai-src && git log --oneline 2.74.0..custom-hhmmss   # riwayat patch
./rebuild.sh <versi> --build-only                            # build aman
./rebuild.sh <versi>                                         # build + deploy
ssh <HOST_VM> 'docker inspect kimai-app --format "{{.Config.Image}} {{.State.Health.Status}}"'
ssh <HOST_VM> 'docker logs --tail 50 kimai-app'
ssh <HOST_VM> 'cd /opt/kimai && df -h . && ls -lh ~/backup | tail -3'
curl -s -o /dev/null -w '%{http_code}\n' http://localhost:<APP_PORT>/
```

### 8.2 Lokasi penting

| Apa | Di mana |
|---|---|
| Repo + skrip | `~/kimai-src` (WSL) |
| Compose produksi | `/opt/kimai/docker-compose.yml` (VM) |
| Data pengguna | `/opt/kimai/mysql-data`, `/opt/kimai/kimai-data` (VM) |
| Backup harian | `~/backup` (VM), retensi 14 hari |
| Arsip patch lama | `/opt/kimai/patch` (VM) — historis, sudah tidak dipakai |
| Rollback image | `~/kimai-old-image-backup.tar.gz` (WSL), `.rollback-image.tar.gz` (VM) |

### 8.3 Dokumen terkait

- [`docs/BEFORE-VS-AFTER.md`](BEFORE-VS-AFTER.md) — perbandingan ringkas **sebelum vs sesudah**
  untuk 5 area: format durasi, modal `+ Buat`, deployment & SRI, alur update, standarisasi server
- [`docs/CHANGELOG-2026-12-15.md`](CHANGELOG-2026-12-15.md) — log kronologis pekerjaan,
  termasuk semua jebakan dan cara masing-masing ditemukan
- [`docs/KIMAI-BOT.md`](KIMAI-BOT.md) — panduan bot Telegram `kimai-bot`: arsitektur,
  menu dinamis, perintah, dan catatan deployment
- [`docs/templates/README.md`](templates/README.md) — template Twig kustom (renderer,
  data perusahaan via Invoice Templates Web UI, export manual, VAT, fallback deskripsi)
  + catatan pemakaian Budget/Hourly quota/Rates
- `CHANGELOG.md` — changelog resmi Kimai upstream (tidak dimodifikasi)

---

*Panduan ini menggambarkan kondisi sistem per 15 Desember 2026. Angka disk dan status
container berubah — verifikasi dengan perintah di bagian 5.6 sebelum mengambil keputusan
berbasis dokumen ini.*
