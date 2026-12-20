<?php
// Masa simpan jejak audit dan log Raki: 90 hari, sama dengan Kasso (kasso-api/maintenance/retention.php). Fungsi di sini murni
// (tanpa DB) supaya bisa dites; pembersihan sungguhan ada di scripts/purge.php.

/** Log request teknis dan jejak audit aplikasi: dihapus setelah ini. */
const RETENTION_LOG_DAYS = 90;
/** Batas bawah yang diterima CLI. Mencegah salah ketik (mis. --days=0) menghapus semua log. */
const RETENTION_MIN_DAYS = 7;

/** Batas waktu 'Y-m-d H:i:s': baris yang lebih lama dari ini boleh dihapus. */
function retentionCutoff(DateTimeImmutable $now, int $days): string {
    return $now->sub(new DateInterval('P' . max(0, $days) . 'D'))->format('Y-m-d H:i:s');
}

/** Angka hari dari argumen CLI, atau null kalau bukan bilangan bulat >= RETENTION_MIN_DAYS. */
function retentionParseDays(?string $raw): ?int {
    if ($raw === null || !ctype_digit($raw)) {
        return null;
    }
    $n = (int)$raw;
    return $n >= RETENTION_MIN_DAYS ? $n : null;
}
