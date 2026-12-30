# Before vs After — Kimai Custom

> Ringkasan seluruh perubahan sistem Kimai: dari **bawaan upstream + bind-mount patch**
> sampai **production saat ini** (image custom, skrip otomatis, `/opt/kimai`, repo publik).
>
> **Basis perbandingan:** Kimai 2.74.0 upstream → branch `custom-hhmmss` (commit `26227b81` di atas tag `2.74.0`).
> **Tanggal:** 30 Desember 2026

---

## TL;DR

| Area | Sebelum | Sesudah |
|---|---|---|
| **Format durasi** | `HH:MM` (detik disembunyikan) | `HH:MM:SS` global, tick 1 detik |
| **Timer aktif** | refresh 10 detik, tampak melompat | refresh **1 detik**, halus |
| **Modal `+ Buat`** | kolom mulai `HH:MM`, detik dikunci `:00` | kolom mulai `HH:MM:SS` berdetak realtime |
| **Timer mulai** | loncat ke `00:00:51` (acak) | mulai presisi `00:00:00`/`00:00:01` |
| **Dashboard tim** | counter angka (`ActiveTimesheets`/`ActiveUsersToday`), tanpa daftar per user; timer aktif & lintas tengah malam terlewat | widget opsional **Tim Hari Ini** (`TeamTodayBundle` v1.2.0 di `var/plugins/`, tanpa rebuild image): timezone dinamis per user, `fetchActiveEntries` dengan `t.begin < :tomorrowUtc` dan `fetchStoppedEntries` terpisah, status `Sedang Bekerja`/`Selesai Hari Ini`/`Belum Ada Catatan`, durasi `HH:MM:SS`, penanda `lintas hari`, alert timer 8/10/12 jam, Tab Audit khusus admin, dukungan multi-instance `uid`, tab ringkasan per Project, ekspor CSV client-side, auto-refresh opsional dengan `sessionStorage` global |
| **Deployment** | image resmi + **bind-mount 3 file** manual | **image custom** hasil `pnpm run build` + `docker build` |
| **SRI hash** | dihitung tangan (`openssl`), rawan salah | dihitung **otomatis** oleh Webpack Encore |
| **Update versi** | manual, rawan konflik & disk penuh | `./rebuild.sh <versi>` satu perintah |
| **Rollback** | tidak ada | `trap` auto-rollback + 3 lapis backup |
| **Direktori** | `/home/<USER>/kimai` | `/opt/kimai` (standar Linux) |
| **Host VM** | tertulis di repo | `.deploy.env` (git-ignored) |
| **Visibilitas repo** | private | **public** (ter-sanitasi) |

**Satu kalimat:** dari *tambalan darurat yang rapuh* menjadi *fork yang bisa dibangun ulang,
diuji, di-rollback, dan dibagikan*.

---

## 1. Format Durasi & Timer Aktif

### 1.1 Perbandingan

| Aspek | Sebelum | Sesudah |
|---|---|---|
| Konstanta PHP | `FORMAT_DEFAULT = '%h:%m'` | `FORMAT_DEFAULT = '%h:%m:%s'` |
| Padding jam | tidak ada (`1:00`) | 2 digit (`01:00:00`), >99 jam tetap utuh (`120:05:09`) |
| Detik | tidak ditampilkan | selalu ditampilkan, 2 digit |
| Tick timer aktif | `setInterval(handle, 10000)` | `setInterval(handle, 1000)` |
| Detik desimal Luxon | `45.68` → `"68"` (bug) | `Math.floor` → `45` |
| Lapisan terdampak | PHP saja (JS tidak tau `%s`) | PHP **+** 4 file `assets/js/` |

### 1.2 Contoh output

**Sebelum**

```text
DURATION
12:34          ← detik disembunyikan
01:00          ← tidak ada kolom detik
```

**Sesudah**

```text
DURATION
12:34:56       ← jam:menit:detik, padding konsisten
01:00:00
120:05:09      ← durasi panjang tidak dipotong
```

### 1.3 Jebakan: float detik dari Luxon

Luxon mengembalikan **pecahan** pada unit terkecil (`seconds`), sementara `hours`/`minutes` integer:

```js
Duration.fromISO('PT45.68S').shiftTo('hours','minutes','seconds')
// { hours: 0, minutes: 0, seconds: 45.68 }
```

`("0" + 45.68).slice(-2)` mengambil dua digit **milidetik** di belakang koma → `"68"`.

| `seconds` | Sebelum (bug) | Sesudah (`Math.floor`) |
|---|---|---|
| `45.68` | `68` | `45` |
| `7.84` | `84` | `07` |
| `0.4` | `.4` | `00` |
| `59.99` | `99` | `59` |

