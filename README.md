<p align="center">
    <img src="https://raw.githubusercontent.com/kimai/images/main/repository-header.png" alt="Kimai logo">
</p>

<p align="center">
    <a href="https://github.com/kimai/kimai/actions"><img alt="CI Status" src="https://github.com/kimai/kimai/actions/workflows/testing.yaml/badge.svg"></a>
    <a href="https://codecov.io/gh/kimai/kimai"><img alt="Code Coverage" src="https://codecov.io/gh/kimai/kimai/branch/main/graph/badge.svg"></a>
    <a href="https://packagist.org/packages/kimai/kimai"><img alt="Latest stable version" src="https://poser.pugx.org/kimai/kimai/v/stable"></a>
</p>

## Varian Kustom — Kimai 2.74.0 (`custom-hhmmss`)

Repo ini adalah fork Kimai 2.74.0 untuk kebutuhan operasional tim: pencatatan waktu
presisi detik, kontrol mobile lewat bot Telegram, invoice/laporan kustom, dan backup
berlapis. Semua data produksi serta konfigurasi rahasia disimpan di luar repo.

**Ringkasan fitur**

- Durasi `HH:MM:SS` di tabel, timer berjalan, form input waktu, dan modal buat baru.
- Export/invoice kustom: PDF & HTML dengan data perusahaan dinamis dari Web UI Kimai,
  serta laporan Export PDF dengan durasi `HH:MM:SS`.
- Bot Telegram `kimai-bot` untuk `/menu`, `/status`, `/rekap`, `/mulai`, `/stop`, `/batal`,
  catatan timesheet, dan pengingat timer otomatis (`bot.py` ada di `docs/examples/kimai-bot/`;
  `.env`, token, dan data produksi tetap tidak ikut repo).
- Plugin contoh Kimai `TeamTodayBundle` v1.2.0 — widget Dashboard **Tim Hari Ini** (`teamToday`)
  di `docs/examples/plugins/TeamTodayBundle/`, dipasang lewat `var/plugins/` tanpa rebuild image:
  timezone dinamis per user, `fetchActiveEntries` dengan `t.begin < :tomorrowUtc`, Tab Audit khusus admin,
  multi-instance `uid`, peringatan timer 8/10/12 jam, ringkasan per Project, ekspor CSV,
  auto-refresh opsional dengan `sessionStorage` global.
- Panduan operasional: backup terenkripsi, praktik keamanan, dan prosedur rebuild/rollback.

**Arsitektur singkat**

```text
Browser (HTTPS privat) ──► kimai-app 2.74.0 ──► kimai-db (MariaDB)
Telegram ──► kimai-bot ──► REST API Kimai (jaringan internal)
Template .twig ──► Invoice PDF/HTML + Export PDF
Backup terjadwal ──► arsip terenkripsi (lokal/cloud) + arsip offline GPG
```

**Dokumentasi**

- [`docs/PANDUAN-FINAL-KIMAI.md`](docs/PANDUAN-FINAL-KIMAI.md) — arsitektur, kustomisasi,
  operasional, troubleshooting, dan rekomendasi keamanan.
- [`docs/KIMAI-BOT.md`](docs/KIMAI-BOT.md) — arsitektur bot, perintah, menu dinamis,
  pengingat, deployment `--build`, dan sanitasi.
- [`docs/templates/README.md`](docs/templates/README.md) — template invoice/laporan,
  pemetaan variabel Twig, alur data perusahaan via Invoice Templates, VAT, dan Rates.
- [`docs/BEFORE-VS-AFTER.md`](docs/BEFORE-VS-AFTER.md) — perbandingan lengkap Before vs
  After (format `HH:MM:SS`, modal input, build/SRI, rebuild, dashboard `TeamTodayBundle`),
  bukti visual di `docs/img/` (§7), dan **§9 simulasi penggunaan satu bulan kerja**.
- [`docs/examples/`](docs/examples/README.md) — contoh konfigurasi deployment generik
  + source `bot.py` (semua nilai rahasia memakai placeholder).
- [`docs/examples/plugins/README.md`](docs/examples/plugins/README.md) — plugin contoh
  `TeamTodayBundle` ("Tim Hari Ini"): cara pasang, izin, rollback, dan catatan backup.

---

<h1 align="center">Kimai<br>#1 Open-Source Time-Tracker</h1>

Kimai is a professional grade time-tracking application, free and open-source. 
It handles use-cases of freelancers as well as companies with dozens or hundreds of users. 
Kimai was build to track your project times and ships with many advanced features, including but not limited to:

