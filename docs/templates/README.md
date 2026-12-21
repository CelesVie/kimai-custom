# Template Kustom Kimai (Invoice & Laporan Export)

Folder ini berisi salinan template Twig yang sudah disanitasi. Semua data perusahaan
memakai placeholder generik dan **tidak** boleh diisi dengan data internal di repo publik.
Untuk production, edit placeholder langsung di salinan yang terpasang di VM.

## Daftar File

| File | Renderer | Dipakai di |
| --- | --- | --- |
| `custom-invoice-id.html.twig` | HTML (siap cetak / print browser) | Admin -> Invoice templates -> Renderer `custom-invoice-id`, lalu menu **Invoices** |
| `custom-invoice-pdf.pdf.twig` | PDF (mPDF, unduh PDF langsung) | Admin -> Invoice templates -> Renderer `custom-invoice-pdf`, lalu menu **Invoices** |
| `custom-laporan-id.pdf.twig` | PDF (mPDF) | Menu **Export** -> tombol `custom laporan id` |

### Invoice HTML/Print vs PDF Langsung

- `custom-invoice-id.html.twig` menghasilkan halaman HTML yang siap dicetak lewat browser
  (Ctrl+P / Save as PDF). Lebih ringan dan cepat untuk preview.
- `custom-invoice-pdf.pdf.twig` menghasilkan file PDF langsung dari mPDF saat invoice
  dibuat/diunduh. Layout memakai tabel (tanpa flex/grid), margin A4 diatur lewat
  `pdfContext.setOption(...)`, dan footer nomor halaman memakai direktif mPDF.

> Penting: ID dokumen invoice diambil dari nama file sebelum titik pertama dan disimpan
> ke kolom `renderer` `InvoiceTemplate` yang panjangnya maksimal **20 karakter**
> (`varchar(20)` + `Assert\Length(max: 20)`). Nama `custom-invoice-id-pdf` panjangnya
> 21 karakter sehingga ditolak database (`Data too long for column 'renderer'`);
> karena itu file PDF memakai nama `custom-invoice-pdf.pdf.twig` (ID 18 karakter).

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
sudo install -o 33 -g 33 -m 644 custom-invoice-pdf.pdf.twig \
  /opt/kimai/kimai-data/invoices/custom-invoice-pdf.pdf.twig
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

Untuk invoice: pilih renderer `custom-invoice-id` (HTML/Print) atau `custom-invoice-pdf`
(PDF langsung) pada **Admin -> Invoice templates**, lalu cek menu **Invoices** ->
preview/print atau unduh. Catatan: pada CLI, `--template` bisa tertimpa oleh invoice
template default milik customer bila sudah diset.

## Perilaku Template

- **Label pajak `VAT`:** `invoice.tax_rows[*].name` dari inti Kimai berisi `vat`
  huruf kecil. Template menampilkan `{{ taxRow['name']|upper }}` sehingga tercetak
  `VAT (11%)`, bukan `vat (11%)`. Format dilakukan di template, bukan di core.
- **Deskripsi kosong:**
  - Invoice PDF (`custom-invoice-pdf`) dan HTML (`custom-invoice-id`) memakai
    fallback `entry.description_safe` → nama aktivitas (lalu nama project).
  - Report PDF (`custom-laporan-id`) menampilkan `-` karena Activity punya kolom
    sendiri; deskripsi kosong tidak diisi ulang.

## Catatan Pemakaian Sehari-hari

### Budget vs Hourly quota vs Rates

| Fitur | Arti | Satuan |
| --- | --- | --- |
| `Budget` | Pagu uang untuk customer/project/activity | mata uang (mis. Rp) |
| `Hourly quota` | Kuota jam, mis. 8 jam/hari atau 40 jam/minggu | `00:00:00` |
| `Rates` | Tarif per jam atau tarif fixed | uang per jam / uang tetap |

Urutan prioritas `Rates`: **Activity → Project → Customer** (yang lebih spesifik menang).

### Rates tidak retroaktif

Tarif dihitung saat timesheet disimpan. Jika entri terlanjur tersimpan dengan
`hourly_rate = 0`, **re-save biasa tidak menghitung ulang** — `RateService` menganggap
`0` sebagai nilai eksplisit. Atur `Rates` sebelum mulai mencatat waktu, atau picu
hitung ulang lewat API:

```http
PATCH /api/timesheets/{id}
Content-Type: application/json

{"hourlyRate": null}
```

Payload `null` membuat Kimai mengambil tarif dari tabel Rates yang cocok. Uji satu
entri dulu, lalu sisanya.

### Pratinjau PDF

Di Kimai 2.74.0, pratinjau PDF sudah mengirim `Content-Disposition: inline`
(`PdfRenderer` mengimplementasikan `DispositionInlineInterface`). Kalau browser tetap
langsung mengunduh PDF, itu pengaturan browser (opsi "open in browser" vs "download")
— bukan bug server. Alternatif untuk pratinjau langsung di browser: pakai template
HTML `custom-invoice-id`.

### Export CSV/XLSX dan laporan `HH:MM:SS`

Export bawaan Kimai memakai format durasi `H:MM` (CSV) / `[hh]:mm` (XLSX), tanpa
detik. Untuk laporan dengan detik (`HH:MM:SS`) dan kolom terpisah Activity, gunakan
template Export PDF `custom-laporan-id`.

