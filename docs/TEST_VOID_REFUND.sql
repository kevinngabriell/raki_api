-- Tes manual void/refund (A2-029). Jalankan di dev dulu:
--   mysql -h <host> -u <user> -p raki_dev < docs/TEST_VOID_REFUND.sql
-- Semua baca-saja (SELECT/SHOW). Ganti @company dan tanggal sesuai data dev. Tiap blok = satu pola query yang dipakai di kode.
-- Kalau satu blok error ("Unknown column", syntax), catat nomor bloknya: itu pola yang sama dengan file yang disebut di komentar.

SET @company = (SELECT company_id FROM transaction ORDER BY created_at DESC LIMIT 1);
SET @from = DATE_FORMAT(CURDATE(), '%Y-%m-01');
SET @to   = CURDATE();

-- 0. Migrasi terpasang (019 dan 021): harus ada 4 kolom + 2 tabel.
SHOW COLUMNS FROM `transaction` WHERE Field IN ('status','voided_at','voided_by','void_reason');
SHOW TABLES LIKE 'transaction_refund';
SHOW TABLES LIKE 'transaction_refund_item';

-- 1. Filter void di laporan omzet (dashboard/index.php, finance/*, wa_recap_lib.php, notification/*).
SELECT COALESCE(SUM(total_amount),0) AS omzet, COUNT(*) AS trx
FROM `transaction` WHERE company_id = @company AND status = 'completed' AND transaction_date BETWEEN @from AND @to;

-- 2. Cup bersih refund (dashboard/index.php, hourly, forecast, bonus, stok sesi, statistic) - pola trxNetQty('td').
SELECT COALESCE(SUM((td.quantity - COALESCE((SELECT SUM(ri.quantity) FROM transaction_refund_item ri WHERE ri.detail_id = td.detail_id), 0))), 0) AS cups
FROM `transaction` t JOIN transaction_detail td ON td.transaction_id = t.transaction_id
WHERE t.company_id = @company AND t.status = 'completed' AND t.transaction_date BETWEEN @from AND @to;

-- 3. Subtotal bersih refund (menu terlaris di dashboard/index.php, statistic.php) - pola trxNetSubtotal('td').
SELECT m.menu_name,
       COALESCE(SUM((td.quantity - COALESCE((SELECT SUM(ri.quantity) FROM transaction_refund_item ri WHERE ri.detail_id = td.detail_id), 0))), 0) AS cups,
       COALESCE(SUM((td.subtotal * (1 - COALESCE((SELECT SUM(ri.quantity) FROM transaction_refund_item ri WHERE ri.detail_id = td.detail_id), 0) / NULLIF(td.quantity, 0)))), 0) AS revenue
FROM `transaction` t JOIN transaction_detail td ON td.transaction_id = t.transaction_id LEFT JOIN menu m ON m.menu_id = td.menu_id
WHERE t.company_id = @company AND t.status = 'completed' AND t.transaction_date BETWEEN @from AND @to
GROUP BY m.menu_id, m.menu_name ORDER BY cups DESC LIMIT 5;

-- 4. total_item bersih refund (session/driver-stats.php, account/account.php, pos/history.php) - pola trxNetTotalItem.
SELECT COALESCE(SUM((`transaction`.total_item - COALESCE((SELECT SUM(ri.quantity) FROM transaction_refund_item ri WHERE ri.transaction_id = `transaction`.transaction_id), 0))), 0) AS cups
FROM `transaction` WHERE company_id = @company AND status = 'completed' AND transaction_date BETWEEN @from AND @to;

-- 5. Stok sesi: terjual per menu per sesi aktif (session/active.php, active-drivers.php, public/active-driver-stocks.php, session/end.php).
SELECT s.menu_id, s.qty_start,
       COALESCE(SUM((td.quantity - COALESCE((SELECT SUM(ri.quantity) FROM transaction_refund_item ri WHERE ri.detail_id = td.detail_id), 0))), 0) AS qty_sold
FROM work_session_stock s
LEFT JOIN `transaction` t ON t.session_id = s.session_id AND t.status = 'completed'
LEFT JOIN transaction_detail td ON td.transaction_id = t.transaction_id AND td.menu_id = s.menu_id
WHERE s.session_id = (SELECT session_id FROM work_session WHERE status = 'active' AND company_id = @company LIMIT 1)
GROUP BY s.menu_id, s.qty_start;

-- 6. Uang refund per tanggal refund (dashboard/index.php, finance/report.php, royalty_payment.php, wa_recap_lib.php).
SELECT refund_date, SUM(amount) AS refunded FROM transaction_refund WHERE company_id = @company AND refund_date BETWEEN @from AND @to GROUP BY refund_date;

-- 7. Refund per metode / pembuat / penjual (dashboard/statistic.php, weekly_report_data.php).
SELECT r.refund_date, r.method, t.created_by AS creator, COALESCE(t.created_for, t.created_by) AS seller, SUM(r.amount) AS amt
FROM transaction_refund r JOIN `transaction` t ON t.transaction_id = r.transaction_id
WHERE r.company_id = @company AND r.refund_date BETWEEN @from AND @to
GROUP BY r.refund_date, r.method, t.created_by, COALESCE(t.created_for, t.created_by);

-- 8. Kas tunai refund per penjual (setoran/day.php).
SELECT COALESCE(t.created_for, t.created_by) AS cashier, t.created_by, t.session_id, t.source, SUM(r.amount) AS amount
FROM transaction_refund r JOIN `transaction` t ON t.transaction_id = r.transaction_id
WHERE r.company_id = @company AND r.refund_date = CURDATE() AND r.method = 'cash' AND t.status = 'completed'
GROUP BY COALESCE(t.created_for, t.created_by), t.created_by, t.session_id, t.source;

-- 9. Refund per transaksi + cup yang dikembalikan (pos/history.php).
SELECT r.transaction_id, SUM(r.amount) AS refunded FROM transaction_refund r WHERE r.company_id = @company GROUP BY r.transaction_id LIMIT 10;
SELECT transaction_id, SUM(quantity) AS cups_back FROM transaction_refund_item GROUP BY transaction_id LIMIT 10;

-- 10. Penggunaan promo tanpa transaksi void (promo/promo.php).
SELECT tp.promo_id, COUNT(*) AS used FROM transaction_promo tp LEFT JOIN `transaction` t ON t.transaction_id = tp.transaction_id
WHERE COALESCE(t.status, 'completed') = 'completed' GROUP BY tp.promo_id LIMIT 10;

-- 11. Konsistensi: tidak boleh ada refund pada transaksi void, dan total refund tidak melebihi total transaksi. Keduanya harus 0 baris.
SELECT r.transaction_id FROM transaction_refund r JOIN `transaction` t ON t.transaction_id = r.transaction_id WHERE t.status = 'voided' LIMIT 5;
SELECT t.transaction_id, t.total_amount, SUM(r.amount) AS refunded
FROM `transaction` t JOIN transaction_refund r ON r.transaction_id = t.transaction_id GROUP BY t.transaction_id, t.total_amount HAVING refunded > t.total_amount LIMIT 5;
