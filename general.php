<?php

require_once __DIR__ . '/core/ErrorCode.php';
require_once __DIR__ . '/core/ApiException.php';
require_once __DIR__ . '/core/Response.php';
require_once __DIR__ . '/core/RequestLogger.php';
require_once __DIR__ . '/core/ObjectStorage.php';
require_once __DIR__ . '/core/DirectUpload.php';
require_once __DIR__ . '/core/Access.php';
require_once __DIR__ . '/core/Auth.php';
require_once __DIR__ . '/core/RateLimiter.php';
require_once __DIR__ . '/core/Audit.php';
require_once __DIR__ . '/core/Sellable.php';
require_once __DIR__ . '/core/ResponseCache.php';
require_once __DIR__ . '/core/Stamp.php';

$isCli = php_sapi_name() === 'cli';

date_default_timezone_set('Asia/Jakarta');
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/storage/logs/php-errors.log');
// Stack traces in the log table must not carry argument values such as passwords or secrets (A1-021).
ini_set('zend.exception_ignore_args', '1');

set_exception_handler(function (Throwable $e): void {
    if ($e instanceof ApiException) {
        RequestLogger::setOutcome($e->httpStatus, $e->errCode, $e->getMessage());
        Response::error($e->errCode, $e->getMessage(), $e->httpStatus, $e->details);
    }

    RequestLogger::setException($e);
    RequestLogger::setOutcome(500, 'ERR_COMMON_005', $e->getMessage());
    Response::internalError();
});

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    // Legacy endpoints rely on warnings/notices/deprecations being non-fatal, so they are logged and execution goes on.
    // With RAKI_STRICT_ERRORS=1 (dev/staging) a warning becomes an ErrorException, which is how hidden bugs get found (A1-022).
    if ($severity & (E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_WARNING | E_USER_NOTICE | E_USER_DEPRECATED | E_STRICT)) {
        error_log("PHP [{$severity}] {$message} in {$file}:{$line}");
        if (($_ENV['RAKI_STRICT_ERRORS'] ?? '') === '1' && !($severity & (E_DEPRECATED | E_USER_DEPRECATED))) {
            throw new ErrorException($message, 0, $severity, $file, $line);
        }
        return true;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

// .env must be loaded before the CORS check below; endpoints include this file before config.php.
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/config.php';

if (!$isCli) {
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    // The apps are Capacitor shells (capacitor://localhost, https://localhost) plus the web dashboard. localhost:3000 is a dev
    // convenience only; a production box with an empty CORS_ALLOWED_ORIGINS gets just the native app origins (A1-023, A1-038).
    $corsDefault = APP_ENV === 'production' ? 'capacitor://localhost,https://localhost' : 'http://localhost:3000,capacitor://localhost,https://localhost';
    $corsRaw = trim((string)($_ENV['CORS_ALLOWED_ORIGINS'] ?? ''));
    $allowed_origins = array_values(array_filter(array_map('trim', explode(',', $corsRaw !== '' ? $corsRaw : $corsDefault))));

    // No Allow-Credentials: auth is a Bearer header, there are no cookies (A1-038).
    if (in_array($origin, $allowed_origins, true)) {
        header("Access-Control-Allow-Origin: $origin");
    }
    header("Vary: Origin");

    header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Origin, Accept, X-Request-ID, X-Idempotency-Key");
    header("Access-Control-Max-Age: 600");

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(200);
        exit();
    }

    RequestLogger::init();
} else {
    RequestLogger::init('cli');
}

// Every list endpoint pages with at most this many rows per call (performance); a bigger ?limit is clamped, not refused.
const MAX_PAGE_LIMIT = 15;

/**
 * A start/end pair from the query string: both Y-m-d, in order, at most $maxDays apart. Answers 422 otherwise.
 * Reports used to run for any range at all, so one request for "2000-01-01 to today" held the database for minutes (A3-018).
 * @return array{0:string,1:string}
 */
function requireDateRange($start, $end, int $maxDays = 365): array {
    $s = is_string($start) ? DateTime::createFromFormat('!Y-m-d', $start) : false;
    $e = is_string($end) ? DateTime::createFromFormat('!Y-m-d', $end) : false;
    if (!$s || !$e || $s->format('Y-m-d') !== $start || $e->format('Y-m-d') !== $end) {
        jsonResponse(422, 'start_date dan end_date harus berformat YYYY-MM-DD');
    }
    if ($e < $s) {
        jsonResponse(422, 'start_date tidak boleh setelah end_date');
    }
    if ($s->diff($e)->days > $maxDays) {
        jsonResponse(422, "Rentang tanggal maksimal $maxDays hari");
    }
    return [$start, $end];
}