JSON API, invoicing, data exports, multi-timer and punch-in punch-out mode, tagging, multi-user - multi-timezones - multi-language ([over 30 translations existing](https://hosted.weblate.org/projects/kimai/)!),
authentication via SAML/LDAP/Database, two-factor authentication (2FA) with TOTP, customizable role and team permissions, responsive design,
user/customer/project specific rates, advanced search & filtering, money and time budgets, advanced reporting, support for [plugins](https://www.kimai.org/store/)
and so much more.

### Links

- [Home](https://www.kimai.org) — Kimai project homepage
- [Blog](https://www.kimai.org/en/blog/) — Read the latest news
- [Documentation](https://www.kimai.org/documentation/) — Learn how to use Kimai
- [Newsletter](https://www.kimai.org/en/newsletter) - Subscribe and get notified about new releases and important updates

### Requirements

- PHP 8.2 minimum with support for 8.3, 8.4, 8.5
- MariaDB / MySQL: oldest maintained LTS release (MariaDB >= [10.6](https://endoflife.date/mariadb) or MySQL >= [8.4](https://endoflife.date/mysql)) or newer
- A webserver and subdomain (subdirectory is not supported)
- PHP extensions: `gd`, `intl`, `json`, `mbstring`, `pdo`, `tokenizer`, `xml`, `xsl`, `zip`

## Installation

- Caddy with Docker-Compose at [Hetzner](https://www.kimai.org/documentation/hosting-hetzner-cloud.html) and [DigitalOcean](https://www.kimai.org/documentation/hosting-digital-ocean.html)
- [SSH setup](https://www.kimai.org/documentation/installation.html) with Git and Composer
- [Docker images](https://hub.docker.com/r/kimai/kimai2) with FPM only or incl. Apache
- [Synology](https://www.kimai.org/documentation/synology.html) user can host the Docker version 
- [Developer setups](https://www.kimai.org/documentation/developers.html) if you want to create Kimai integrations

There are more documented ways for [on-premise hosting](https://www.kimai.org/documentation/chapter-on-premise.html). 

And if you don't want to host Kimai, you can use the [Cloud version](https://www.kimai.cloud/) of it.

### Updating Kimai

- [Update Kimai](https://www.kimai.org/documentation/updates.html) — get the latest version
- [UPGRADING guide](UPGRADING.md) — version specific steps

### Plugins

- [Plugins](https://www.kimai.org/store/) — paid and free plugin marketplace
- [Developer documentation](https://www.kimai.org/documentation/developers.html) — how to create a plugin

## Roadmap and releases

You can see a rough development [roadmap](https://roadmap.kimai.org/roadmap), which is open for changes and input from the community, your [ideas](https://roadmap.kimai.org/) are welcome.

Release versions will be created on a regular basis, every couple of weeks latest.

## Contributing

You want to contribute to this repository? This is so great!
The best way to start is to open a [bug report](https://github.com/kimai/kimai/issues) or [feature request](https://roadmap.kimai.org) or a [discussion](https://github.com/kimai/kimai/discussions) for questions, support and such.

In case you want to contribute, but you wouldn't know how, here are some suggestions:

- Spread the word: Please [write a testimonial for our Wall of love](https://love.kimai.org), vote for Kimai on any software platform, you can toot or tweet about it, share it on LinkedIn, Reddit and any other social media platform!
- [Translate Kimai into your language](https://hosted.weblate.org/engage/kimai/), or help to improve the existing translations, many languages look for a contributor
- Answer questions: You know the answer to another user's problem? Share your knowledge.
- Something can be done better? An essential feature is missing? Create a feature request.
- Report bugs makes Kimai better for everyone.
- You don't have to be programmer, the documentation and translation could always use some attention.
- Sponsor the project: free software costs money to create!

There is one simple rule in our "Code of conduct": Don't be an ass!

## Follow Kimai

- Mastodon: [@kimai](https://phpc.social/@kimai)
- Youtube: [@kimai_org](https://www.youtube.com/@kimai_org)
- LinkedIn: [@kimai-org](https://www.linkedin.com/company/kimai-org/)
- Reddit: [r/kimai](https://www.reddit.com/r/kimai/)

### Credits

Kimai is based on modern technologies and frameworks such as [PHP](https://www.php.net/),
[Symfony](https://github.com/symfony/symfony) and [Doctrine](https://github.com/doctrine/),
[Bootstrap](https://github.com/twbs/bootstrap) and [Tabler](https://tabler.io/),
and [countless](composer.json) [others](package.json).

