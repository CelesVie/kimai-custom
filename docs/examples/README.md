# Contoh Konfigurasi Deployment (Sanitized)

Folder ini berisi contoh generik untuk deployment **main stack Kimai** dan **bot Telegram**.
Semua nilai rahasia, domain, alamat jaringan, dan port host memakai placeholder `<...>`.
Jangan pernah menaruh nilai asli di folder ini; simpan `.env` sebenarnya hanya di mesin
deployment dengan izin `600`.

- [`docker-compose.example.yml`](docker-compose.example.yml) — main stack: `kimai-app`
  + `kimai-db` (MariaDB) + bind mount data/template.
- Bot:
  - [`kimai-bot/.env.example`](kimai-bot/.env.example)
  - [`kimai-bot/docker-compose.example.yml`](kimai-bot/docker-compose.example.yml)
  - [`kimai-bot/Dockerfile`](kimai-bot/Dockerfile)
  - [`kimai-bot/requirements.txt`](kimai-bot/requirements.txt)

Catatan: source `bot.py` tidak disertakan di repo publik. Panduan perilaku bot ada di
[`../KIMAI-BOT.md`](../KIMAI-BOT.md).

Untuk penggunaan: salin menjadi `docker-compose.yml` / `.env`, ganti placeholder dengan
nilai mesin deployment, lalu jalankan `docker compose up -d` (atau `--build` untuk bot).