> [!WARNING]
> `Math.floor()` **wajib di luar** cabang negatif. Tanda negatif diambil dari nilai asli
> lebih dulu, baru dibulatkan:
>
> ```js
> if (hours < 0 || minutes < 0 || seconds < 0) {
>     hours = Math.abs(hours); minutes = Math.abs(minutes);
>     format = '-' + format;
> }
> seconds = Math.floor(Math.abs(seconds || 0));
> ```

---

## 2. Formulir Buat Timesheet (`+ Buat`)

### 2.1 Perbandingan

| Aspek | Sebelum | Sesudah |
|---|---|---|
| Kolom "Mulai dari" | `HH:MM` | `HH:MM:SS` (`step="1"`) |
| Detik saat buka modal | selalu `:00` | mengikuti jam saat ini |
| Update otomatis | tidak ada | `setInterval(..., 1000)` hanya di **mode buat** |
| Stop otomatis | n/a | berhenti di `focus`/`input`/`keydown`/`change` kolom mulai **atau** selesai |
| Cleanup | n/a | `clearInterval` di `destroyForm()` (modal ditutup) |
| Mode edit record lama | jam tetap | jam tetap (tidak berdetak) |
| Timer pertama | `00:00:51` (acak) | `00:00:00`/`00:00:01` |

### 2.2 Contoh output

**Sebelum** — buka `+ Buat` pukul 14:22:07:

```text
Mulai dari:  14:22          ← detik tersembunyi, akan disimpan sebagai 14:22:00
End:         -
Duration:    -
[Simpan]     → timer berjalan tampil 00:00:51   ← melompat karena selisih 51 detik
```

**Sesudah** — buka `+ Buat` pukul 14:22:07:

```text
Mulai dari:  14:22:07       ← berdetak 14:22:08, 14:22:09, ...
End:         -
Duration:    -
[Simpan]     → timer berjalan tampil 00:00:01   ← presisi, tidak melompat
```

### 2.3 Alur ticker

```text
buka modal + Buat (action berakhiran /create) dan end_time kosong
   │
   ├─ setInterval 1000 ms → isi begin_date + begin_time dengan DateTime.now()
   │
   ├─ user fokus / mengetik / ubah begin atau end
   │     └─ clearInterval  → input manual tidak tertimpa
   │
   └─ modal ditutup (destroyForm)
         └─ clearInterval  → tidak ada timer bocor
```

### 2.4 Empat perubahan yang saling bergantung

> [!IMPORTANT]
> Mengubah satu lapis saja tidak cukup — keempatnya harus bersama:
>
> 1. `src/Form/Type/TimePickerType.php` — opsi `with_seconds`, format `HH:mm:ss` / `h:mm:ss a`, attr `step="1"`
> 2. `src/Utils/FormFormatConverter.php` — token `ss` → PHP `s` + `PATTERN_SECONDS` untuk regex HTML
> 3. `src/Form/TimesheetEditForm.php` — `begin_time` pakai `with_seconds`, SUBMIT ambil `(int) $time->format('s')`
> 4. `assets/js/forms/KimaiTimesheetForm.js` — parser detik + ticker realtime + stop listeners

> [!NOTE]
> **Rounding bawaan Kimai tetap berlaku.** Default `timesheet.rounding.default.begin/end = 1`
> membulatkan begin/end ke menit penuh saat record **di-stop**. Itu perilaku upstream.
> Selama timer masih berjalan, jam mulai tetap presisi.

---

## 3. Deployment & Keamanan Aset (SRI)

### 3.1 Perbandingan

| Aspek | Sebelum (bind-mount) | Sesudah (custom image) |
|---|---|---|
| Image | `kimai/kimai2:apache` (resmi) | `kimai-custom:2.74.0-hhmmss` |
| Cara patch | mount 3 file `.ro` ke container | source di-patch lalu di-build |
| Build asset | **tidak** dijalankan | `pnpm run build` (Webpack Encore) |
| Nama bundle | `app.22a791f0.js` (statis, dipatch manual) | `app.ba80b50e.js` (hash isi) |
| SRI hash | dihitung tangan `openssl`, diedit ke `entrypoints.json` | dihasilkan Encore, valid otomatis |
| Riwayat perubahan | tidak ada | Git commit + review |
| Update versi | nama bundle berubah → mount patah | rebuild dari tag, bundle baru konsisten |
| `Dockerfile` | tidak diubah | tidak diubah (upstream) |

### 3.2 Contoh konfigurasi

**Sebelum** — `docker-compose.yml` (3 bind-mount)

```yaml
  kimai:
    image: kimai/kimai2:apache
    volumes:
      - ./kimai-data:/opt/kimai/var/data
      - ./patch/Duration.patched.php:/opt/kimai/src/Utils/Duration.php:ro
      - ./patch/app.patched.js:/opt/kimai/public/build/app.22a791f0.js:ro
      - ./patch/entrypoints.patched.json:/opt/kimai/public/build/entrypoints.json:ro
```