/** A page number from the query string: whole, at least 1. A page of 0 or -3 made OFFSET negative and the query failed with a 500 (A3-035). */
function pageNumber($value): int {
    return max(1, (int)$value);
}

/**
 * The pagination block of a list response. The list endpoints grew two spellings (total / total_pages / page and
 * total_data / total_page / current_page); every key is sent so old and new clients keep working (A2-049).
 */
function paginationMeta(int $total, int $page, int $limit): array {
    $pages = $limit > 0 ? (int)ceil($total / $limit) : 0;
    return [
        'page' => $page, 'current_page' => $page,
        'limit' => $limit,
        'total' => $total, 'total_data' => $total,
        'total_pages' => $pages, 'total_page' => $pages,
    ];
}

/** A user's search text as a LIKE '%…%' pattern with % _ and \\ escaped, so searching "50%" does not match everything (A2-048). */
function likePattern(string $search): string {
    return '%' . addcslashes($search, '\\%_') . '%';
}

function pageLimit($value, int $default = 10): int {
    $n = (int)$value;
    return min(MAX_PAGE_LIMIT, $n >= 1 ? $n : min($default, MAX_PAGE_LIMIT));
}

/**
 * A UNIQUE index refused the insert (MySQL error 1062): answer 409 with $message instead of a 500. A name checked in PHP can still be
 * taken by a second request between the check and the insert; the index is what decides, this turns its refusal into a clean answer (A3-048).
 */
function throwIfDuplicateKey(Throwable $e, string $message): void {
    if ($e instanceof mysqli_sql_exception && (int)$e->getCode() === 1062) {
        throw new ApiException('ERR_COMMON_008', 409, $message);
    }
}

function jsonResponse($code, $message, $data = []): never
{
    if ($code >= 200 && $code < 300) {
        // List endpoints keep `data.pagination` (existing clients read it) and now also expose it as `meta.pagination`,
        // the place the envelope reserves for it (A1-019). Clients can migrate at their own pace; the old key goes later.
        $meta = (is_array($data) && isset($data['pagination']) && is_array($data['pagination']))
            ? ['pagination' => $data['pagination']]
            : null;
        ResponseCache::store((int)$code, $message, $data); // A3-018: no-op unless a report asked for caching
        Response::success($data, $meta, $code, (string)$message);
    }

    // One code per HTTP status, so error.code can be trusted by clients (A1-018). 401 splits "wrong credentials" from "bad token".
    $errorCode = match (true) {
        $code === 401 && $message === 'Invalid credentials' => 'ERR_AUTH_001',
        $code === 401 => 'ERR_AUTH_003',
        $code === 403 => 'ERR_COMMON_003',
        $code === 404 => 'ERR_COMMON_002',
        $code === 405 => 'ERR_COMMON_006',
        $code === 409 => 'ERR_COMMON_008',
        $code === 410 => 'ERR_COMMON_010',
        $code === 413 => 'ERR_COMMON_011',
        $code === 422 => 'ERR_COMMON_001',
        $code === 423 => 'ERR_COMMON_012',
        $code === 429 => 'ERR_COMMON_004',
        $code === 502 => 'ERR_COMMON_013',
        default       => 'ERR_COMMON_005',
    };

    Response::error($errorCode, (string)$message, $code, is_array($data) ? $data : []);
}

function getUserIP() {
    // Forwarded headers are client controlled. Behind our own nginx (loopback) the proxy sets X-Real-IP to $remote_addr,
    // overwriting whatever the client sent (deploy/nginx-raki-api.conf), so that is the only header trusted. X-Forwarded-For
    // is only a fallback for a proxy that does not set X-Real-IP, and then its LAST hop (the one our proxy appended) is used (A1-020).
    $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (in_array($remote, ['127.0.0.1', '::1'], true)) {
        $real = trim((string)($_SERVER['HTTP_X_REAL_IP'] ?? ''));
        if ($real !== '' && filter_var($real, FILTER_VALIDATE_IP)) {
            return $real;
        }
        $fwd = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($fwd !== '') {
            $hops = array_map('trim', explode(',', $fwd));
            $last = end($hops);
            if ($last !== false && filter_var($last, FILTER_VALIDATE_IP)) {
                return $last;
            }
        }
    }
    return $remote;
}

