# TeamTodayBundle — Widget Dashboard "Tim Hari Ini"

Plugin contoh Kimai untuk menampilkan ringkasan aktivitas tim **hari ini** di Dashboard:
siapa yang sedang bekerja, sudah menyelesaikan catatan hari ini, dan belum punya catatan.

- **Nama plugin:** `TeamTodayBundle` (v1.1.0, require Kimai `27400` / v2.74.0)
- **Widget ID/judul:** `teamToday` / `team_today.title` ("Tim Hari Ini")
- **Lokasi pasang:** `/opt/kimai/var/plugins/TeamTodayBundle/` (tanpa rebuild image Kimai)
- **Ukuran:** 8 file runtime (komponen utama: `Widget/TeamToday.php`, `Resources/views/widget-teamtoday.html.twig`)

## Cara kerja singkat

- Mengambil user `enabled` non-system sesuai cakupan izin, lalu membaca timesheet
  dengan **2 query terpisah** (bukan satu kondisi `OR`):
  1. `fetchActiveEntries()` — timer aktif (`t.end IS NULL`).
  2. `fetchStoppedEntries()` — entri berhenti yang beririsan dengan hari ini
     (`t.end IS NOT NULL`, `t.begin < :tomorrowUtc`, `t.end > :todayUtc`).
  Keduanya memakai eager join `user`/`project`/`customer`/`activity` sehingga tidak ada
  N+1 query per user.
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

## Unduh CSV (client-side, tanpa route baru)

Tombol **Unduh CSV** membangun file di browser dari atribut `data-*` yang di-escape Twig
(`json_encode|e('html_attr')`), jadi tidak ada endpoint/route baru di server.

- UTF-8 BOM agar Excel membaca karakter Indonesia dengan benar.
- Sanitasi *formula injection*: sel yang setelah trim berawalan `=`, `+`, `-`, `@`, `\t`,
  atau `\r` diberi prefiks tanda kutip tunggal (`'`).
- Tombol dinonaktifkan saat tidak ada baris data.
- isi CSV: tabel member + tabel ringkasan project.

## Auto-refresh opsional (`Auto 60d`)

- **Default mati**; aktif hanya bila user menyalakan switch di header widget.
- State disimpan di `sessionStorage`, reload hanya saat tab aktif
  (`document.visibilityState === 'visible'`), interval dibersihkan saat dimatikan atau
  `pagehide`.
- Tanpa `onclick` inline; semua handler dipasang lewat `addEventListener`.

## Izin akses

- `getPermissions()` = `['view_other_timesheet']` — widget hanya ditawarkan di menu
  "Add widget" untuk role yang berhak (umumnya teamlead/admin/super admin).
- Defense-in-depth di `getData()`:
  - `view_all_data` atau `ROLE_SUPER_ADMIN`: semua user `enabled` non-system.
  - `view_other_timesheet` (teamlead): hanya anggota tim yang dipimpin + diri sendiri.
  - Kondisi lain (termasuk `ROLE_USER` biasa): mengembalikan daftar kosong dan
    `allowed=false`; widget tetap tersembunyi.
- User disabled dan akun system tidak pernah masuk daftar.

## Pasang di `var/plugins/` (tanpa rebuild image)

1. Salin **hanya folder** `TeamTodayBundle/` ke host/volume plugin, misalnya ke
   `/opt/kimai/var/plugins/TeamTodayBundle/` (jangan sertakan folder `tests/`).
   Bila folder `TeamTodayBundle/` sudah ada di container, **hapus dulu** sebelum
   `docker cp` — tanpa itu `docker cp` menaruh folder di dalam folder lama
   (`TeamTodayBundle/TeamTodayBundle/`) sehingga plugin tidak terbaca.