**Sesudah** — image custom, hanya data volume

```yaml
  kimai:
    image: kimai-custom:2.74.0-hhmmss
    pull_policy: never
    volumes:
      - ./kimai-data:/opt/kimai/var/data
```

### 3.3 Kenapa `pnpm run build` wajib

> [!CAUTION]
> Dockerfile resmi Kimai **tidak** menjalankan build asset:
>
> ```bash
> grep -nE 'pnpm|npm|node|encore|webpack' Dockerfile
> # -> kosong
> ```
>
> Dockerfile hanya `COPY . /opt/kimai`. `public/build` yang dipakai adalah hasil build yang
> sudah ter-commit. Tanpa `pnpm run build`, image menyajikan JavaScript lama dan patch di
> `assets/` tidak berefek apa pun.

Efek sampingnya menguntungkan: hash SRI ikut dihitung Encore, jadi tidak perlu hitung tangan.

| | Bind-mount | Build image |
|---|---|---|
| Hash SHA-384 | manual `openssl` + edit JSON | dihitung Encore |
| Rawan salah | ya → browser menolak JS | tidak (valid by construction) |
| Reproducible | tidak | konsisten dengan source |

---

## 4. Alur Pembaruan Versi & Manajemen Disk

### 4.1 Perbandingan

| Aspek | Sebelum | Sesudah |
|---|---|---|
| Perintah update | manual, banyak langkah | `./rebuild.sh <versi>` |
| Sumber tag | tidak jelas | remote `upstream` (`kimai/kimai`) |
| Cherry-pick | manual | otomatis (hanya commit source) |
| Build | manual | otomatis (encore + docker) |
| Transfer | `docker save` → file → scp | **compressed SSH pipe streaming** |
| Cek disk | tidak ada | preflight + guard (butuh 2 image) |
| Rollback | tidak ada | `trap` otomatis + rollback tar |
| Gagal cepat | setelah build 2 menit | preflight < 1 detik |
| Verifikasi | manual | otomatis (image, health, SRI, data, disk) |

### 4.2 Alur skrip

```text
preflight → fetch tag upstream → cari commit patch → branch baru
  → cherry-pick → pnpm run build → docker build → verifikasi image
  → cek disk VM → streaming → edit compose → up -d → tunggu healthy → verifikasi
```

Mode yang tersedia:

```bash
./rebuild.sh 2.75.0                 # build + kirim + deploy + verifikasi
./rebuild.sh 2.75.0 --build-only    # berhenti setelah image lokal (tanpa VM)
./rebuild.sh 2.75.0 --no-deploy     # kirim ke VM, compose tidak disentuh
./rebuild.sh                        # pakai tag terbaru dari upstream
```

### 4.3 Manajemen disk VM

> [!WARNING]
> VM hanya punya ~**941 MB** sisa dari 5.74 GB (~84% terpakai). Satu image = **1.34 GB**.
> Dua image **tidak bisa** muat bersamaan.
>
> ```text
> sisa 969 MB, perkiraan kebutuhan 1478 MB
> error ruang VM tidak cukup
> ```

Urutan aman yang dijalankan skrip (hanya kalau deploy menyusul):

```text
1. simpan image lama ke WSL        docker save | gzip  → rollback tar (~315 MB)
2. titip rollback ke VM            ukurannya diperiksa (bukan hanya exit code)
3. stop + rm container             container berhenti masih memegang image
4. docker rmi image lama           ~970 MB → ~2.2 GB bebas
5. streaming image baru            docker save | gzip | ssh 'gunzip | docker load'
6. up -d, tunggu healthy           poll 45×10 detik
```

Aturan yang tidak boleh dilanggar:

| Jangan | Lakukan |
|---|---|
| `docker rmi -f` selagi container ada | `docker rm <container>` dulu, baru `docker rmi` |
| `docker system prune -a --volumes` | `docker image prune -f` saja — `--volumes` bisa hapus data |
| `--no-deploy` saat disk kurang | skrip menolak dengan benar |

### 4.4 Rollback

| Lapis | Sumber | Kapan dipakai |
|---|---|---|
| 1 | `docker-compose.yml.bak-*` | compose berubah, image masih ada |
| 2 | `.rollback-image.tar.gz` di VM | `docker rmi` sudah terjadi |
| 3 | rollback tar di WSL | jaring terakhir |

---

## 5. Standarisasi Server & Publikasi Kode

### 5.1 Perbandingan