function getCurrentDateTimeJakarta(): string {
    $dt = new DateTime('now', new DateTimeZone('Asia/Jakarta'));
    return $dt->format('Y-m-d H:i:s');
}

function getMonthRoman(): string {
    date_default_timezone_set('Asia/Jakarta');
    $month = date('n');

    $romanMonths = [
        1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV',
        5 => 'V', 6 => 'VI', 7 => 'VII', 8 => 'VIII',
        9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'
    ];

    return $romanMonths[$month];
}

function normalizeDateTimeOrNull($s) {
    if (!isset($s) || $s === '' || $s === null) return null;
    $s = trim((string)$s);

    $formats = ['Y-m-d H:i:s', 'Y-m-d\TH:i:sP', 'Y-m-d'];
    foreach ($formats as $fmt) {
        $dt = DateTime::createFromFormat($fmt, $s);
        if ($dt) return $dt->format('Y-m-d H:i:s');
    }
    return null;
}

/** Owner-only rule for managing the menu module (menu, category, package). Role ids: MENU_MANAGER_ROLE_IDS, comma-separated. */
function isMenuManager(object $decoded): bool {
    $roles = array_filter(array_map('trim', explode(',', $_ENV['MENU_MANAGER_ROLE_IDS'] ?? 'app_role6902bbb67a429')));
    return in_array($decoded->role ?? '', $roles, true);
}

/** Mitra/Franchise may read the full menu catalog (GET show_all), never change it. */
function isMenuReader(object $decoded): bool {
    return ($decoded->role ?? '') === ACCESS_ROLE_MITRA;
}

/**
 * An empty LIST answers 404 on purpose (owner decision, A3-036): "200 with []" would claim there is data. The body carries
 * reason "empty_list" so a client can tell "nothing yet" from a wrong id/URL. Clients (dashboard lib/paginate.ts, lib/api.ts
 * isEmptyList) treat it as an empty list. It is not an error, so it is not logged as one.
 */
function jsonEmptyList(string $message): never {
    jsonResponse(404, $message, ['reason' => 'empty_list']);
}

/** Logs (via log.php) and sends an error response. */
function apiReject($conn, string $endpoint, string $method, ?string $username, int $status, string $message): never {
    logApiError($conn, [
        'error_level'   => $status >= 500 ? 'error' : 'warning',
        'http_status'   => $status,
        'endpoint'      => $endpoint,
        'method'        => $method,
        'error_message' => $message,
        'user_identifier' => $username,
        'company_id'      => null,
    ]);
    jsonResponse($status, $message);
}

/** Runs a "SELECT COUNT(...) ... WHERE x = ?" style query with one string parameter. */
function referenceCount($conn, string $sql, string $id): int {
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException('Database query error');
    }
    $stmt->bind_param('s', $id);
    $stmt->execute();
    $n = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
    $stmt->close();
    return $n;
}

function iniBytes(string $value): int {
    $value = trim($value);
    $n = (int)$value;
    return match (strtolower(substr($value, -1))) { 'g' => $n << 30, 'm' => $n << 20, 'k' => $n << 10, default => $n };
}

/** PHP silently empties $_POST/$_FILES when the body exceeds post_max_size; say so instead of failing confusingly. */
function rejectOversizedBody(): void {
    $limit = iniBytes((string)ini_get('post_max_size'));
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($limit > 0 && $len > $limit) {
        throw new ApiException('ERR_COMMON_007', 413, 'Upload is too large for the server (limit ' . ini_get('post_max_size') . ')');
    }
}

/**
 * Validates an uploaded photo, builds a 600px WEBP thumbnail and stores both in the S3-compatible bucket.
 * $withThumb = false: no thumbnail is made or stored (payment proofs are shown full size; the thumbnail was made and thrown away, A3-029).
 * Returns [imageUrl, thumbUrl|null]. Throws ApiException (422) for a bad file, RuntimeException for storage faults.
 */
