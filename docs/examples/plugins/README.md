# TeamTodayBundle — Widget Dashboard "Tim Hari Ini"

Plugin contoh Kimai untuk menampilkan ringkasan aktivitas tim **hari ini** di Dashboard:
siapa yang sedang bekerja, sudah menyelesaikan catatan hari ini, dan belum punya catatan.

- **Nama plugin:** `TeamTodayBundle` (v1.0.0, require Kimai `27400` / v2.74.0)
- **Widget ID/judul:** `teamToday` / `team_today.title` ("Tim Hari Ini")
- **Lokasi pasang:** `/opt/kimai/var/plugins/TeamTodayBundle/` (tanpa rebuild image Kimai)
- **Ukuran:** 8 file runtime (komponen utama: `Widget/TeamToday.php`, `Resources/views/widget-teamtoday.html.twig`)

## Cara kerja singkat

- Mengambil user `enabled` non-system sesuai cakupan izin, lalu membaca timesheet
  dengan kondisi `t.end IS NULL OR (t.begin < :tomorrowUtc AND t.end > :todayUtc)`.
- Batas hari dihitung di zona waktu **`Asia/Jakarta`** (saat ini di-hardcode sebagai
  konstanta `TIMEZONE` di `TeamToday.php`, bukan membaca preferensi timezone user),
  lalu dikonversi ke UTC untuk dibandingkan dengan kolom `start_time`/`end_time`
  yang disimpan UTC. Ini menangani entri yang dimulai kemarin dan berakhir hari ini.
- Status per user:
  1. **Sedang Bekerja** — ada timer aktif (`end IS NULL`).
  2. **Selesai Hari Ini** — ada entri berhenti yang beririsan dengan hari ini.
  3. **Belum Ada Catatan** — user enabled non-system tanpa keduanya.
- Durasi hari ini = jumlah interval yang dipotong ke jendela hari ini
  (`max(0, min(end/now, besok) - max(begin, hariIniMulai))`), diformat `HH:MM:SS`
  memakai `App\Utils\Duration::format()`.
- Timer aktif yang dimulai sebelum hari ini ditampilkan dengan tanggal+jam lokal
  (`Asia/Jakarta`) dan penanda **`lintas hari`**. Tidak memakai `date_tz` atau
  `countActiveUsers()` karena keduanya melewatkan timer aktif/lintas malam.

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
2. Atur kepemilikan dan izin:
   ```bash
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
  Pastikan volume tersebut berupa **bind mount** atau **named volume** yang ikut
  dicadangkan; jangan biarkan plugin hanya di volume anonim yang tidak ter-backup.
- Hindari `docker volume prune` dan `docker compose down -v` pada volume anonim;
  keduanya dapat menghapus plugin.
- Sebelum upgrade Kimai (minor/major), uji ulang plugin di lingkungan terpisah karena
  API plugin/widget dapat berubah.
- Test sibling `tests/TeamTodayTest.php` memakai data dummy dan dapat dijalankan di
  container uji terisolasi tanpa DB produksi; jangan pernah mengarahkannya ke DB kerja.

## Batasan saat ini

- Zona waktu **`Asia/Jakarta` di-hardcode** (tidak mengikuti preferensi timezone per user).
- Belum ada auto-polling; data dimuat saat halaman dashboard dibuka dan tombol refresh
  melakukan reload halaman.
- Query memakai `OR` untuk timer aktif/lintas hari; untuk dataset sangat besar dapat
  dipecah menjadi dua query terpisah bila diperlukan.
- Tidak ada migration, route baru, atau perubahan pada core Kimai/DB.