| Aspek | Sebelum | Sesudah |
|---|---|---|
| Direktori proyek VM | `/home/<USER>/kimai` | `/opt/kimai` |
| Label compose `working_dir` | `/home/<USER>/kimai` | `/opt/kimai` |
| UID volume `mysql-data` | `999:999` | `999:999` (utuh) |
| UID volume `kimai-data` | `33:33` | `33:33` (utuh) |
| Crontab backup | `/home/<USER>/kimai/backup.sh` | `/opt/kimai/backup.sh` |
| Crontab invoice | `cd /home/<USER>/kimai` | `cd /opt/kimai` |
| `backup.sh` | `cd /home/<USER>/kimai` | `cd /opt/kimai` |
| Target SSH di repo | tertulis di `rebuild.sh` (host alias `<HOST_VM>`) | `.deploy.env` (git-ignored) |
| Info internal di docs | IP & hostname asli | placeholder `<...>` |
| Visibilitas repo | private | **public** |

### 5.2 Prosedur pindah direktori

```bash
docker compose down                 # TANPA -v: volume tidak disentuh
sudo mv /home/<USER>/kimai /opt/kimai

# chown selektif — JANGAN -R ke dua volume
sudo chown <USER>:<USER> /opt/kimai
sudo chown <USER>:<USER> /opt/kimai/docker-compose.yml /opt/kimai/.env \
     /opt/kimai/backup.sh /opt/kimai/backup.log /opt/kimai/cron.log
sudo chown <USER>:<USER> /opt/kimai/docker-compose.yml.bak-*

cd /opt/kimai && docker compose up -d
```

> [!CAUTION]
> Jangan pernah `sudo chown -R <USER>:<USER> /opt/kimai`.
>
> | Direktori | Pemilik | Kalau di-`chown -R` |
> |---|---|---|
> | `mysql-data` | `999:999` | MariaDB gagal start |
> | `kimai-data` | `33:33` | Apache tidak bisa tulis `var/data` |
>
> `mv` dalam satu filesystem mempertahankan UID/GID. Cukup `chown` file top-level milik
> `<USER>`; volume dibiarkan.

Referensi lain yang ikut menunjuk path lama dan sudah diperbaiki: `crontab -l` (2 baris) dan
`backup.sh` baris `cd`. Tanpa itu backup 02:15 dan invoice per jam gagal diam-diam.

### 5.3 Isolasi target deploy

> [!TIP]
> `rebuild.sh` **tidak** menyimpan host VM di repo. Ia membaca dari `.deploy.env`
> (file lokal, masuk `.gitignore`, `chmod 600`) atau dari variabel environment:
>
> ```bash
> # .deploy.env — dibuat manual di mesin yang punya akses SSH ke VM
> VM_HOST=<HOST_VM>
> REMOTE_DIR=/opt/kimai
> ```
>
> Environment menang atas file:
> `VM_HOST=<host> ./rebuild.sh <versi>`. Tanpa keduanya, preflight berhenti dengan
> pesan jelas; `--build-only` tetap jalan.

### 5.4 Sanitasi sebelum publik

| Data | Sebelum | Sesudah |
|---|---|---|
| IP LAN VM | IP asli tertulis di dokumen | placeholder `<IP_VM_KANTOR>` |
| IP Tailscale | IP asli tertulis di dokumen | placeholder `<IP_TAILSCALE>` |
| Hostname SSH | hostname asli tertulis di `rebuild.sh` | placeholder `<HOST_VM>`, nilai asli di `.deploy.env` |
| Username lokal | username asli tertulis di dokumen | placeholder `<USER>` |
| Nama user kedua | username asli | placeholder `<USER2>` |
| Riwayat commit | 10 commit berisi detail internal | 1 commit squash bersih |
| Dangling commit di GitHub | masih bisa diakses via SHA | repo dihapus & dibuat ulang |

---

## 6. Ringkasan File yang Diubah

| File | Perubahan | Area |
|---|---|---|
| `src/Utils/Duration.php` | `%h:%m:%s`, padding jam + detik | 1 |
| `assets/js/plugins/KimaiDateUtils.js` | output `HH:MM:SS`, `Math.floor` float Luxon | 1 |
| `assets/js/plugins/KimaiActiveRecords.js` | tick `1000 ms` | 1 |
| `assets/js/forms/KimaiDurationForm.js` | input/parse durasi `HH:MM:SS` | 1 |
| `assets/js/forms/KimaiTimesheetForm.js` | ticker realtime mode buat + stop + parser detik | 1, 2 |
| `src/Form/Type/TimePickerType.php` | opsi `with_seconds`, attr `step="1"` | 2 |
| `src/Utils/FormFormatConverter.php` | token `ss`, `PATTERN_SECONDS` | 2 |
| `src/Form/TimesheetEditForm.php` | `begin_time` pakai detik | 2 |
| `public/build/app.ba80b50e.js` | bundle hasil Encore + SRI otomatis | 3 |
| `rebuild.sh` | otomasi build/kirim/deploy/rollback | 4 |
| `docs/examples/plugins/TeamTodayBundle/` | plugin widget **Tim Hari Ini** v1.2.0 (8 file runtime, tanpa ubah core) + `tests/TeamTodayTest.php` | Dashboard |
| `docs/**` | panduan, changelog, dokumen ini | 5 |
| `.gitignore` | `.deploy.env` | 5 |