function handle_menu_image_upload(array $file, string $bucket = 'menu', bool $withThumb = true): array {
    $err = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        throw new ApiException('ERR_COMMON_007', 413, 'Image is larger than the server upload limit (' . ini_get('upload_max_filesize') . ')');
    }
    if ($err !== UPLOAD_ERR_OK) {
        throw new ApiException('ERR_COMMON_007', 422, 'Upload error code: ' . $err);
    }

    $maxBytes = (int)($_ENV['IMAGE_MAX_BYTES'] ?? 10 * 1024 * 1024);
    if (($file['size'] ?? 0) > $maxBytes) {
        throw new ApiException('ERR_COMMON_007', 422, 'Image is too large (max ' . round($maxBytes / 1048576, 1) . ' MB)');
    }

    $ok = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $size = isset($ok[$mime]) ? @getimagesize($file['tmp_name']) : false;
    if ($size === false) {
        throw new ApiException('ERR_COMMON_007', 422, 'Invalid image type (JPG, PNG or WEBP only)');
    }
    // GD needs width x height x 4 bytes of memory; a memory-limit fatal can't be caught.
    $maxSide = (int)($_ENV['IMAGE_MAX_SIDE_PX'] ?? 3000);
    if ($size[0] > $maxSide || $size[1] > $maxSide) {
        throw new ApiException('ERR_COMMON_007', 422, "Image dimensions are too large (max {$maxSide}px per side)");
    }

    // Peak GD use is about (width x height x 4 bytes) x 2: imagerotate() holds the old and the new bitmap at once. A memory-limit fatal
    // cannot be caught, so refuse what would not fit instead (A1-036).
    $limit = iniBytes((string)ini_get('memory_limit'));
    if ($limit > 0 && ($size[0] * $size[1] * 4 * 2.5) + memory_get_usage() > $limit) {
        throw new ApiException('ERR_COMMON_007', 422, 'Image dimensions are too large for the server to process; resize it and try again');
    }

    $storage = ObjectStorage::fromEnv();

    $thumbTmp = tempnam(sys_get_temp_dir(), 'raki_thumb_');
    try {
        try {
            if ($withThumb) create_thumbnail($file['tmp_name'], $thumbTmp);
        } catch (Throwable $e) { // GD warnings arrive as ErrorException, not RuntimeException
            throw new ApiException('ERR_COMMON_007', 422, 'Image cannot be processed');
        }

        // S3_KEY_PREFIX puts every Raki object in one folder of the (shared) bucket, e.g. "raki". media.php only serves that folder.
        $prefix = trim((string)($_ENV['S3_KEY_PREFIX'] ?? ''), '/');
        $base  = ($prefix !== '' ? $prefix . '/' : '') . $bucket . '/' . date('Y-m') . '/' . bin2hex(random_bytes(16));
        $imageKey = $base . '.' . $ok[$mime];
        $thumbKey = $base . '_thumb.webp';

        // Store a re-encoded copy: drops EXIF/GPS and any payload appended to the original bytes.
        $cleanTmp = tempnam(sys_get_temp_dir(), 'raki_clean_');
        try {
            reencode_image($file['tmp_name'], $cleanTmp, $size[2]);
        } catch (Throwable $e) {
            @unlink($cleanTmp);
            throw new ApiException('ERR_COMMON_007', 422, 'Image cannot be processed');
        }
        try {
            $imageUrl = $storage->put($imageKey, file_get_contents($cleanTmp), $mime);
        } finally {
            @unlink($cleanTmp);
        }
        $thumbUrl = null;
        try {
            if ($withThumb) $thumbUrl = $storage->put($thumbKey, file_get_contents($thumbTmp), 'image/webp');
        } catch (Throwable $e) {
            try { $storage->delete($imageKey); } catch (Throwable $ignored) {}
            throw $e;
        }
    } finally {
        @unlink($thumbTmp);
    }

    return [$imageUrl, $thumbUrl];
}

/** Removes photos that live in our bucket. Legacy URLs (old local-disk uploads) are left alone. Never throws. */
function delete_menu_image_urls(array $urls): void {
    try {
        $storage = ObjectStorage::fromEnv();
        foreach (array_unique(array_filter($urls)) as $url) {
            $key = $storage->keyFromUrl($url);
            if ($key !== null) {
                $storage->delete($key);
            }
        }
    } catch (Throwable $e) {
        error_log('delete_menu_image_urls: ' . $e->getMessage());
    }
}

