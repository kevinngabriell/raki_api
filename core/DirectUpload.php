<?php

/**
 * Direct-to-bucket uploads for private files (supply payment proofs, A3-029).
 *
 * The browser asks for a ticket, PUTs the file straight to the object store with a presigned URL, then sends only the key
 * back with the form. The PHP worker never carries the bytes, and the file is never served by media.php: reading goes through
 * a short-lived presigned GET (private_media_url).
 *
 * Pure parts (key shape, validation) live here without touching the network so they can be tested; the S3 calls are in ObjectStorage.
 */
final class DirectUpload
{
    public const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    public const FOLDER = 'supply-payment';
    public const PUT_TTL = 600;

    private static function prefix(): string
    {
        $p = trim((string)($_ENV['S3_KEY_PREFIX'] ?? ''), '/');
        return $p !== '' ? $p . '/' : '';
    }

    public static function maxBytes(): int
    {
        return (int)($_ENV['IMAGE_MAX_BYTES'] ?? 10 * 1024 * 1024);
    }

    /** Fresh random key for a proof, e.g. raki/supply-payment/2026-12/<32 hex>.jpg. */
    public static function newKey(string $contentType): string
    {
        $ext = self::TYPES[$contentType] ?? null;
        if ($ext === null) {
            throw new ApiException('ERR_COMMON_007', 422, 'Tipe file harus JPG, PNG, atau WEBP');
        }
        return self::prefix() . self::FOLDER . '/' . date('Y-m') . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
    }

    /** True only for a key shaped exactly like newKey() makes it, so a client cannot claim some other object in the bucket. */
    public static function isOwnKey(string $key): bool
    {
        $re = '#^' . preg_quote(self::prefix() . self::FOLDER, '#') . '/\d{4}-\d{2}/[0-9a-f]{32}\.(jpg|png|webp)$#';
        return (bool)preg_match($re, $key);
    }

    /** @return array{upload_url:string, method:string, headers:array<string,string>, proof_key:string, expires_in:int} */
    public static function ticket(ObjectStorage $storage, string $contentType, int $size): array
    {
        if ($size <= 0 || $size > self::maxBytes()) {
            throw new ApiException('ERR_COMMON_007', 422, 'Ukuran file maksimal ' . round(self::maxBytes() / 1048576, 1) . ' MB');
        }
        $key = self::newKey($contentType);
        return [
            'upload_url' => $storage->presign('PUT', $key, self::PUT_TTL, $contentType),
            'method'     => 'PUT',
            'headers'    => ['Content-Type' => $contentType],
            'proof_key'  => $key,
            'expires_in' => self::PUT_TTL,
        ];
    }

    /**
     * Checks that the client really uploaded what the ticket allowed. Returns the URL to store in the DB.
     * An object that fails the check is deleted, since nothing will ever reference it.
     */
    public static function claim(ObjectStorage $storage, string $key): string
    {
        if (!self::isOwnKey($key)) {
            throw new ApiException('ERR_COMMON_007', 422, 'proof_key tidak valid');
        }
        $info = $storage->head($key);
        if ($info === null) {
            throw new ApiException('ERR_COMMON_007', 422, 'Bukti belum terunggah, coba unggah ulang');
        }
        $expected = array_search(pathinfo($key, PATHINFO_EXTENSION), self::TYPES, true);
        if ($info['size'] <= 0 || $info['size'] > self::maxBytes() || $info['type'] !== $expected) {
            $storage->delete($key);
            throw new ApiException('ERR_COMMON_007', 422, 'File bukti tidak sesuai (JPG, PNG, atau WEBP, maks ' . round(self::maxBytes() / 1048576, 1) . ' MB)');
        }
        return $storage->publicUrl($key);
    }

    /** URL safe to hand to a browser: private objects become short-lived presigned GET links, everything else is returned as stored. */
    public static function readUrl(ObjectStorage $storage, ?string $url, int $ttl = 900): ?string
    {
        $key = $storage->currentKeyFromUrl($url);
        if ($key === null || !ObjectStorage::isPrivateKey($key)) {
            return $url;
        }
        return $storage->presign('GET', $key, $ttl);
    }
}
