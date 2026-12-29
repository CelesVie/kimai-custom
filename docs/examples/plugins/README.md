# TeamTodayBundle — Widget Dashboard "Tim Hari Ini"

Plugin contoh Kimai untuk menampilkan ringkasan aktivitas tim **hari ini** di Dashboard:
siapa yang sedang bekerja, sudah menyelesaikan catatan hari ini, dan belum punya catatan.

- **Nama plugin:** `TeamTodayBundle` (v1.2.0, require Kimai `27400` / v2.74.0)
- **Widget ID/judul:** `teamToday` / `team_today.title` ("Tim Hari Ini")
- **Lokasi pasang:** `var/plugins/TeamTodayBundle/` di dalam container Kimai (tanpa rebuild image Kimai)
- **Ukuran:** 8 file runtime (komponen utama: `Widget/TeamToday.php`, `Resources/views/widget-teamtoday.html.twig`; terjemahan `id`/`en` masing-masing 45 `<trans-unit>`)

## Cara kerja singkat

- Mengambil user `enabled` non-system sesuai cakupan izin, lalu membaca timesheet dengan **query terpisah** (bukan satu kondisi `OR`):
  1. `fetchActiveEntries()` — timer aktif (`t.end IS NULL AND t.begin < :tomorrowUtc`).
  2. `fetchStoppedEntries()` — entri berhenti yang beririsan dengan hari ini
     (`t.end IS NOT NULL`, `t.begin < :tomorrowUtc`, `t.end > :todayUtc`).
  3. `fetchAuditEntries()` — khusus admin, entri `exported=false` di bulan berjalan
     (lihat bagian Tab Audit).
  Semua query memakai eager join `user`/`project`/`customer`/`activity` sehingga tidak ada
  N+1 query per user, dan seluruh parameter DQL di-bind (tanpa interpolasi input).
- Batas hari dihitung di **zona waktu user yang login** (`User::getTimezone()`), divalidasi
  dengan `DateTimeZone` dan fallback ke `Asia/Jakarta` bila kosong/tidak valid, lalu
  dikonversi ke UTC untuk dibandingkan dengan kolom `start_time`/`end_time` yang disimpan
  UTC. Label zona waktu yang ditampilkan: `WIB` (`Asia/Jakarta`), `WITA` (`Asia/Makassar`),
  `WIT` (`Asia/Jayapura`); zona lain menampilkan nama IANA apa adanya.
- Status per user:
  1. **Sedang Bekerja** — ada timer aktif (`end IS NULL`).
  2. **Selesai Hari Ini** — ada entri berhenti yang beririsan dengan hari ini.
  3. **Belum Ada Catatan** — user enabled non-system tanpa keduanya.
- Durasi hari ini = jumlah interval yang dipotong ke jendela hari ini
  (`max(0, min(end/now, besok) - max(begin, hariIniMulai))`), diformat `HH:MM:SS`
  memakai `App\Utils\Duration::format()`.
- Timer aktif yang dimulai sebelum hari ini ditampilkan dengan tanggal+jam lokal dan
  penanda **`lintas hari`**. Tidak memakai `date_tz` atau `countActiveUsers()` karena
  keduanya melewatkan timer aktif/lintas malam.

## Peringatan timer nyangkut (8 / 10 / 12 jam)

Dihitung dari **total elapsed sejak `start_time` sebenarnya** (`now - begin`), tidak
terpotong tengah malam. Untuk multi-timer milik satu user diambil nilai `max()`.

| Total elapsed | Level | Tampilan |
|---|---|---|
| `< 8 jam` | `none` | tanpa badge |
| `>= 8 jam` | `warn` | badge kuning |
| `>= 10 jam` | `danger` | badge merah |
| `>= 12 jam` | `critical` | badge merah tebal (batas `long_running_duration`) |

Ambang ini sejalan dengan pengaturan `timesheet.rules.long_running_duration` (12 jam).
Durasi hari ini (`duration`) dan elapsed timer aktif (`active_elapsed`) tetap dua angka
terpisah supaya timer lintas malam bisa ditandai walau porsi hari ini masih kecil.

## Ringkasan per Project

Tab **Members** / **Project** memakai `nav nav-pills` Tabler (JS Bootstrap sudah ada di
bundle `app`, tanpa CDN). Agregasi ber-key `project_id` (bukan nama — dua customer bisa
punya nama project sama), label `Customer — Project`, berisi `user_count`,
`active_user_count`, dan durasi terpotong hari ini, diurutkan dari durasi terbesar.

