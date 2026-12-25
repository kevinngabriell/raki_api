<?php
// GET /media.php?key=raki/menu/2026-12/<hash>.webp
// Proxy foto Raki dari object storage (sama seperti Kasso). Bucket tetap privat: kredensial hanya ada di server,
// browser/app cukup membuka URL ini. Hanya key yang persis diketahui yang bisa dibaca (tidak ada listing/pencarian).
// Tidak memakai envelope JSON: respons berupa gambar (atau teks biasa untuk error).
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/core/ObjectStorage.php';

function mediaFail(int $status, string $message): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message;
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
    mediaFail(405, 'Method Not Allowed');
}

$key = (string)($_GET['key'] ?? '');
// Hanya folder S3_KEY_PREFIX (default raki; dev memakai raki_dev) dan karakter aman. Tanpa ".." supaya tidak bisa keluar dari folder.
$keyPrefix = trim((string)($_ENV['S3_KEY_PREFIX'] ?? ''), '/') ?: 'raki';
if ($key === '' || strlen($key) > 300 || !preg_match('#^' . preg_quote($keyPrefix, '#') . '/[A-Za-z0-9][A-Za-z0-9/_.\-]*$#', $key) || str_contains($key, '..')) {
    mediaFail(404, 'Not Found');
}

// Private files (supply payment proofs) are never proxied: they are opened with a short-lived presigned URL (A3-029).
if (ObjectStorage::isPrivateKey($key)) {
    mediaFail(404, 'Not Found');
}

$types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
$ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
if (!isset($types[$ext])) {
    mediaFail(404, 'Not Found');
}

try {
    $body = ObjectStorage::fromEnv()->get($key);
} catch (Throwable $e) {
    error_log('media.php: ' . $e->getMessage());
    mediaFail(502, 'Bad Gateway');
}
if ($body === null) {
    mediaFail(404, 'Not Found');
}

header('Content-Type: ' . $types[$ext]);
header('Content-Length: ' . strlen($body));
// Key berisi hash acak per upload dan tidak pernah ditimpa, jadi boleh di-cache lama.
header('Cache-Control: public, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    echo $body;
}