---

## 7. Bukti Visual — Screenshot Before vs After

Semua screenshot diambil otomatis dengan Playwright + Chromium headless, viewport **1280×800**,
dari dua instance Kimai 2.74.0 dengan **data dummy identik**:

| | Before | After |
|---|---|---|
| Image | `kimai/kimai2:2.74.0` (asli) | `kimai-custom:2.74.0-hhmmss` |
| Data dummy | PT Demo Nusantara · CV Contoh Karya · Sistem Internal · Pengembangan Fitur | idem |
| User demo | `admin@demo.test`, `lead@demo.test`, `staf1..3@demo.test` | idem |

> [!NOTE]
> Data dummy dipilih sengaja: **tidak ada** data, nama, atau IP kantor di screenshot.
> Kedua instance adalah container sementara di laptop, bukan VM produksi.
> UI pada screenshot berbahasa Inggris (locale `en`) agar cocok dengan tampilan upstream.

> [!NOTE]
> Template invoice kustom **tidak disertakan** sebagai screenshot pada putaran ini
> (bukti template tetap berupa `lint:twig` + uji render di dokumen lain).

### 7.1 Timer aktif + daftar timesheet

| Before (Upstream 2.74.0) | After (Custom HH:MM:SS) |
|---|---|
| ![Timer HH:MM sebelum](img/before-timer.png) | ![Timer HH:MM:SS sesudah](img/after-timer.png) |

Yang diperhatikan:

- **Header stop-button**: `1:24` (Before) vs `01:23:52` (After) — detik kini terlihat.
- **Kolom DURATION**: `1:00` / `1:24` vs `01:00:00` / `01:23:52` — padding konsisten.
- **Pill total di judul**: `1:00` vs `01:00:00` — hanya hitungan record selesai, live entry
  tidak dijumlahkan.

### 7.2 Modal `+ Buat` — kolom "Mulai dari"

| Before (Upstream 2.74.0) | After (Custom HH:MM:SS) |
|---|---|
| ![Modal tanpa detik sebelum](img/before-modal.png) | ![Modal dengan detik sesudah](img/after-modal.png) |

- **Before**: `7:19 AM` — tanpa detik; detik selalu `:00` saat disimpan.
- **After**: `7:20:44 AM` — menit dan **detik** terlihat, dan nilainya berdetak tiap 1000 ms
  selama modal terbuka (berhenti begitu kolom disentuh).

### 7.3 Timer tepat setelah submit `+ Buat`

| Before (Upstream 2.74.0) | After (Custom HH:MM:SS) |
|---|---|
| ![Timer melompat sesudah submit, before](img/before-start.png) | ![Timer mulai presisi, after](img/after-start.png) |

| | Before | After |
|---|---|---|
| Disubmit sekitar | detik `:45` | detik `:45` |
| Jam mulai yang terkirim | `7:19 AM` (detik dibuang → `07:19:00`) | `7:20:44 AM` (detik ikut terkirim) |
| Timer di header (`~1.4s` setelah submit) | `0:00` | `00:00:01` |

> [!IMPORTANT]
> Before: jam mulai dipotong ke menit penuh (`:00`), jadi selisih 45 detik terhadap jam
> dinding **hilang**. After: detik ikut terkirim (`07:20:44`), jadi timer mulai presisi dari
> `00:00:00`/`00:00:01` sesuai latensi request.

### 7.5 Dashboard — bawaan vs `TeamTodayBundle` v1.2.0

Perbandingan widget dashboard memakai data dummy yang sama (5 user demo, 2 customer
dengan nama proyek sama `Sistem Internal`). UI berbahasa Inggris.

**Before — dashboard stock `kimai/kimai2:2.74.0`**

![Dashboard bawaan sebelum](img/before-dashboard-stock.png)

Hanya counter angka: `Active records = 1`, `Active users today = 2`, `Today = 2:00`.
Tidak ada daftar per user, status, penanda lintas hari, atau batas 12 jam.

**After — tab `Members` (`TeamTodayBundle` v1.2.0)**

![Dashboard Team Today tab Members](img/after-dashboard-members.png)

