# Rancangan: void dan refund transaksi (B4, A2-029, D2-033)

Status: **rancangan, belum ada kode.** Keputusan 2026-12-20: tulis dokumen dulu. Dokumen ini perlu disetujui pemilik sebelum migrasi dan kode dibuat, karena menyentuh laporan, setoran, bonus, dan poin.

## Masalah hari ini

- Satu-satunya cara membatalkan penjualan adalah `DELETE` (hard delete). Jejaknya hanya `transaction_audit` dan `audit_log` (snapshot JSON, siapa, kapan, alasan opsional).
- Tidak ada refund parsial, tidak ada nomor retur, dan alasan tidak wajib.
- Efek samping pembatalan tidak seragam: voucher dibuka lagi, tetapi bonus abang, poin, dan setoran harian tidak disesuaikan secara sengaja.
- Laporan menghitung semua baris `transaction`, jadi tidak ada cara menandai "ada, tetapi tidak dihitung".

## Prinsip

1. Transaksi yang sudah tercatat tidak dihapus; ia berganti **status**. `DELETE` tetap ada untuk Owner sebagai jalan darurat (sudah diaudit), tetapi bukan jalur normal lagi.
2. Setiap perubahan status punya **alasan wajib**, pelaku, dan waktu, disimpan append-only.
3. Semua laporan membaca satu definisi yang sama: `status = 'completed'` (ditambah refund parsial sebagai pengurang).
4. Void hanya boleh sebelum hari itu ditutup di setoran; sesudahnya hanya refund, dicatat pada tanggal refund, bukan tanggal transaksi asal. Ini menjaga angka setoran yang sudah disahkan.

## Skema usulan (migrasi 019, additive)

```sql
ALTER TABLE transaction
  ADD COLUMN status ENUM('completed','voided') NOT NULL DEFAULT 'completed',
  ADD COLUMN voided_at DATETIME NULL,
  ADD COLUMN voided_by VARCHAR(100) NULL,
  ADD COLUMN void_reason VARCHAR(255) NULL,
  ADD KEY idx_txn_company_status_date (company_id, status, transaction_date);

CREATE TABLE transaction_refund (
  refund_id      VARCHAR(64)  NOT NULL PRIMARY KEY,
  transaction_id VARCHAR(64)  NOT NULL,
  company_id     VARCHAR(64)  NOT NULL,
  refund_date    DATE         NOT NULL,       -- tanggal refund, bukan tanggal transaksi
  amount         BIGINT       NOT NULL,       -- rupiah bulat, > 0
  method         VARCHAR(32)  NOT NULL,       -- cash | qris | edc_flazz (sama dengan payment asal)
  reason         VARCHAR(255) NOT NULL,
  items          JSON         NULL,           -- baris yang diretur, bila refund per item
  created_by     VARCHAR(100) NOT NULL,
  created_at     DATETIME     NOT NULL,
  KEY idx_refund_txn (transaction_id),
  KEY idx_refund_company_date (company_id, refund_date)
);
```

`transaction_audit` tetap dipakai untuk snapshot sebelum perubahan; `audit_log` mencatat aksinya.

## Endpoint usulan

| Endpoint | Siapa | Isi |
|---|---|---|
| `POST /transaction/void.php` `{transaction_id, reason}` | Owner, Mitra (outlet sendiri) | Status jadi `voided`. Ditolak bila hari setoran sudah `done` (409 `day_closed`) atau transaksi sudah punya refund. |
| `POST /transaction/refund.php` `{transaction_id, amount, method, reason, items?}` | Owner, Mitra | Menambah baris refund. Total refund tidak boleh melebihi `total_amount`. |
| `GET /transaction/index.php?status=` | semua yang berwenang | Filter status; default `completed`. Detail menyertakan `refunds[]`. |

Kasir dan abang tidak bisa void sendiri; mereka mengajukan lewat pemilik (di luar cakupan tahap 1).

## Efek samping, satu per satu

| Hal | Void | Refund parsial |
|---|---|---|
| Laporan penjualan, dashboard, rekap WA/email | dikecualikan (`status='completed'`) | dikurangi `amount` pada `refund_date` |
| Setoran harian | hari terbuka: dikecualikan otomatis. Hari tutup: ditolak | pengurang pada hari refund |
| Voucher | kode dibuka lagi (perilaku sekarang dipertahankan), `used_count` turun | tidak berubah kecuali seluruh transaksi |
| Bonus abang (cup mingguan) | cup transaksi tidak dihitung lagi | cup tidak berubah kecuali `items` diisi |
| Poin pelanggan | poin dari transaksi itu ditarik (bergantung aturan poin, B8) | proporsional (B8) |
| Stok sesi abang | dikembalikan | dikembalikan hanya untuk `items` |
| Nomor antrean | tidak dipakai ulang | tidak berubah |

Semua langkah di atas dalam **satu transaksi DB** dengan `FOR UPDATE` pada baris transaksi, mengikuti pola yang sudah dipakai `DELETE`.

## Dampak ke klien

- Dashboard: daftar transaksi menampilkan status dan alasan; tombol "Batalkan" mengganti "Hapus" untuk Owner/Mitra dan meminta alasan; riwayat refund di detail.
- POS offline: tidak berubah (void/refund hanya online).
- API lama: kolom baru punya default, jadi klien lama tetap jalan; mereka hanya tidak melihat status.

## Urutan pengerjaan

1. Migrasi 019 dan perubahan semua query laporan ke `status = 'completed'` (bagian terbesar dan paling berisiko: `dashboard/*`, `setoran/*`, `bonus/*`, cron `notification/*`, `finance/*`). Tambahkan tes di tiap query.
2. Endpoint void, lalu refund.
3. UI dashboard.
4. Setelah stabil, batasi `DELETE` hanya untuk Owner dengan alasan wajib.

## Hal yang perlu diputuskan sebelum kode

- Apakah refund tunai harus mengurangi kas setoran pada hari refund (usulan: ya).
- Batas waktu refund (usulan: 7 hari sejak transaksi).
- Aturan poin saat void/refund bergantung keputusan B8.