2. Atur kepemilikan dan izin:
   ```bash
   docker exec kimai-app rm -rf /opt/kimai/var/plugins/TeamTodayBundle
   docker cp TeamTodayBundle kimai-app:/opt/kimai/var/plugins/TeamTodayBundle
   docker exec kimai-app chown -R 33:33 /opt/kimai/var/plugins/TeamTodayBundle
   docker exec kimai-app find /opt/kimai/var/plugins/TeamTodayBundle -type d -exec chmod 755 {} +
   docker exec kimai-app find /opt/kimai/var/plugins/TeamTodayBundle -type f -exec chmod 644 {} +
   ```
3. Bersihkan/kompilasi ulang cache agar bundle baru terdaftar (wajib, terutama bila
   cache prod sudah ada sebelum plugin disalin):
   ```bash
   docker exec -u 33:33 kimai-app php /opt/kimai/bin/console cache:clear --env=prod
   ```
4. Verifikasi:
   ```bash
   docker exec -u 33:33 kimai-app php /opt/kimai/bin/console kimai:plugins
   docker exec -u 33:33 kimai-app php /opt/kimai/bin/console lint:container
   docker exec -w /opt/kimai -u 33:33 kimai-app php /opt/kimai/bin/console lint:twig \
     /opt/kimai/var/plugins/TeamTodayBundle/Resources/views/widget-teamtoday.html.twig
   ```
5. Restart container bila diperlukan (mis. untuk memastikan proses web memakai
   container/opcache segar), lalu cek status `healthy` dan akses login.
6. Login dengan role yang berhak → **Dashboard → Add widget → Tim Hari Ini**.
   Widget tidak ditambahkan otomatis ke default dashboard; user memilihnya sendiri.

## Rollback

Tidak ada perubahan skema/database. Untuk melepas plugin:

```bash
docker exec kimai-app rm -rf /opt/kimai/var/plugins/TeamTodayBundle
docker exec -u 33:33 kimai-app php /opt/kimai/bin/console cache:clear --env=prod
# restart kimai-app bila perlu, lalu verifikasi healthy
```

## Catatan produksi & backup

- Direktori `/opt/kimai/var/plugins` berada di dalam volume `/opt/kimai/var`.
  Pada instalasi default volume ini bersifat **anonim** (`com.docker.volume.anonymous`);
  pastikan volume tersebut berupa **bind mount** atau **named volume** yang ikut
  dicadangkan, jangan biarkan plugin hanya di volume anonim yang tidak ter-backup.
  Alternatif sementara: tambahkan arsip harian `TeamTodayBundle` (`tar.gz` mode `600`)
  ke skrip backup.
- Hindari `docker volume prune` dan `docker compose down -v` pada volume anonim;
  keduanya dapat menghapus plugin.
- Sebelum upgrade Kimai (minor/major), uji ulang plugin di lingkungan terpisah karena
  API plugin/widget dapat berubah.
- Test sibling `tests/TeamTodayTest.php` memakai data dummy (`146 assertions`) dan dapat
  dijalankan di container uji terisolasi tanpa DB produksi; jangan pernah mengarahkannya
  ke DB kerja.

## Batasan saat ini

- `id` panel tab (`team-today-members` / `team-today-projects`) masih statis — pasang
  **1 instance widget per dashboard** agar ID tidak bentrok.
- Query timer aktif (`t.end IS NULL`) **belum** membatasi `t.begin < :tomorrowUtc`. Aman
  untuk pemakaian *real-time* normal tanpa `allow_future_times`, tetapi relevan saat uji
  snapshot tanggal lampau (timer yang sedang jalan tetap muncul di tanggal historis).
- Inline `<script>` bergantung pada ketiadaan header CSP ketat di Kimai 2.74.0; bila
  reverse proxy menambah CSP ketat, pindahkan script ke file aset terpisah.
- Data dimuat saat halaman dashboard dibuka; auto-refresh (`Auto 60d`) bersifat opsional,
  default mati, dan melakukan reload halaman penuh, bukan polling parsial.
- Tidak ada migration, route baru, atau perubahan pada core Kimai/DB.