- 3 status per user: `Working Now`, `Finished Today`, `No Entries Yet`.
- Chip `cross-day` pada entri mulai `29/12` yang masih berjalan, plus chip `12h+ limit`
  (total elapsed ≥ 12 jam) dan `Auto 60s` (auto-refresh opsional, default mati).
- Tombol `Export CSV` mengekspor tab aktif secara client-side.

**After — tab `Project Summary` (agregasi per `project_id`)**

![Dashboard Team Today tab Project Summary](img/after-dashboard-project.png)

Dua klien (`PT Demo Nusantara` dan `CV Contoh Karya`) punya nama proyek sama
`Sistem Internal`, tetap terpisah rapi karena agregasi memakai `project_id`, bukan nama.

**After — tab `Audit` (khusus admin)**

![Dashboard Team Today tab Audit](img/after-dashboard-audit-admin.png)

- Badge `3`; chip `Zero rate: 1`, `Empty description: 1`, `Duration ≥12h: 1`.
- Hanya label flag — **tanpa** nominal tarif atau deskripsi mentah.

**After — tab Audit tidak tersedia untuk Teamlead**

![Dashboard Team Today tampilan teamlead tanpa tab Audit](img/after-dashboard-teamlead-no-audit.png)

Login `lead@demo.test` (`ROLE_TEAMLEAD`): tab hanya `Members` dan `Project Summary`
(tidak ada `Audit`), dan daftar user dibatasi anggota tim `Tim Demo`.

### 7.6 Cara mengambil ulang screenshot

Script Playwright yang dipakai ada di [`docs/tools/screenshot.js`](tools/screenshot.js)
(viewport 1280×800, login demo, buat data dummy):

```bash
# kedua instance jalan di port 8091 (before) & 8092 (after)
KIMAI_PASS='<password demo>' node docs/tools/screenshot.js 8091 before
KIMAI_PASS='<password demo>' node docs/tools/screenshot.js 8092 after
```

Kredensial demo dibaca dari env (`KIMAI_EMAIL` default `admin@demo.test`, `KIMAI_PASS` wajib
lewat env) — tidak ada password di repo.

> [!NOTE]
> Kalau mengambil ulang: pastikan pakai **data dummy**, jangan data kantor. Nama customer,
> project, activity, dan user demo (`admin@demo.test`) di atas sengaja generik agar aman
> untuk repo publik.

## Laporan publikasi ke repo

Plugin `v1.2.0` disalin ke `docs/examples/plugins/TeamTodayBundle/` (8 file runtime, `755`/`644`,
sha256 identik dengan sumber) dan `tests/TeamTodayTest.php` ke `docs/examples/plugins/tests/`.
Validasi container terisolasi (`--network none`, `DATABASE_URL=sqlite:////tmp/test.sqlite`):
`php -l` 4 file OK, `composer validate --no-check-publish` valid, `services.yaml` YAML OK,
`messages.id.xlf`/`messages.en.xlf` XML OK (45 unit tiap file), `kimai:plugins` →
`TeamTodayBundle 1.2.0 requires 27400`, tag widget `teamToday` terdaftar, `lint:container` OK,
`lint:twig` OK, unit test `PASS (244 assertions)`.

Status: plugin `v1.2.0` sudah ter-commit & ter-push sebagai `26227b81` di branch `custom-hhmmss`.
Perubahan dokumentasi putaran ini (tabel §7.5, §9, tautan README) belum di-commit — menunggu review.

## 8. Dashboard — Status Tim Hari Ini (`TeamTodayBundle`)

Widget opsional yang dipublikasikan sebagai contoh plugin di
[`examples/plugins/TeamTodayBundle/`](examples/plugins/TeamTodayBundle/), dipasang lewat
`/opt/kimai/var/plugins/TeamTodayBundle/` tanpa mengubah core dan tanpa rebuild image.

