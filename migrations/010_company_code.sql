-- Jalankan di database movira_core (MOVIRA_CORE_SCHEMA): tempat app_company dan app_user. Bukan schema raki.
-- app_company.company_code sudah ada (VARCHAR(50), UNIQUE) dan dipakai app lain. Migrasi ini hanya menambah
-- penanda aktif/nonaktif untuk kode pendaftaran driver.
ALTER TABLE movira_core.app_company
  ADD COLUMN company_code_active TINYINT(1) NOT NULL DEFAULT 1;