## Tab Audit (khusus admin)

Tab **Audit** hanya dirender untuk admin (`isSuperAdmin()` atau `seeAll && view_rate_other_timesheet`);
`ROLE_TEAMLEAD` dan `ROLE_USER` tidak mendapat tab/panel/atribut CSV audit dan query audit
tidak dijalankan. Data yang diperiksa: entri `exported=false` dan `end_time IS NOT NULL`
pada bulan berjalan sampai akhir hari ini (menurut timezone user login), dengan 3 flag:

| Flag | Kondisi |
|---|---|
| `rate_zero` | `billable=true` dan `rate=0` |
| `empty_desc` | `description` `NULL` atau whitespace saja |
| `long_duration` | `duration >= 43200` detik (12 jam) |

Daftar dibatasi maksimal 50 baris terbaru (`audit_truncated=true` bila total temuan > 50);
ringkasan jumlah per flag dihitung dari seluruh baris ter-flag. Privasi: nominal tarif
(`rate`/`internal_rate`/`hourly_rate`) dan deskripsi mentah **tidak** dikirim ke payload
Twig maupun CSV — hanya tanggal lokal (`Y-m-d`), nama user, `Customer — Project`,
durasi terformat, dan daftar flag.

## Multi-instance & keamanan DOM

Semua ID DOM (root, tab, panel, tombol export/refresh, checkbox dan `<label for>`,
termasuk `data-bs-target`/`aria-controls`) memakai suffix `uid` acak per render sehingga
dua instance widget di satu halaman tidak bentrok. Script di-scope ke elemen root lewat
`data-*` (tanpa selector ID global), timer auto-refresh disimpan di registry global per-`uid`,
dan state on/off memakai key `sessionStorage` global `'teamToday.autoRefresh'` agar tetap
aktif setelah `window.location.reload()`.

## Unduh CSV (client-side, tanpa route baru)

Tombol **Unduh CSV** membangun file di browser dari atribut `data-*` yang di-escape Twig
(`json_encode|e('html_attr')`), jadi tidak ada endpoint/route baru di server. Ekspor
mengikuti **tab yang sedang aktif** (Members / Project / Audit); atribut `data-csv-audit`
dan `data-csv-header-audit` hanya dirender saat `can_audit=true`.

- UTF-8 BOM agar Excel membaca karakter Indonesia dengan benar.
- Sanitasi *formula injection*: sel yang setelah trim berawalan `=`, `+`, `-`, `@`, `\t`,
  atau `\r` diberi prefiks tanda kutip tunggal (`'`).
- Tombol dinonaktifkan saat tidak ada baris data.
- Isi CSV: tabel sesuai tab aktif (tanpa nominal tarif/deskripsi mentah).

## Auto-refresh opsional (`Auto 60d`)

- **Default mati**; aktif hanya bila user menyalakan switch di header widget.
- State disimpan di `sessionStorage` dengan key global tetap (`'teamToday.autoRefresh'`,
  tanpa suffix `uid`) agar tetap aktif setelah reload; reload hanya saat tab aktif
  (`document.visibilityState === 'visible'`), interval dibersihkan saat dimatikan atau
  `pagehide`, dan registry timer per-`uid` mencegah duplikasi interval bila ada beberapa
  instance widget.
- Tanpa `onclick` inline; semua handler dipasang lewat `addEventListener`.

## Izin akses

- `getPermissions()` = `['view_other_timesheet']` — widget hanya ditawarkan di menu
  "Add widget" untuk role yang berhak (umumnya teamlead/admin/super admin).
- Defense-in-depth di `getData()`:
  - `view_all_data` atau `ROLE_SUPER_ADMIN`: semua user `enabled` non-system.
  - `view_other_timesheet` (teamlead): hanya anggota tim yang dipimpin + diri sendiri.
  - Kondisi lain (termasuk `ROLE_USER` biasa): mengembalikan daftar kosong dan
    `allowed=false`; widget tetap tersembunyi.
- Tab **Audit** hanya untuk `isSuperAdmin()` atau (`seeAll && view_rate_other_timesheet`);
  role lain tidak melihat tab/panel/atribut audit dan query audit tidak dieksekusi.
- User disabled dan akun system tidak pernah masuk daftar.

## Pasang di `var/plugins/` (tanpa rebuild image)