/** Decodes and re-saves an image in its own format, upright, with all metadata stripped. */
function reencode_image(string $srcPath, string $dstPath, int $type): void {
    switch ($type) {
        case IMAGETYPE_JPEG: $img = imagecreatefromjpeg($srcPath); break;
        case IMAGETYPE_PNG:  $img = imagecreatefrompng($srcPath);  break;
        case IMAGETYPE_WEBP: $img = function_exists('imagecreatefromwebp') ? imagecreatefromwebp($srcPath) : false; break;
        default: throw new RuntimeException('Format gambar tidak didukung');
    }
    if (!$img) {
        throw new RuntimeException('Gagal membuka gambar sumber.');
    }

    // Metadata is dropped, so bake the EXIF orientation into the pixels.
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        try {
            $orientation = (int)(@exif_read_data($srcPath)['Orientation'] ?? 1);
        } catch (Throwable $e) {
            $orientation = 1;
        }
        $angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;
        if ($angle !== 0 && ($rotated = imagerotate($img, $angle, 0))) {
            imagedestroy($img);
            $img = $rotated;
        }
    }

    if ($type === IMAGETYPE_PNG || $type === IMAGETYPE_WEBP) {
        imagealphablending($img, false);
        imagesavealpha($img, true);
    }
    $ok = match ($type) {
        IMAGETYPE_JPEG => imagejpeg($img, $dstPath, 90),
        IMAGETYPE_PNG  => imagepng($img, $dstPath, 6),
        IMAGETYPE_WEBP => imagewebp($img, $dstPath, 90),
    };
    imagedestroy($img);
    if (!$ok) {
        throw new RuntimeException('Gagal menyimpan gambar.');
    }
}

function create_thumbnail(string $srcPath, string $dstPath, int $targetW = 600): void {
    if (!file_exists($srcPath)) {
        throw new RuntimeException("Source file tidak ditemukan: $srcPath");
    }

    [$width, $height, $type] = getimagesize($srcPath);
    if (!$width || !$height) {
        throw new RuntimeException("Gagal membaca ukuran gambar.");
    }

    switch ($type) {
        case IMAGETYPE_JPEG:
            $src = imagecreatefromjpeg($srcPath);
            break;
        case IMAGETYPE_PNG:
            $src = imagecreatefrompng($srcPath);
            imagealphablending($src, true);
            imagesavealpha($src, true);
            break;
        case IMAGETYPE_WEBP:
            if (!function_exists('imagecreatefromwebp')) {
                throw new RuntimeException('Server belum mendukung WEBP');
            }
            $src = imagecreatefromwebp($srcPath);
            break;
        default:
            throw new RuntimeException('Format gambar tidak didukung');
    }

    if (!$src) {
        throw new RuntimeException('Gagal membuka gambar sumber.');
    }

    // Browsers show the original upright via its EXIF tag, but WEBP output drops EXIF: rotate the thumbnail to match.
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        try {
            $orientation = (int)(@exif_read_data($srcPath)['Orientation'] ?? 1);
        } catch (Throwable $e) {
            $orientation = 1;
        }
        $angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;
        if ($angle !== 0) {
            $rotated = imagerotate($src, $angle, 0);
            if ($rotated) {
                imagedestroy($src);
                $src = $rotated;
                $width  = imagesx($src);
                $height = imagesy($src);
            }
        }
    }

    $newW = min($targetW, $width);
    $newH = (int) round($newW * ($height / $width));

    $dst = imagecreatetruecolor($newW, $newH);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);

    imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $width, $height);

    if (!function_exists('imagewebp')) {
        imagedestroy($src);
        imagedestroy($dst);
        throw new RuntimeException('Server tidak mendukung penyimpanan WEBP.');
    }

    if (!imagewebp($dst, $dstPath, 80)) {
        throw new RuntimeException('Gagal menyimpan thumbnail.');
    }

    imagedestroy($src);
    imagedestroy($dst);
}

function getAuthHeaders(): array {
    $rawHeaders = getallheaders();
    if ($rawHeaders === false) {
        $rawHeaders = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace('_', ' ', substr($key, 5));
                $name = str_replace(' ', '-', ucwords(strtolower($name)));
                $rawHeaders[$name] = $value;
            }
        }
    }
    return array_change_key_case($rawHeaders, CASE_LOWER);
}

function requireAuth(): object {
    $headers = getAuthHeaders();
    $authHeader = $headers['authorization'] ?? null;

    if (!$authHeader || !str_starts_with($authHeader, 'Bearer ')) {
        Response::error('ERR_AUTH_002', 'Authorization header tidak ditemukan', 401);
    }

    $token = substr($authHeader, 7);

    try {
        $decoded = Firebase\JWT\JWT::decode($token, new Firebase\JWT\Key($_ENV['JWT_SECRET'], 'HS256'));
    } catch (Exception $e) {
        Response::error('ERR_AUTH_003', 'Token tidak valid atau sudah kedaluwarsa', 401);
    }

    requireActiveAccount($decoded);

    RequestLogger::setActor([
        'username'   => $decoded->username ?? null,
        'company_id' => $decoded->company_id ?? null,
        'app_id'     => $decoded->app_id ?? ACCOUNT_RAKI_APP_ID,
    ]);
    return $decoded;
}

