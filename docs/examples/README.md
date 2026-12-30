# Contoh Konfigurasi Deployment (Sanitized)

Folder ini berisi contoh generik untuk deployment **main stack Kimai** dan **bot Telegram**.
Semua nilai rahasia, domain, alamat jaringan, dan port host memakai placeholder `<...>`.
Jangan pernah menaruh nilai asli di folder ini; simpan `.env` sebenarnya hanya di mesin
deployment dengan izin `600`.

- [`docker-compose.example.yml`](docker-compose.example.yml) — main stack: `kimai-app`
  + `kimai-db` (MariaDB) + bind mount data/template.
- Bot:
  - [`kimai-bot/bot.py`](kimai-bot/bot.py) — source bot (membaca konfigurasi dari env)
  - [`kimai-bot/.env.example`](kimai-bot/.env.example)
  - [`kimai-bot/docker-compose.example.yml`](kimai-bot/docker-compose.example.yml)
  - [`kimai-bot/Dockerfile`](kimai-bot/Dockerfile)
  - [`kimai-bot/requirements.txt`](kimai-bot/requirements.txt)
- Plugin contoh:
  - [`plugins/TeamTodayBundle/`](plugins/TeamTodayBundle/) — widget Dashboard **Tim Hari Ini** (`teamToday`, `TeamTodayBundle` v1.2.0, membutuhkan Kimai 2.74.0 / `27400`); dipasang di `var/plugins/` tanpa rebuild image. Versi ini menambah timezone dinamis per user (fallback `Asia/Jakarta`), `fetchActiveEntries` dengan `t.begin < :tomorrowUtc` dan `fetchStoppedEntries` terpisah, Tab Audit khusus admin, dukungan multi-instance lewat suffix `uid`, peringatan timer 8/10/12 jam, tab ringkasan per Project, ekspor CSV client-side ter-sanitasi, dan auto-refresh opsional `Auto 60d` dengan `sessionStorage` global.
  - [`plugins/tests/TeamTodayTest.php`](plugins/tests/TeamTodayTest.php) — unit test logika plugin dengan data dummy (`244 assertions`, container uji terisolasi, bukan DB produksi).
  - Panduan pasang, izin, dan rollback: [`plugins/README.md`](plugins/README.md).
  - Bukti visual dashboard (Before stock vs After `TeamTodayBundle` v1.2.0) ada di
    [`../img/`](../img/) — lihat tabel/embed di [`../BEFORE-VS-AFTER.md`](../BEFORE-VS-AFTER.md)
    §7.5 dan simulasi alur satu bulan kerja di §9.

Panduan perilaku bot ada di [`../KIMAI-BOT.md`](../KIMAI-BOT.md). Salin isi
`kimai-bot/` ke direktori deployment, buat `.env` dari `.env.example` dengan nilai asli
(di mesin saja, mode `600`), lalu `docker compose up -d --build`.

Untuk penggunaan: salin menjadi `docker-compose.yml` / `.env`, ganti placeholder dengan
nilai mesin deployment, lalu jalankan `docker compose up -d` (atau `--build` untuk bot).