1. Salin **hanya folder** `TeamTodayBundle/` ke volume plugin di container
   (`$KIMAI_HOME/var/plugins/TeamTodayBundle/`; jangan sertakan folder `tests/`).
   Bila folder `TeamTodayBundle/` sudah ada di container, **hapus dulu** sebelum
   `docker cp` — tanpa itu `docker cp` menaruh folder di dalam folder lama
   (`TeamTodayBundle/TeamTodayBundle/`) sehingga plugin tidak terbaca.
2. Atur kepemilikan dan izin (`KIMAI_HOME` = direktori aplikasi Kimai di container):
   ```bash
   KIMAI_HOME="$(docker exec kimai-app pwd)"
   docker exec kimai-app rm -rf "$KIMAI_HOME/var/plugins/TeamTodayBundle"
   docker cp TeamTodayBundle "kimai-app:$KIMAI_HOME/var/plugins/TeamTodayBundle"
   docker exec kimai-app chown -R 33:33 "$KIMAI_HOME/var/plugins/TeamTodayBundle"
   docker exec kimai-app find "$KIMAI_HOME/var/plugins/TeamTodayBundle" -type d -exec chmod 755 {} +
   docker exec kimai-app find "$KIMAI_HOME/var/plugins/TeamTodayBundle" -type f -exec chmod 644 {} +
   ```
3. Bersihkan/kompilasi ulang cache agar bundle baru terdaftar (wajib, terutama bila
   cache prod sudah ada sebelum plugin disalin):
   ```bash
   docker exec -u 33:33 kimai-app php "$KIMAI_HOME/bin/console" cache:clear --env=prod
   ```
4. Verifikasi:
   ```bash
   docker exec -u 33:33 kimai-app php "$KIMAI_HOME/bin/console" kimai:plugins
   docker exec -u 33:33 kimai-app php "$KIMAI_HOME/bin/console" lint:container
   docker exec -w "$KIMAI_HOME" -u 33:33 kimai-app php "$KIMAI_HOME/bin/console" lint:twig \
     "$KIMAI_HOME/var/plugins/TeamTodayBundle/Resources/views/widget-teamtoday.html.twig"
   ```
5. Restart container bila diperlukan (mis. untuk memastikan proses web memakai
   container/opcache segar), lalu cek status `healthy` dan akses login.
6. Login dengan role yang berhak → **Dashboard → Add widget → Tim Hari Ini**.
   Widget tidak ditambahkan otomatis ke default dashboard; user memilihnya sendiri.

## Rollback

Tidak ada perubahan skema/database. Untuk melepas plugin:

```bash
KIMAI_HOME="$(docker exec kimai-app pwd)"
docker exec kimai-app rm -rf "$KIMAI_HOME/var/plugins/TeamTodayBundle"
docker exec -u 33:33 kimai-app php "$KIMAI_HOME/bin/console" cache:clear --env=prod
# restart kimai-app bila perlu, lalu verifikasi healthy
```

## Catatan produksi & backup

- Direktori `var/plugins` berada di dalam volume `var/` milik aplikasi Kimai.
  Pada instalasi default volume ini bersifat **anonim** (`com.docker.volume.anonymous`);
  pastikan volume tersebut berupa **bind mount** atau **named volume** yang ikut
  dicadangkan, jangan biarkan plugin hanya di volume anonim yang tidak ter-backup.
  Alternatif sementara: tambahkan arsip harian `TeamTodayBundle` (`tar.gz` mode `600`)
  ke skrip backup.
- Hindari `docker volume prune` dan `docker compose down -v` pada volume anonim;
  keduanya dapat menghapus plugin.
- Sebelum upgrade Kimai (minor/major), uji ulang plugin di lingkungan terpisah karena
  API plugin/widget dapat berubah.
- Test sibling `tests/TeamTodayTest.php` memakai data dummy (`244 assertions`) dan dapat
  dijalankan di container uji terisolasi tanpa DB produksi; jangan pernah mengarahkannya
  ke DB kerja.

## Batasan saat ini

- Inline `<script>` bergantung pada ketiadaan header CSP ketat di Kimai 2.74.0; bila
  reverse proxy menambah CSP ketat, pindahkan script ke file aset terpisah.
- Data dimuat saat halaman dashboard dibuka; auto-refresh (`Auto 60d`) bersifat opsional,
  default mati, dan melakukan reload halaman penuh, bukan polling parsial.
- Daftar Tab Audit dibatasi 50 temuan terbaru pada bulan berjalan; total dan jumlah per
  flag tetap dihitung dari seluruh baris ter-flag (`audit_truncated=true` bila terpotong).
- Tidak ada migration, route baru, atau perubahan pada core Kimai/DB.
