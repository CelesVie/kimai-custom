# Template Kustom Kimai (Invoice & Laporan Export)

Folder ini berisi salinan template Twig yang sudah disanitasi. Semua data perusahaan
memakai placeholder generik dan **tidak** boleh diisi dengan data internal di repo publik.
Untuk production, edit placeholder langsung di salinan yang terpasang di VM.

## Daftar File

| File | Renderer | Dipakai di |
| --- | --- | --- |
| `custom-invoice-id.html.twig` | HTML (siap cetak / print browser) | Admin -> Invoice templates -> Renderer `custom-invoice-id`, lalu menu **Invoices** |
| `custom-laporan-id.pdf.twig` | PDF (mPDF) | Menu **Export** -> tombol `custom laporan id` |

## Placeholder yang Harus Diganti

Cari dan ganti semua teks ber-tanda kurung siku berikut:

- Kop perusahaan: `[NAMA PERUSAHAAN]`, `[ALAMAT PERUSAHAAN]`, `[KONTAK / EMAIL]`, `[NPWP]`
- Instruksi pembayaran invoice: `[NAMA BANK]`, `[NO. REKENING]`, `[ATAS NAMA]`
- Area tanda tangan invoice: `[NAMA PENANGGUNG JAWAB]`, `[NAMA PENERIMA]`

Semua data transaksi (nomor invoice, tanggal, klien, daftar pekerjaan, durasi `HH:MM:SS`,
tarif, subtotal, pajak, total) diambil otomatis dari variabel Twig Kimai.

## Cara Kustomisasi Kop dan Logo

1. Ganti placeholder kop di template dengan nama, alamat, email, dan NPWP perusahaan.
2. Untuk logo: tambahkan `<img>` di dalam sel pertama tabel `.header`
   (template invoice) atau `.company-bar` (template laporan), misalnya:

   ```html
   <img src="data:image/png;base64,<BASE64_LOGO>" alt="Logo" style="height: 52px;">
   ```

   Data URI paling aman karena tidak bergantung pada path file di server dan tetap
   terbaca oleh mPDF.
3. Simpan ulang file, lalu bersihkan cache Twig di container:

   ```bash
   ssh <USER>@<HOST_VM> 'docker exec -u 33:33 kimai-app php /opt/kimai/bin/console cache:clear --env=prod'
   ```

## Pemasangan di Production

Kimai membaca dokumen invoice dari `%kernel.project_dir%/var/invoices/` dan dokumen export
dari `%kernel.project_dir%/var/export/`. Pada deployment ini kedua path tersebut di-mount
dari data volume (`docker-compose.yml`):

```yaml
services:
  kimai:
    volumes:
      - ./kimai-data:/opt/kimai/var/data
      - ./kimai-data/invoices:/opt/kimai/var/invoices
      - ./kimai-data/export:/opt/kimai/var/export
```

Langkah pasang:

```bash
sudo mkdir -p /opt/kimai/kimai-data/invoices /opt/kimai/kimai-data/export
sudo install -o 33 -g 33 -m 644 custom-invoice-id.html.twig \
  /opt/kimai/kimai-data/invoices/custom-invoice-id.html.twig
sudo install -o 33 -g 33 -m 644 custom-laporan-id.pdf.twig \
  /opt/kimai/kimai-data/export/custom-laporan-id.pdf.twig
sudo chown -R 33:33 /opt/kimai/kimai-data/invoices /opt/kimai/kimai-data/export
cd /opt/kimai && docker compose up -d
docker exec -u 33:33 kimai-app php /opt/kimai/bin/console cache:clear --env=prod
```

> Catatan: jika volume belum di-mount, tambahkan dua baris volume di atas ke
> `docker-compose.yml`, backup dulu file compose-nya, lalu jalankan `docker compose up -d`.

## Verifikasi Tanpa Data Asli

```bash
# daftar renderer export (harus muncul custom-laporan-id.pdf.twig)
docker exec kimai-app php /opt/kimai/bin/console kimai:export:create --template=__tidak_ada__

# uji render PDF laporan (tanpa menandai timesheet sebagai exported)
docker exec kimai-app php /opt/kimai/bin/console kimai:export:create \
  --username=admin --template=custom-laporan-id.pdf.twig \
  --start=2026-01-01 --end=2026-01-31 --exported=all --directory=/tmp
```

Untuk invoice: pilih renderer `custom-invoice-id` pada **Admin -> Invoice templates**
(atau gunakan `kimai:invoice:create --template=<id> --preview=/tmp`), lalu cek menu
**Invoices** -> preview/print.