/**
 * Runs on every authenticated request (the lookup was already there; it now also loads role and company).
 *  - the token must be a session token, not a password-reset token (A1-010);
 *  - the user must still exist (fail closed) and be active, not just "not blocked" (A1-009, A1-015);
 *  - a user who was set to nonaktif while logged in loses the session on the next request: 401, details.reason = "inactive"
 *    (the apps clear the token and return to Login);
 *  - tokens issued before the user's last password reset/change are dead: details.reason = "revoked" (A1-005);
 *  - `role` and `company_id` are overwritten with the database values, so a demoted Owner or a user moved to another outlet
 *    stops acting with the old rights immediately instead of when the token expires (A1-009).
 */
function requireActiveAccount(object $decoded): void {
    $username = (string)($decoded->username ?? '');
    if ($username === '' || !authIsAccessToken($decoded)) {
        Response::error('ERR_AUTH_003', 'Token tidak valid atau sudah kedaluwarsa', 401);
    }
    require_once __DIR__ . '/account/account_rules.php';

    $row = authLoadAccount(DB::conn(), $username);
    if ($row === null) {
        Response::error('ERR_AUTH_003', 'Token tidak valid atau sudah kedaluwarsa', 401);
    }

    if (isset($decoded->uid) && (string)$decoded->uid !== (string)$row['user_id']) {
        Response::error('ERR_AUTH_003', 'Token tidak valid atau sudah kedaluwarsa', 401);
    }
    if (accountStatusBlockMessage($row['account_status'] ?? null, true) !== null) {
        Response::error('ERR_AUTH_002', 'Akun kamu nonaktif. Hubungi admin RAKI.', 401, ['reason' => 'inactive']);
    }
    if (authTokenRevoked($decoded, $row)) {
        Response::error('ERR_AUTH_002', 'Sesi sudah berakhir. Silakan login ulang.', 401, ['reason' => 'revoked']);
    }

    $decoded->role       = $row['app_role_id'];
    $decoded->company_id = $row['company_id'];
}

/**
 * Reads the JSON body of a public endpoint: at most $maxBytes (413 beyond it), and it must decode to an object/array (422 otherwise),
 * so the handlers can rely on an array and never meet a scalar or a megabyte of junk (A1-039, A1-022).
 */
function readJsonBody(int $maxBytes = 65536): array {
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > $maxBytes) {
        jsonResponse(413, 'Request body terlalu besar');
    }
    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false || strlen($raw) > $maxBytes) {
        jsonResponse(413, 'Request body terlalu besar');
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        jsonResponse(422, 'Body harus berupa JSON object');
    }
    return $data;
}

/** A string field of a decoded body: trimmed, or '' when it is missing or not a string (a JSON array/object must not reach trim()). */
function bodyString(array $input, string $key): string {
    $v = $input[$key] ?? '';
    return is_string($v) ? trim($v) : (is_int($v) ? (string)$v : '');
}

/**
 * Guard for cron endpoints. Production schedules them from the server crontab through the PHP CLI, so the HTTP route is OFF unless
 * CRON_HTTP_ENABLED=1 (A1-033). When it is on, the secret must come in the X-Cron-Secret header: a ?secret= query string ends up in
 * access logs and Referer headers, so it is no longer read. Answers 404 when HTTP is off, 403 on a missing/wrong secret.
 */
function requireCronSecret(): void {
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (($_ENV['CRON_HTTP_ENABLED'] ?? '') !== '1') {
        jsonResponse(404, 'Not found');
    }
    $secret   = (string)($_ENV['CRON_SECRET'] ?? '');
    $provided = (string)($_SERVER['HTTP_X_CRON_SECRET'] ?? '');
    if ($secret === '' || !hash_equals($secret, $provided)) {
        jsonResponse(403, 'Forbidden');
    }
}

function otpHash(string $code): string
{
    $pepper = $_ENV['OTP_PEPPER'] ?? '';
    if ($pepper === '') {
        throw new Exception('OTP_PEPPER is not configured');
    }
    return hash_hmac('sha256', $code, $pepper);
}

?>
