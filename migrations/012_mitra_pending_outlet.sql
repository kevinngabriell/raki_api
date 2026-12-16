-- Jalankan di database movira_core (MOVIRA_CORE_SCHEMA): tempat app_company dan app_user. Bukan schema raki.
-- Daftar mitra/franchise membuat outlet (app_company) saat daftar. Outlet itu disimpan di sini sampai
-- Owner menyetujui akun. company_id tetap NULL supaya akun masih dibaca sebagai pendaftar mitra
-- (company_id hanya terisi untuk driver/Abang).
ALTER TABLE movira_core.app_user
  ADD COLUMN pending_company_id VARCHAR(50) NULL DEFAULT NULL;
