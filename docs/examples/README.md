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

Panduan perilaku bot ada di [`../KIMAI-BOT.md`](../KIMAI-BOT.md). Salin isi
`kimai-bot/` ke direktori deployment, buat `.env` dari `.env.example` dengan nilai asli
(di mesin saja, mode `600`), lalu `docker compose up -d --build`.

Untuk penggunaan: salin menjadi `docker-compose.yml` / `.env`, ganti placeholder dengan
nilai mesin deployment, lalu jalankan `docker compose up -d` (atau `--build` untuk bot).
