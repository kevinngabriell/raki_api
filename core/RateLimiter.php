<?php
// Fixed-window rate limiter / lockout backed by the database (A1-004). Shared by every PHP process, so it also works
// behind `php -S` and php-fpm alike. nginx `limit_req` (deploy/nginx-raki-api.conf) is the coarse first layer;
// this one adds per-account lockout that nginx cannot do.
//
// Table: {DB_SCHEMA}.auth_throttle (migrations/014_auth_throttle.sql). If the table is missing the limiter fails OPEN
// (logs once) so a missing migration can never lock everybody out of the POS.

final class RateLimiter
{
    private static function table(): string
    {
        return DB_SCHEMA . '.auth_throttle';
    }

    /** Stable, bounded key: never stores the raw username / phone / IP. */
    public static function key(string $scope, string $subject): string
    {
        return $scope . ':' . hash('sha256', strtolower(trim($subject)));
    }

    /**
     * Counts one event for $key and answers whether it is more than the $max-th within $windowSeconds.
     * Returns 0 when allowed, otherwise the seconds until the window ends.
     */
    public static function hit(string $key, int $max, int $windowSeconds): int
    {
        try {
            $conn = DB::conn();
            $now  = time();
            $t    = self::table();
            // One atomic statement: open a new window if the old one ended, otherwise count.
            $stmt = $conn->prepare(
                "INSERT INTO $t (throttle_key, window_start, attempts) VALUES (?, ?, 1)
                 ON DUPLICATE KEY UPDATE
                   attempts     = IF(window_start <= ?, 1, attempts + 1),
                   window_start = IF(window_start <= ?, ?, window_start)"
            );
            $expired = $now - $windowSeconds;
            $stmt->bind_param('siiii', $key, $now, $expired, $expired, $now);
            $stmt->execute();
            $stmt->close();
            return self::retryAfter($conn, $key, $max, $windowSeconds, $now, false);
        } catch (Throwable $e) {
            self::failOpen($e);
            return 0;
        }
    }

    /** Read-only check, for "was this account already locked out?" before doing expensive work. */
    public static function blocked(string $key, int $max, int $windowSeconds): int
    {
        try {
            return self::retryAfter(DB::conn(), $key, $max, $windowSeconds, time(), true);
        } catch (Throwable $e) {
            self::failOpen($e);
            return 0;
        }
    }

    /** Forgets a key (e.g. after a successful login). */
    public static function clear(string $key): void
    {
        try {
            $stmt = DB::conn()->prepare('DELETE FROM ' . self::table() . ' WHERE throttle_key = ?');
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            self::failOpen($e);
        }
    }

    /** Answers 429 (with Retry-After) when $retryAfter > 0. */
    public static function enforce(int $retryAfter): void
    {
        if ($retryAfter > 0) {
            if (!headers_sent()) {
                header('Retry-After: ' . $retryAfter);
            }
            Response::tooManyRequests($retryAfter);
        }
    }

    /** $reached = true: blocked once the allowance is used up (attempts >= max). false: blocked only when this event went over it (attempts > max). */
    private static function retryAfter(mysqli $conn, string $key, int $max, int $windowSeconds, int $now, bool $reached): int
    {
        $stmt = $conn->prepare('SELECT attempts, window_start FROM ' . self::table() . ' WHERE throttle_key = ?');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $over = $row ? ((int)$row['attempts'] - ($reached ? 0 : 1)) >= $max : false;
        if (!$over) {
            return 0;
        }
        $left = (int)$row['window_start'] + $windowSeconds - $now;
        return $left > 0 ? $left : 0;
    }

    private static function failOpen(Throwable $e): void
    {
        static $logged = false;
        if (!$logged) {
            $logged = true;
            error_log('RateLimiter disabled (run migrations/014_auth_throttle.sql): ' . $e->getMessage());
        }
    }

    /** Housekeeping, called opportunistically (1 in 200 hits is plenty): drops windows older than a day. */
    public static function purge(): void
    {
        try {
            $cut = time() - 86400;
            $stmt = DB::conn()->prepare('DELETE FROM ' . self::table() . ' WHERE window_start < ?');
            $stmt->bind_param('i', $cut);
            $stmt->execute();
            $stmt->close();
        } catch (Throwable $e) {
            self::failOpen($e);
        }
    }
}
