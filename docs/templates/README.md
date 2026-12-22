# Template Kustom Kimai (Invoice & Laporan Export)

Folder ini berisi salinan template Twig yang sudah disanitasi. Template invoice
PDF/HTML **tidak** lagi memuat data perusahaan hardcoded: kop, NPWP, kontak, dan
instruksi pembayaran dibaca dinamis dari field Invoice Template Kimai di Web UI.
Jangan pernah menaruh data internal/PII di repo publik; untuk template Export PDF yang
memang belum punya variabel perusahaan, isi placeholder hanya di salinan VM.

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

## Data Perusahaan dari Web UI (Invoice Templates)

Template invoice (`custom-invoice-pdf.pdf.twig` dan `custom-invoice-id.html.twig`)
membaca variabel Twig Kimai yang terverifikasi di `src/Invoice/Hydrator/`
(`InvoiceModelDefaultHydrator` / `InvoiceModelCustomerHydrator`):

| Variabel Twig | Field di Web UI | Tampil sebagai |
| --- | --- | --- |
| `invoice['template.company']` | **Penerbit faktur** (Customer terpilih) → **Nama perusahaan** | Kop, footer PDF, tanda tangan |
| `invoice['template.address']` | Customer penerbit → **Alamat** (line 1–3, kode pos, kota, negara) | Kop multi-baris (`nl2br`) |
| `invoice['template.vat_id']` | Customer penerbit → **NPWP** | Baris `NPWP:` (disembunyikan jika kosong) |
| `invoice['template.contact']` | Template → **Kontak** | Kop + ringkasan total |
| `invoice['template.payment_details']` | Template → **Akun bank** | Blok **Instruksi Pembayaran** (`nl2br`) |
| `invoice['template.payment_terms']` | Template → **Syarat pembayaran** | Catatan pembayaran (`md2html`) |

Langkah mengisi (tanpa edit file `.twig`):

1. Buka **Customers → Edit** pada Customer yang dipilih sebagai **Penerbit faktur**
   (idealnya Customer khusus penerbit, bukan Customer klien). Isi **Nama perusahaan**,
   **NPWP**, dan **Alamat**.
2. Buka **Invoices → Templates → Edit** template yang dipakai (`custom-invoice-pdf` /
   `custom-invoice-id`). Isi **Kontak**, **Akun bank** (nama bank, nomor rekening, atas
   nama — boleh multi-baris), dan **Syarat pembayaran**.
3. Simpan. Pratinjau HTML atau unduh PDF langsung memakai data baru; kolom yang kosong
   disembunyikan (tidak menampilkan teks placeholder).

Catatan: pada Kimai 2.74, `company`/`address`/`vat_id` adalah field legacy (deprecated
sejak 2.45) dan tidak ada di form **Invoices → Templates**; nilainya diambil dari
Customer **Penerbit faktur** (`sending_company`). Nama penanggung jawab di kolom
"Hormat kami" tidak punya variabel khusus → template memakai garis tanda tangan kosong;
kolom "Disetujui oleh" memakai `customer.contact` bila ada, fallback garis kosong.

## Template Export PDF (Manual)

`custom-laporan-id.pdf.twig` dirender oleh `src/Export/Base/PDFRenderer.php` yang hanya
mengirim konteks `entries`, `query`, `summaries`, `budgets`, `decimal`, `pdfContext`.
Tidak ada variabel perusahaan/template di konteks tersebut, jadi kop laporan harus diisi
manual di salinan VM. Ganti placeholder generik berikut di file VM (jangan di repo):
`[NAMA PERUSAHAAN]`, `[ALAMAT PERUSAHAAN]`, `[KONTAK / EMAIL]`, `[NPWP]`.

Semua data transaksi (nomor invoice, tanggal, klien, daftar pekerjaan, durasi `HH:MM:SS`,
tarif, subtotal, pajak, total) diambil otomatis dari variabel Twig Kimai.

## Cara Kustomisasi Kop dan Logo

1. Untuk invoice: isi data perusahaan lewat Web UI seperti di atas (tidak perlu edit
   template). Untuk laporan export: ganti placeholder kop di salinan VM.
2. Untuk logo: tambahkan `<img>` di dalam sel pertama tabel `.header`
   (template invoice) atau `.company-bar` (template laporan), misalnya:

   ```html
   <img src="data:image/png;base64,<BASE64_LOGO>" alt="Logo" style="height: 52px;">
   ```

   Data URI paling aman karena tidak bergantung pada path file di server dan tetap
   terbaca oleh mPDF.
3. Jika file `.twig` diubah, simpan ulang lalu bersihkan cache Twig di container:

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
- **Garis tanda tangan:** di kedua template invoice, elemen `.sig-line` saat ini memakai
  `border-top` di CSS **dan** teks garis `___________________` di dalam elemen. Secara
  visual bisa terlihat seperti dua garis; rapikan salah satu (hapus border atau ganti
  isi dengan nama/garis kosong) saat melakukan perawatan template berikutnya.
- **Deskripsi kosong:**
  - Invoice PDF (`custom-invoice-pdf`) dan HTML (`custom-invoice-id`) memakai
    fallback `entry.description_safe` → nama aktivitas (lalu nama project).
  - Report PDF (`custom-laporan-id`) menampilkan `-` karena Activity punya kolom
    sendiri; deskripsi kosong tidak diisi ulang.

## Catatan Pemakaian Sehari-hari

Contoh deployment generik (main stack & bot) ada di
[`docs/examples/`](../examples/README.md).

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

