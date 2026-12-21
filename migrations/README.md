# Migrasi database

Tidak ada runner otomatis: jalankan manual, **dev dulu** (`raki_dev` / `movira_core_dev`), lalu produksi. Semua migrasi bersifat additive.

Urutan: nomor naik. Dua file berawalan `010_` sudah terlanjur ada dan **tidak saling bergantung**; jalankan keduanya (`010_company_code.sql`,
`010_pos_offline_sync.sql`) dalam urutan apa pun. Mulai sekarang nomor harus unik (A1-032). Nama kedua file tidak diganti karena sudah dirujuk dokumen dan sudah terpasang.
`legacy/` berisi migrasi lama yang tidak idempoten dan sudah diterapkan lewat `v1.2.0/`; jangan dijalankan lagi (A2-044).

Indeks untuk query panas dicek langsung di skema produksi (2026-12-20, read-only): `transaction(session_id)`, `transaction(company_id, transaction_date)`,
`voucher_usage(voucher_id)`, `transaction_promo(promo_id)`, `transaction_detail(transaction_id)`, `work_session(started_at, company_id, user_id)` sudah ada, jadi tidak ada migrasi indeks baru.

| Skema target | Migrasi |
|---|---|
| `movira_core` | `001_log_request.sql`, `013_session_revocation.sql`, `010_company_code.sql`, `012_mitra_pending_outlet.sql`, `020_audit_log_movira.sql` |
| `raki` | `002`–`009`, `010_pos_offline_sync.sql`, `011`, `014_auth_throttle.sql`, `015_audit_and_quarantine.sql`, `016_audit_log_and_idempotency.sql`, dan yang lebih baru |

**`025_cron_run.sql`** (klaim sekali-kirim untuk cron pesan, A3-025): jalankan sebelum deploy. Tanpa tabel, skrip cron mengirim pada setiap panggilan seperti dulu.
**`026_royalty_history.sql`** (riwayat aturan royalti dan void pembayaran, A3-030): jalankan **sebelum** deploy; kode baru membaca `effective_from` dan `voided_at`, jadi tanpa migrasi endpoint royalti dan laporan keuangan error. Baris aturan lama otomatis berlaku sejak 2000-01-01, jadi angka bulan lalu tidak berubah. Tidak idempoten, jalankan sekali.

**`024_notification_read.sql`** (status baca notifikasi per user, A3-024): jalankan sebelum deploy `notification/feed.php`. Tanpa tabel, feed memakai `is_read` bersama seperti dulu.

**`023_wa_outbox.sql`** (antrean WhatsApp, A2-038): jalankan sebelum deploy, lalu pasang cron `scripts/wa_outbox.php` tiap menit. Tanpa tabel, kode mengirim WhatsApp seperti dulu.

**`021_transaction_refund_item.sql`** (refund per item, setelah 019) juga harus dijalankan sebelum deploy: query cup, bonus, dan stok membaca tabelnya.

**`019_transaction_void_refund.sql` harus dijalankan sebelum deploy kode void/refund**: query laporan memakai kolom `transaction.status`, jadi kode baru tanpa migrasi ini error. Kode lama tetap jalan setelah migrasi.

**`018_unique_names.sql`** (nama menu, kategori, paket unik, A3-048): sekali jalan. Lebih dulu mengganti nama menu ganda (yang aktif/terbaru mempertahankan nama, lainnya diberi akhiran " (lama)"), lalu memasang UNIQUE.

**`027_session_revoked.sql`** (logout mencabut sesi di server, D1-006): skema `raki`, idempoten. Tanpa tabel, logout hanya membersihkan perangkat seperti dulu.

Cek header tiap file untuk skema yang tepat. Kode dirancang tetap jalan (fitur terkait dilewati dan dicatat di error log) bila migrasi
tambahan belum dijalankan, kecuali `015` (hapus transaksi sengaja ditolak tanpa tabel audit).
