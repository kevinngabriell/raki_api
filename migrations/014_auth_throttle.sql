-- Jalankan di schema RAKI (raki_dev dulu, lalu raki):
--   mysql -h <host> -u <user> -p raki_dev < migrations/014_auth_throttle.sql
-- A1-004: penghitung rate limit / lockout untuk login, OTP, register, reset password (core/RateLimiter.php).
-- throttle_key = "<scope>:<sha256(subjek)>", jadi username/nomor HP/IP tidak tersimpan mentah.
-- Kalau tabel ini belum ada, limiter gagal-terbuka (dicatat di error log) supaya login tidak ikut mati.
CREATE TABLE IF NOT EXISTS auth_throttle (
  throttle_key VARCHAR(100)     NOT NULL,
  window_start INT UNSIGNED     NOT NULL,
  attempts     INT UNSIGNED     NOT NULL DEFAULT 0,
  PRIMARY KEY (throttle_key),
  KEY idx_auth_throttle_window (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