| Aspek | Before (Kimai 2.74.0 bawaan) | After (`custom-hhmmss` + plugin `TeamTodayBundle` v1.2.0) |
|---|---|---|
| Daftar per user | tidak ada; hanya counter angka (`ActiveTimesheets`, `ActiveUsersToday`) yang tidak membedakan user per baris | widget **Tim Hari Ini** di Dashboard menampilkan baris per user dengan status `Sedang Bekerja` / `Selesai Hari Ini` / `Belum Ada Catatan` |
| Timer aktif & lintas malam | `ActiveUsersToday` memakai `queryTimeRange` dengan `end <= akhir hari`, sehingga timer aktif (`end IS NULL`) dan entri lintas tengah malam terlewat | **query terpisah**: `fetchActiveEntries()` (`t.end IS NULL AND t.begin < :tomorrowUtc`) dan `fetchStoppedEntries()` (`t.end IS NOT NULL`, beririsan hari ini), eager join user/project/customer/activity; interval dipotong ke jendela hari ini |
| Zona waktu | helper bawaan/user | **timezone dinamis** dari `User::getTimezone()` user login (divalidasi `DateTimeZone`, fallback `Asia/Jakarta`), label lokal `WIB`/`WITA`/`WIT`, lainnya nama IANA; batas hari dikonversi ke UTC |
| Durasi & waktu | angka agregat tanpa rincian | durasi harian per user `HH:MM:SS`; timer lintas hari menampilkan tanggal+jam dan penanda `lintas hari` |
| Peringatan timer nyangkut | tidak ada | level dari total elapsed sejak `start_time` sebenarnya (tidak terpotong tengah malam; multi-timer ambil `max()`): `<8 jam` `none`, `>=8 jam` `warn` (kuning), `>=10 jam` `danger` (merah), `>=12 jam` `critical` (batas `long_running_duration`) |
| Ringkasan per Project | tidak ada | tab `Members` / `Project` (`nav nav-pills` Tabler tanpa CDN), agregasi ber-key `project_id` (`Customer — Project`), `user_count`, `active_user_count`, urut durasi terbesar |
| Tab Audit (khusus admin) | tidak ada | tab **Audit** hanya untuk admin (`isSuperAdmin()` atau `seeAll && view_rate_other_timesheet`); memeriksa entri `exported=false` `end_time IS NOT NULL` bulan berjalan dengan flag `rate_zero` (`billable=true`, `rate=0`), `empty_desc`, `long_duration` (`>= 43200` detik); maksimal 50 baris terbaru (`audit_truncated=true`), nominal tarif dan deskripsi mentah tidak dikirim ke payload/CSV |
| Ekspor data | export global lewat halaman Export | **Unduh CSV client-side** dari atribut `data-*` ter-escape Twig, mengikuti tab aktif (Members/Project/Audit), UTF-8 BOM, sanitasi *formula injection* (prefiks `'` untuk nilai berawalan `=`, `+`, `-`, `@`, `\t`, `\r`), nonaktif bila kosong; tanpa route baru |
| Multi-instance | tidak ada | semua ID DOM (root, tab, panel, tombol, checkbox, `<label for>`, `data-bs-target`/`aria-controls`) memakai suffix `uid` acak per render; script di-scope lewat `data-*`, timer di registry global per-`uid` |
| Refresh | manual reload halaman | tombol refresh + **auto-refresh opsional `Auto 60d`** (default mati, state `sessionStorage` global `'teamToday.autoRefresh'`, reload hanya saat tab aktif, interval dibersihkan saat dimatikan/`pagehide`, tanpa `onclick` inline) |
| Izin | widget counter memakai `ROLE_TEAMLEAD` / `view_all_data` | `view_other_timesheet` untuk teamlead (anggota tim dipimpin + diri sendiri); `view_all_data`/super admin = semua user enabled non-system; `ROLE_USER` tidak ditawari dan diblokir di `getData()`; tab Audit hanya admin |
| Deployment | perlu ubah core / image | cukup 8 file di `var/plugins/TeamTodayBundle/`, `chown 33:33`, `cache:clear --env=prod`, opsional restart container |

Batasan yang diketahui (v1.2.0):

- Inline `<script>` bergantung pada ketiadaan header CSP ketat di Kimai 2.74.0; bila reverse proxy menambah CSP ketat, pindahkan script ke file aset terpisah.
- Data dimuat saat halaman dashboard dibuka; auto-refresh (`Auto 60d`) bersifat opsional, default mati, dan melakukan reload halaman penuh, bukan polling parsial.
- Daftar Tab Audit dibatasi 50 temuan terbaru pada bulan berjalan; total dan jumlah per flag tetap dihitung dari seluruh baris ter-flag (`audit_truncated=true` bila terpotong).
- Tidak ada migration, route baru, atau perubahan pada core Kimai/DB.

Pratinjau visual perbandingan dashboard ada di §7.5 (5 screenshot dummy: stock vs
`Members`, `Project Summary`, `Audit`, tampilan teamlead).

Panduan pasang, rollback, dan catatan backup volume `var/plugins` ada di
[`examples/plugins/README.md`](examples/plugins/README.md).

---

## 9. Simulasi Penggunaan di Dunia Pekerjaan

Contoh alur **satu bulan kerja penuh** memakai 100% data dummy:

| Entitas | Nilai dummy |
|---|---|
| Customer | `PT Demo Nusantara`, `CV Contoh Karya` |
| Project | `Sistem Internal` (nama sama di kedua customer) |
| Activity | `Pengembangan Fitur`, `Dokumentasi Tanpa Tarif`, `Koordinasi Internal` |
| User | `admin@demo.test` (Super Admin), `lead@demo.test` (Teamlead), `staf1..3@demo.test` (User) |
| Timezone | `Asia/Jakarta` (label `WIB`) |

