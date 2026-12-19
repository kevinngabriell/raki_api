-- Jalankan di database movira_core (MOVIRA_CORE_SCHEMA: movira_core di produksi, movira_core_dev di development).
-- A1-005: pencabutan sesi. Setelah reset/ganti password, token yang terbit sebelum waktu ini tidak berlaku lagi.
-- Disimpan sebagai unix timestamp (detik) yang ditulis dari PHP, supaya memakai jam yang sama dengan klaim `iat` token.
-- NULL = tidak pernah dicabut. Additive: kolom baru nullable, tidak mengubah data lama.
-- Kode tetap jalan kalau kolom ini belum ada (cek pencabutan dilewati dan dicatat di error log), tapi fiturnya belum aktif.
ALTER TABLE movira_core.app_user
  ADD COLUMN session_valid_after INT UNSIGNED NULL DEFAULT NULL;
