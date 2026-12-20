# Kode perusahaan untuk pendaftaran driver (Abang)

Driver mendaftar dengan kode perusahaan dari outlet. Akunnya masuk pending dengan company outlet itu, lalu disetujui owner outlet (Mitra/Franchise) atau Owner (tim Movira). Pemilik usaha (Mitra/Franchise) mendaftar tanpa kode dan diverifikasi tim Movira.

## Migrasi

`app_company.company_code` (VARCHAR(50), UNIQUE) sudah ada dan dipakai app lain, jadi dipakai ulang. Migrasi `migrations/010_company_code.sql` hanya menambah `company_code_active TINYINT(1) DEFAULT 1` ke `movira_core.app_company`.

Jalankan di database `movira_core`. Tidak ada riwayat kode: kode yang diganti langsung tidak berlaku.

## Endpoint yang berubah

### POST /account/register.php
Field baru (opsional):

| Field | Keterangan |
|-------|------------|
| `account_type` | `mitra` (default kalau tidak dikirim) atau `abang` |
| `company_code` | Wajib jika `account_type` = `abang`. Spasi dan strip diabaikan, huruf besar |

Respons sukses (201) memakai pesan sesuai jenis akun dan menyertakan `account_type`:
- `mitra`: "Pendaftaran berhasil. Tim Movira akan memverifikasi akun kamu sebelum bisa dipakai."
- `abang`: "Pendaftaran berhasil. Akun kamu menunggu persetujuan owner outlet."

Error (422), pesan siap tampil:
- Kode kosong: "Masukkan kode perusahaan dari owner outlet kamu."
- Kode tidak ditemukan: "Kode perusahaan tidak ditemukan. Cek lagi kode dari owner outlet kamu."
- Kode nonaktif: "Kode perusahaan ini sudah tidak aktif. Minta kode terbaru ke owner outlet kamu."
- `account_type` selain dua nilai di atas: "Jenis akun tidak valid."

Akun `abang` disimpan dengan `company_id` dari kode. Akun `mitra` tetap tanpa company.

### Login (POST /account/login.php, PUT /account/otp.php, sso)
Pesan untuk akun pending:
- Driver (punya `company_id`): "Akun kamu masih menunggu persetujuan owner outlet."
- Mitra/Franchise: "Akun kamu masih menunggu verifikasi tim Movira."

### GET / PATCH /account/pending.php
- Owner: melihat pendaftar Mitra (tanpa company) dan driver dari outlet yang bisa dia akses. Sama seperti sebelumnya, ditambah field `company_id` dan `account_type` (`abang` | `mitra`).
- Mitra/Franchise (baru): melihat dan meninjau hanya driver outletnya sendiri. Tidak bisa melihat atau menyetujui Mitra baru.
- `approve` untuk driver: company dikunci ke kode yang dipakai. `company_id` boleh dikirim hanya jika sama. Role harus `app_role6902bc0cbb991` (Abang).
- `approve` untuk Mitra/Franchise: outlet diaktifkan dan langsung dibuatkan kode perusahaan (kalau belum punya), supaya driver bisa mendaftar. Kode dibuat otomatis, tidak perlu Owner memanggil POST.

## Endpoint baru

### GET /account/company_code.php?company_id=...
Owner (semua outlet) atau Mitra/Franchise (hanya outlet sendiri; outlet lain 403). Respons:
```json
{ "company_id": "company6abc", "company_name": "Raki Coffee Sudirman", "company_code": "KR74QX2M", "is_active": true }
```

### POST /account/company_code.php
Owner saja. Body `{ "company_id": "company6abc" }`. Membuat kode baru dan mengganti yang lama. Kode baru selalu aktif.

### PATCH /account/company_code.php
Owner saja. Body `{ "company_id": "company6abc", "is_active": false }`. Menonaktifkan atau mengaktifkan kode yang sekarang. Menolak (409) jika perusahaan belum punya kode.

## Endpoint yang berubah (tambahan field)

### GET /abang/bonus.php
Respons `data` punya field baru `company_code`:
```json
"company_code": { "code": "KR74QX2M", "is_active": true }
```
`code` null = belum dibuat. Dipakai dashboard untuk menampilkan kode di halaman Bonus Driver.

## Yang belum ada
- Tidak ada cara mengganti atau menonaktifkan kode dari dashboard. Owner memakai endpoint di atas atau tim teknis.
- Pendaftar Mitra/Franchise tetap disetujui Owner lewat `pending.php` seperti sebelumnya. Akses admin Movira di luar scope ini.