### 9.1 Setup awal bulan (30 menit)

1. **Struktur**: Customers → Projects → Activities. Buat 2 customer dan 1 project per
   customer (boleh nama sama, dibedakan `project_id`). Activity: `Pengembangan Fitur`
   (billable), `Dokumentasi Tanpa Tarif` (non-billable), `Koordinasi Internal`.
2. **Tarif default** di level Activity/Customer agar `billable=1` tidak berakhir `rate=0`.
   Tarif dihitung saat save dan **tidak retroaktif** — set dulu sebelum tim mencatat.
3. **Role & timezone**: `admin` = Super Admin, 1 teamlead (`ROLE_TEAMLEAD`, memimpin tim
   `Tim Demo` berisi `staf1..3`), sisanya `ROLE_USER`; timezone user `Asia/Jakarta`.
4. **Pasang widget** `teamToday`: salin `TeamTodayBundle/` ke `var/plugins/`, `chown 33:33`,
   `cache:clear --env=prod` (tanpa rebuild image), lalu pilih widget **Team Today** di
   Dashboard → Settings (tersimpan di bookmark `default` tiap user).

### 9.2 Aktivitas harian & kasus nyata

| Kejadian | Efek di Kimai | Flag Audit |
|---|---|---|
| Timer mulai/stop normal | durasi `HH:MM:SS`, tick 1 detik | — |
| Entri disimpan tanpa deskripsi | `description = NULL` | `empty_desc` |
| Timer lupa dimatikan melewati tengah malam | berjalan >24 jam, tampil `cross-day`; `long_duration` saat `duration ≥ 43200` detik (12 jam) | `long_duration` |
| Activity billable tanpa tarif | `billable=1` tapi `rate=0` saat timer **dihentikan** | `rate_zero` |

> Selama timer masih aktif (`end_time IS NULL`), Kimai memang menyimpan `rate=0` /
> `internal_rate=0` (dihitung saat berhenti) — jadi `rate_zero` hanya relevan untuk entri
> yang sudah selesai, dan widget Audit memfilter `end_time IS NOT NULL`.

### 9.3 Pemantauan harian Admin / Teamlead

- **Members**: cek 3 status (`Working Now` / `Finished Today` / `No Entries Yet`); chip
  `12h+ limit` menandai timer nyangkut, `cross-day` menandai entri lintas hari.
- **Project Summary**: agregasi per `project_id` — dua klien dengan nama proyek sama tetap
  terpisah.
- **Auto 60s** (opsional, default mati, state `sessionStorage`) untuk reload berkala;
  **Unduh CSV** mengekspor tab aktif.
- **Isolasi akses**: Teamlead hanya melihat anggota tim yang dipimpin; User biasa tidak
  ditawari widget ini. Tab **Audit** hanya ada untuk Super Admin.

### 9.4 Audit pra-invoice akhir bulan (Admin)

1. Tutup semua timer — pastikan tanpa `end_time IS NULL` (bisa juga dicek di halaman
   timesheet aktif) agar tidak ada entri setengah jalan yang ikut tertagih.
2. Buka tab **Audit**: periksa 3 flag `Zero rate`, `Empty description`, `Duration ≥12h`.
3. Perbaiki: isi deskripsi, lengkapi tarif activity lalu update entri (`PATCH
   /api/timesheets/{id}` dengan `hourlyRate: null` agar tarif dihitung ulang), potong
   durasi yang jelas salah.
4. **Hapus entri uji** (mis. entri coba-coba sebelum tutup bulan) supaya nomor faktur
   pertama periode baru tetap bersih dan tidak ada baris liar yang ikut `exported=1`.
5. Pastikan tidak ada timer aktif sebelum menutup bulan.

### 9.5 Tutup bulan & perlindungan data

- Penerbitan invoice menandai semua entri dalam rentang menjadi `exported=1`, sehingga
  tidak ditarik ulang pada proses berikutnya dan **tidak muncul lagi di tab Audit**.
- Praktik baik: batasi izin edit/hapus untuk entri `exported=1` (hanya admin, atau kunci
  periode setelah invoice terbit), dan simpan PDF invoice sebagai arsip.
- Jalankan proses penutupan bulanan di awal bulan berikutnya setelah audit selesai dan
  pastikan log menunjukkan jumlah invoice yang dibuat sesuai ekspektasi.

---

*Dokumen ini menggambarkan kondisi per 30 Desember 2026. Untuk langkah operasional detail,
lihat [`PANDUAN-FINAL-KIMAI.md`](PANDUAN-FINAL-KIMAI.md); untuk kronologi temuan teknis,
lihat [`CHANGELOG-2026-12-15.md`](CHANGELOG-2026-12-15.md).*
