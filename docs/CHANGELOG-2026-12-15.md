# Log Pekerjaan — 15 Desember 2026

> Catatan kronologis satu hari kerja: dari tambalan darurat lewat bind-mount,
> sampai image custom yang bisa dibangun ulang dengan satu perintah.
> Setiap angka di dokumen ini diambil dari mesin, bukan dari ingatan.

---

## TL;DR

| | |
|---|---|
| **Tujuan** | Menampilkan durasi Kimai sebagai `HH:MM:SS`, bukan `HH:MM` |
| **Masalah awal** | Format durasi **hardcoded** di source; tidak ada setting admin untuk mengubahnya |
| **Solusi akhir** | Fork Kimai + image Docker custom `kimai-custom:2.74.0-hhmmss` |
| **Repo** | [`CelesVie/kimai-custom`](https://github.com/CelesVie/kimai-custom) — public, branch `custom-hhmmss` |
| **Server tujuan** | VM kantor `<IP_VM_KANTOR>` (LAN) / `<IP_TAILSCALE>` (Tailscale) |
| **File diubah** | 5 file: `src/Utils/Duration.php` + 4 file `assets/js/` |
| **Status akhir** | Container `healthy`, login `200`, data utuh (4 timesheet, 2 user) |
| **Sisa disk VM** | 969 MB dari 5.74 GB (84% terpakai) — perlu dipantau |
| **Otomatisasi** | `./rebuild.sh <versi>` — build, kirim, deploy, verifikasi, rollback |

**Satu kalimat untuk laporan:** hari ini pekerjaan bergerak dari *tambalan sementara*
(bind-mount file ke image resmi, rapuh saat update) menjadi *fork yang bisa dibangun ulang*
(image custom + skrip otomasi + repo GitHub + rollback teruji).

---

## 1. Implementasi awal: patch via bind-mount

### 1.1 Kenapa tidak lewat setting

Langkah pertama adalah memastikan apakah ini bisa diselesaikan lewat konfigurasi. Hasilnya
tidak — format durasi tidak punya opsi konfigurasi sama sekali.

```bash
# Cari setting format durasi
docker exec kimai-app grep -rn "duration_format" /opt/kimai/src /opt/kimai/config
# -> hanya 1 hasil: nama variabel di template invoice, bukan setting

docker exec kimai-app grep -n "duration" /opt/kimai/config/packages/kimai.yaml
# -> hanya duration_increment, rounding, slot_duration
```

Nilainya **hardcoded** di satu konstanta:

```php
// /opt/kimai/src/Utils/Duration.php:20
public const FORMAT_DEFAULT = '%h:%m';

// /opt/kimai/src/Configuration/LocaleService.php:87
return Duration::FORMAT_DEFAULT;   // tidak membaca config apa pun
```

> [!IMPORTANT]
> Konstanta yang sama dipakai **dua lapis** yang berbeda:
>
> | Lapis | Lokasi | Dipakai untuk |
> |---|---|---|
> | PHP (server-rendered) | `src/Utils/Duration.php` | tabel, export, invoice, API |
> | JavaScript (client) | `public/build/app.<hash>.js` | timer berjalan, input durasi |
>
> Mengubah PHP saja membuat browser menampilkan literal `12:34:%s`, karena fungsi
> `formatAsDuration()` di JS hanya punya cabang `replace()` untuk `%h` dan `%m`.

### 1.2 Strategi pertama: bind-mount file yang dipatch

Karena image resmi tidak bisa diubah dari luar, dua file dipatch lalu di-mount read-only
ke dalam container:

```yaml
    volumes:
      - ./kimai-data:/opt/kimai/var/data
      - ./patch/Duration.patched.php:/opt/kimai/src/Utils/Duration.php:ro
      - ./patch/app.patched.js:/opt/kimai/public/build/app.22a791f0.js:ro
      - ./patch/entrypoints.patched.json:/opt/kimai/public/build/entrypoints.json:ro
```

### 1.3 Jebakan pertama: SRI hash

Kimai memuat bundle JS dengan **Subresource Integrity**:

```html
<script src="/build/app.22a791f0.js" integrity="sha384-e8JdCii7FDxs2fgBGrqpfzbb/...">
```

Kalau isi file diganti tanpa memperbarui hash di `entrypoints.json`, browser **menolak
mengeksekusinya** dan aplikasi mati total tanpa pesan yang jelas. Jadi waktu itu file ketiga
(`entrypoints.patched.json`) harus ikut dipatch dengan hash hasil hitung manual:

```bash
openssl dgst -sha384 -binary app.patched.js | base64
```

### 1.4 Jebakan kedua: detik desimal Luxon

Bug dilaporkan pengguna: angka detik yang muncul tidak wajar (`68`, `84`, `86`). Penyebabnya
Luxon mengembalikan **pecahan pada unit terkecil**:

```js
Duration.fromISO('PT45.68S').shiftTo('hours', 'minutes', 'seconds')
// -> { hours: 0, minutes: 0, seconds: 45.68 }   seconds bukan integer
```

`("0" + 45.68).slice(-2)` mengambil dua digit **milidetik** di belakang koma, bukan detik.

Reproduksi dan hasil perbaikannya:

| `seconds` | Sebelum (bug) | Sesudah |
|---|---|---|
| `45.68` | `68` | `45` |
| `7.84` | `84` | `07` |
| `12.86` | `86` | `12` |
| `0.4` | `.4` | `00` |
| `59.99` | `99` | `59` |

> [!WARNING]
> Perbaikan yang **salah** dan sempat dicoba: menaruh `Math.floor()` di dalam cabang negatif.
>
> ```js
> // SALAH — hanya berjalan untuk durasi negatif, detik positif tetap bocor
> (t < 0 || e < 0 || i < 0) && (…, i = Math.floor(Math.abs(i || 0)), n = "-" + n)
> ```
>
> Yang benar: tanda negatif diambil dari nilai asli lebih dulu, lalu `Math.floor()`
> dijalankan **tanpa syarat**.
>
> ```js
> formatAsDuration(t, e, i) {
>   let n = this.durationFormat;
>   return (t < 0 || e < 0 || i < 0) && (t = Math.abs(t), e = Math.abs(e), n = "-" + n),
>          i = Math.floor(Math.abs(i || 0)),
>          n.replace("%h", t > 9 ? t.toString() : "0" + t)
>           .replace("%m", ("0" + e).slice(-2))
>           .replace("%s", ("0" + i).slice(-2));
> }
> ```

### 1.5 Jebakan ketiga: detik tidak bergerak

Menambahkan kolom detik tanpa mengubah interval membuat tampilan melompat 10 detik sekali —
terlihat seperti aplikasi rusak.

```diff
- this._updatesHandler = setInterval(handle, 10000);   // 10 detik
+ this._updatesHandler = setInterval(handle, 1000);    // 1 detik
```

### 1.6 Batas pendekatan bind-mount

Pendekatan ini berhasil dan terverifikasi, tapi tidak berkelanjutan:

| Kelemahan | Dampak |
|---|---|
| Nama bundle berubah tiap update (`app.<hash>.js`) | Bind-mount menunjuk file yang tidak ada lagi |
| Hash SRI dihitung tangan | Rawan salah, tidak reproducible |
| File hasil edit tidak punya riwayat | Tidak bisa di-review atau dikembalikan |
| Perubahan hilang saat image di-recreate | Harus patch ulang manual setiap kali |

---

## 2. Migrasi ke Git clone + custom Docker build

### 2.1 Temuan kunci: Dockerfile resmi tidak build asset

```bash
grep -nE 'pnpm|npm|node|encore|webpack' Dockerfile
# -> kosong
```

Dockerfile resmi hanya `COPY . /opt/kimai` — artinya `public/build` yang dipakai adalah hasil
build yang **sudah ter-commit di repo**. Konsekuensi penting:

> [!TIP]
> Patch di folder `assets/` **tidak berpengaruh apa pun** sampai `pnpm run build` dijalankan.
> Efek sampingnya menguntungkan: karena Encore yang menghitung hash, SRI menjadi valid
> **otomatis** dan tidak perlu dioprek lagi.

### 2.2 Alur build yang dipakai

```bash
git clone --depth 1 --branch 2.74.0 https://github.com/kimai/kimai.git ~/kimai-src
cd ~/kimai-src && git switch -c custom-hhmmss

pnpm install --frozen-lockfile
pnpm run build          # Encore production -> bundle baru + entrypoints.json baru

docker build --build-arg BASE=apache --build-arg KIMAI=2.74.0 \
             --build-arg TIMEZONE=Asia/Jakarta \
             -t kimai-custom:2.74.0-hhmmss .
```

`BASE=apache` dipilih karena image asal yang dipakai adalah `kimai/kimai2:apache`; stage
terakhir Dockerfile adalah `prod`, jadi target default sudah tepat.

Hasil build terverifikasi:

```text
FORMAT_DEFAULT = '%h:%m:%s'
format(45296)  = 12:34:56
format(61)     = 00:01:01
bundle baru    = app.e5db79ff.js (sebelumnya app.22a791f0.js)
SRI entrypoints = hash bundle  -> cocok
```

### 2.3 Masalah disk di VM dan strategi transfer

Kondisi VM saat itu:

| Item | Ukuran |
|---|---|
| Disk VM | 5.74 GB total, **969 MB sisa** (84% terpakai) |
| Image lama | 1.34 GB |
| Image baru | 1.34 GB |

Dua image tidak mungkin muat bersamaan. Urutan yang dipakai:

```bash
# 1. Amankan image lama ke WSL (tidak makan disk VM)
ssh <HOST_VM> 'docker save kimai/kimai2:apache' | gzip -1 > ~/kimai-old-image-backup.tar.gz
gzip -t ~/kimai-old-image-backup.tar.gz    # 315 MB, valid

# 2. Lepas container DULU — container berhenti masih memegang image
ssh <HOST_VM> 'docker compose stop kimai && docker rm kimai-app'
ssh <HOST_VM> 'docker rmi kimai/kimai2:apache'   # 995 MB -> 2.3 GB bebas

# 3. Streaming image baru tanpa file sementara di VM
docker save kimai-custom:2.74.0-hhmmss | gzip -1 | ssh <HOST_VM> 'gunzip | docker load'
```

> [!WARNING]
> `docker compose stop` **tidak cukup** untuk membebaskan ruang. Container yang berhenti
> tetap memegang referensi image, sehingga `docker rmi` gagal dengan
> `conflict: unable to delete … must be forced`. Yang benar: `docker rm` container-nya
> (aman, karena data ada di bind-mount), bukan `docker rmi -f`.

Data persistent tidak disentuh sepanjang migrasi:

```text
./mysql-data  -> /var/lib/mysql   (201 MB, tetap)
./kimai-data  -> /opt/kimai/var/data
```

### 2.4 Migrasi compose

```diff
   kimai:
-    image: kimai/kimai2:apache
+    image: kimai-custom:2.74.0-hhmmss
+    pull_policy: never
     container_name: kimai-app
     volumes:
       - ./kimai-data:/opt/kimai/var/data
-      - ./patch/Duration.patched.php:/opt/kimai/src/Utils/Duration.php:ro
-      - ./patch/app.patched.js:/opt/kimai/public/build/app.22a791f0.js:ro
-      - ./patch/entrypoints.patched.json:/opt/kimai/public/build/entrypoints.json:ro
```

`pull_policy: never` penting: tanpa itu Compose mencoba menghubungi registry untuk image yang
hanya ada secara lokal.

---

## 3. Otomatisasi: `rebuild.sh`

### 3.1 Yang dilakukan skrip

```text
fetch tag upstream
  -> cari commit patch by subject
  -> branch custom-hhmmss-<versi> dari tag
  -> cherry-pick (hanya source, bukan asset)
  -> pnpm run build
  -> docker build
  -> verifikasi isi image
  -> cek disk VM
  -> streaming ke VM
  -> edit compose + up -d
  -> tunggu healthy + verifikasi
```

### 3.2 Uji nyata ke 2.75.0

Skrip diuji ke versi yang belum dipakai, bukan hanya `--help`:

| Tahap | Hasil |
|---|---|
| Fetch tag | `2.75.0` tersedia |
| Cherry-pick | lolos, auto-merge `KimaiActiveRecords.js`, 5 file `37+/16-` |
| Encore build | bundle baru `app.e1d40e02.js` |
| Docker build | `kimai-custom:2.75.0-hhmmss`, 1.3 GB, ~150 detik |
| Verifikasi image | `%h:%m:%s`, floor `1`, tick `1e3`, format `12:34:56`, SRI cocok |

### 3.3 Bug yang ketemu saat menguji jalur gagal

Empat bug ditemukan justru karena jalur gagal diuji, bukan hanya jalur sukses:

**a. Regex compose tidak cocok dengan image custom**

```python
# SALAH — gagal untuk "kimai-custom:..." karena token sudah diawali "kimai"
re.sub(r'^(\s*)image:\s*\S+kimai.*$', ...)
```

Artinya **jalur update dari image custom — satu-satunya jalur yang bakal dipakai — justru
yang paling gampang gagal.** Diganti parser berbasis indentasi blok service. Diuji 4 input
(`kimai-custom:2.74.0-hhmmss`, `kimai-custom:2.75.0-hhmmss`, `kimai/kimai2:apache`,
`kimai-custom:9.9.9-x`): image `sqldb` selalu utuh, `pull_policy` tetap satu setelah dua kali
jalan, `docker compose config` valid.

**b. `--no-deploy` masih melepas image lama**

Itu mematikan layanan padahal pengguna hanya minta mengirim image. Sekarang: kalau ruang tidak
cukup **dan** `--no-deploy`, skrip berhenti dengan instruksi dan container dibiarkan hidup.

**c. Rollback tidak dijamin ada**

Sebelum `docker rmi`, image lama dikirim sebagai rollback ke VM **dan ukurannya diperiksa**
(bukan hanya exit code). Kalau gagal, skrip berhenti daripada melepas image tanpa jaring
pengaman.

**d. Skrip menghapus dirinya sendiri saat pindah branch**

`git switch --detach <tag>` menghapus `rebuild.sh` dari working tree (tag upstream tidak punya
file itu) sementara bash masih membacanya:

```text
/usr/bin/bash: line 33: ./rebuild.sh: No such file or directory
```

Perbaikan berlapis: skrip di-`re-exec` dari salinan `/tmp` di awal, sumber pemulihan memakai
salinan itu (bukan path repo yang sudah terhapus), dan pemulihan dilakukan **tepat setelah
branch dibuat**, bukan setelah cherry-pick.

### 3.4 Pengaman yang terpasang

| Pengaman | Perilaku terverifikasi |
|---|---|
| Guard disk | `error ruang VM tidak cukup (969 MB < 1478 MB)` + instruksi |
| Trap auto-rollback | compose dikembalikan, image lama di-load ulang, `up -d` dijalankan |
| Tag tidak ada | `error tag 9.9.9 tidak ada` (exit 1) |
| Branch sudah ada | ditolak, tidak menimpa |
| VM tidak terjangkau | gagal di preflight, bukan setelah build 2 menit |
| Cherry-pick konflik | branch setengah jadi dihapus, instruksi manual diberikan |

---

## 4. Publikasi ke GitHub

### 4.1 Konfigurasi remote

```bash
origin    https://github.com/CelesVie/kimai-custom.git   # fork pribadi
upstream  https://github.com/kimai/kimai.git             # repo resmi
```

`upstream` dipertahankan supaya rilis resmi tetap terjangkau — inilah sumber tag untuk
`rebuild.sh`.

### 4.2 Masalah yang harus diselesaikan sebelum push

| Masalah | Fakta | Tindakan |
|---|---|---|
| Repo shallow | 3 commit, tag `2.74.0` = 1 commit | `git fetch --unshallow --tags upstream` → **1879 commit** |
| Refspec tag aneh | `+refs/tags/2.74.0:refs/tags/2.74.0` | reset ke `refs/heads/*` + `refs/tags/*` |
| `rebuild.sh` ter-exclude | ada di `.git/info/exclude` | baris dihapus, file di-commit |
| `gh repo create --source` gagal | flag tidak didukung versi ini | `gh repo create <nama> --private` lalu `git remote add` |

### 4.3 Hasil push, diverifikasi lewat API

```text
repo         kimai-custom | PRIVATE -> PUBLIC | default branch custom-hhmmss
branch       custom-hhmmss @ <squash-commit>
tag          2.74.0 @ 0d6c7a38
rebuild.sh   19691 bytes, mode 100755 (executable bit ikut)
riwayat      1879 commit
git status   working tree clean
```

### 4.4 Uji portabilitas pada klon bersih

Repo di-clone ulang ke `/tmp` dan skrip dijalankan **di sana** — bukan di mesin yang sudah
disiapkan. Ini menemukan bug yang tidak akan pernah terlihat di mesin asal:

> [!CAUTION]
> Klon baru dari fork hanya punya `origin` (fork sendiri), **tidak punya `upstream`**.
> Skrip waktu itu fallback ke `origin`, yang tidak pernah memuat tag rilis baru — sehingga
> janji "satu perintah" palsu di mesin lain.
>
> Perbaikan: skrip menambahkan `upstream` otomatis kalau belum ada.
>
> ```text
> remote 'upstream' ditambahkan -> https://github.com/kimai/kimai.git
> ```

---

## 5. UX: detik pada kolom "Mulai dari" di modal Buat Baru

### 5.1 Masalah

Modal `+ Buat` menampilkan kolom **Mulai dari** hanya `HH:MM`. Detiknya selalu `:00`, jadi timer
yang baru dibuat langsung tampil `00:00:51` — bukan karena bug, tapi karena jam mulai tersimpan
di menit penuh sementara jam dinding sudah berjalan 51 detik.

### 5.2 Akar masalah di source

Tiga hal yang harus diubah bersamaan; mengubah satu saja tidak cukup.

| Lapis | Temuan |
|---|---|
| `TimePickerType` | Format waktu **hardcoded** `'HH:mm'` / `'h:mm a'`, tidak ada opsi detik |
| `FormFormatConverter` | Tidak punya mapping token `ss` → PHP `s`, jadi `HH:mm:ss` mustahil |
| `TimesheetEditForm::addBegin` | Saat SUBMIT, detik **dipaksa** `$seconds = 0` kecuali record lama dengan jam sama |
| `KimaiTimesheetForm.js` | `_formatTimeForParsing()` membuang detik; tidak ada ticker di mode buat |

### 5.3 Perubahan

**Backend**

```php
// TimePickerType: opsi baru
'with_seconds' => false,     // default tetap kompatibel
// time_format jadi 'HH:mm:ss' atau 'h:mm:ss a' bila aktif
// buildView menambah attr step="1" supaya input HTML5 tidak membulatkan

// FormFormatConverter
'ss' => 's',                              // ICU -> PHP
public const PATTERN_SECONDS = '([0-5][0-9])';
$pattern = str_replace('ss', self::PATTERN_SECONDS, $pattern);

// TimesheetEditForm::addBegin
'with_seconds' => true,
// SUBMIT: ambil detik dari nilai yang dikirim, bukan dipaksa 0
$seconds = (int) $time->format('s');
```

**Frontend**

```js
// hanya mode buat (action berakhiran /create) DAN end_time kosong
if (this._isCreateMode(form) && this._endTime.value === '') {
    this._beginTicker = setInterval(() => {
        if (this._endTime.value !== '') { this._stopBeginTicker(); return; }
        this._applyDateToField(DateTime.now(), this._beginDate, this._beginTime);
    }, 1000);
}
```

Ticker dihentikan oleh `focus`/`input`/`keydown`/`change` pada kolom begin **atau** end, dan
dibersihkan di `destroyForm()` saat modal ditutup.

### 5.4 Hasil uji di container terisolasi (port 8090)

| Uji | Hasil |
|---|---|
| Modal buat: kolom tampil detik | `2:35:03 AM`, format `h:mm:ss A`, `step=1` |
| Detik berjalan realtime | `2:35:06 → 2:35:09 → 2:35:11` |
| Fokus ke kolom begin | ticker berhenti (`2:36:37` tetap selama 5 detik) |
| Submit tanpa interaksi | timer aktif `00:00:01`, DB `02:40:39` (detik tersimpan) |
| Ubah manual `2:30:05 AM` lalu simpan | tersimpan `02:30:05`, tanpa error validasi |
| Mode edit record lama | `2:30:05 AM` tetap, tidak berdetak |
| `with_seconds` di image | 2 baris, token `ss` ada, `_isCreateMode` ada di bundle |

Satu catatan penting dari uji ini: **rounding bawaan Kimai** (`begin: 1`, `end: 1` menit) tetap
membulatkan record yang **sudah di-stop** ke menit penuh. Itu perilaku upstream, bukan efek patch —
jam mulai tetap presisi selama timer masih berjalan.

---

## 6. Kondisi akhir hari ini

| Komponen | Status |
|---|---|
| Container `kimai-app` | `healthy` (failing=0) |
| Image | `kimai-custom:2.74.0-hhmmss` |
| Login | HTTP `200` |
| Data | 4 timesheet, 2 user (`admin`, `<USER2>`) |
| Akses Windows | `http://localhost:8001` → `302` |
| Akses tailnet | `http://<IP_TAILSCALE>:8001` → `302` |
| Disk VM | 969 MB sisa, 84% terpakai |
| Repo GitHub | public, branch + tag terunggah, `rebuild.sh` executable |
| Rollback tersedia | `~/kimai-old-image-backup.tar.gz` (315 MB) + 3 backup compose |

### Yang belum diselesaikan

- **Disk VM 84%.** Migrasi tidak memperburuk, tapi tidak menyelesaikan. Update berikutnya
  butuh ~1.4 GB sementara. Kandidat pembersihan: `nginx:alpine` (103 MB, tidak terpakai).
- **3 security advisory** dilaporkan `composer audit` saat build (dari dependency upstream,
  bukan dari patch). Belum ditinjau.
- **Build tidak reproducible.** Tiga build identik menghasilkan ID berbeda (`344db6d8262f`,
  `fff61d56da9f`, `d92c038bfbc2`) karena BuildKit menyertakan attestation + timestamp.
  Perbandingan ID hanya bermakna dalam satu run.
- **Rounding bawaan Kimai** membulatkan begin/end ke menit penuh saat record di-stop. Kalau ingin
  detik bertahan setelah stop, atur `timesheet.rounding.default.begin/end = 0` di system config.

---

## 7. Pindah direktori aplikasi VM: `~/kimai` -> `/opt/kimai`

Permintaan tim: direktori aplikasi mengikuti standar Linux (`/opt`). Ini **bukan**
sekadar `mv` — ada tiga hal menyamping yang ikut rusak kalau tidak diperbaiki.

### 7.1 Prosedur yang dijalankan

```bash
ssh <HOST_VM>
cd /home/<USER>/kimai
docker compose down                 # TANPA -v: volume tidak disentuh

sudo mv /home/<USER>/kimai /opt/kimai

# chown selektif — JANGAN -R ke dua volume berikut
sudo chown <USER>:<USER> /opt/kimai
sudo chown <USER>:<USER> /opt/kimai/docker-compose.yml /opt/kimai/.env \
     /opt/kimai/backup.sh /opt/kimai/backup.log /opt/kimai/cron.log
sudo chown <USER>:<USER> /opt/kimai/docker-compose.yml.bak-*

cd /opt/kimai && docker compose up -d
```

### 7.2 Kenapa `chown -R` dilarang di dua direktori itu

| Direktori | Pemilik | Kalau di-`chown -R` ke `<USER>` |
|---|---|---|
| `mysql-data` | `999:999` | MariaDB gagal start (datadir milik user lain) |
| `kimai-data` | `33:33` (`www-data`) | Apache tidak bisa tulis `var/data` |

`mv` di dalam filesystem yang sama mempertahankan UID/GID — jadi cukup `chown` file milik
`<USER>` di top-level, volume dibiarkan. Diverifikasi: sesudah `mv` dan `chown`, `mysql-data`
tetap `999:999` dan `kimai-data` tetap `33:33`.

### 7.3 Yang ikut rusak kalau cuma `mv` (dan sudah diperbaiki)

Ditemukan sebelum pindah, bukan sesudah:

| Lokasi | Isi lama | Dampak kalau dibiarkan |
|---|---|---|
| `crontab -l` baris 1 | `/home/<USER>/kimai/backup.sh` | backup harian gagal 02:15 |
| `crontab -l` baris 2 | `cd /home/<USER>/kimai && docker compose exec …` | invoice per jam gagal |
| `/opt/kimai/backup.sh` baris 4 | `cd /home/<USER>/kimai` | `docker compose` tidak menemukan project |

Ketiganya diubah ke `/opt/kimai`. `backup.sh` diuji manual setelah pindah:
`backup ok: 6 file`, tar berisi `kimai-data/ .env docker-compose.yml`.

### 7.4 Verifikasi pasca-pindah

| Cek | Hasil |
|---|---|
| Label `com.docker.compose.project.working_dir` | `/opt/kimai` untuk `kimai-app` **dan** `kimai-db` |
| Mount | `/opt/kimai/kimai-data -> /opt/kimai/var/data`, `/opt/kimai/mysql-data -> /var/lib/mysql` |
| `healthy` | t+150s (warmup normal 2–4 menit) |
| Login | HTTP `200` |
| Data | 6 timesheet, 2 user (`admin`, `<USER2>`) — utuh |
| `/home/<USER>/kimai` | sudah tidak ada |
| Disk | 914 MB sisa, 85% |

### 7.5 `rebuild.sh` menyesuaikan

- `REMOTE_DIR` default: `/home/<USER>/kimai` -> `/opt/kimai`.
- Preflight baru: **cek `$REMOTE_DIR/docker-compose.yml` ada** dan **cocok dengan label
  `working_dir` container yang berjalan** — gagal cepat sebelum build 2 menit, bukan setelahnya.
  Sudah diuji dua arah:
  - `REMOTE_DIR=/opt/kimai` → `ok REMOTE_DIR=/opt/kimai (compose ditemukan, cocok dengan container berjalan)`
  - `REMOTE_DIR=/home/<USER>/kimai` → `error REMOTE_DIR salah atau tidak ada …` (exit 1)

---

## 8. Ringkasan commit hari ini

| Bagian | Isi |
|---|---|
| Patch inti | PHP + 4 file JS: durasi `HH:MM:SS`, floor detik Luxon, tick 1 detik |
| Patch detik modal | `with_seconds` pada `begin_time`, token `ss`, ticker realtime mode buat |
| Aset | bundle Encore `app.ba80b50e.js` + `entrypoints.json` (SRI otomatis) |
| Otomatisasi | `rebuild.sh` — build, kirim, deploy, rollback; target dari `.deploy.env` |
| Dokumentasi | `docs/PANDUAN-FINAL-KIMAI.md`, `docs/CHANGELOG-2026-12-15.md` |

Riwayat publik di branch `custom-hhmmss` adalah **satu commit squash** di atas tag `2.74.0`.

---

*Dokumen ini dibuat 15 Desember 2026. Angka disk, hash, dan status container diambil langsung
dari mesin pada hari tersebut; untuk kondisi terkini jalankan pemeriksaan di
`docs/PANDUAN-FINAL-KIMAI.md` bagian operasional.*
