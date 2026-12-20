<?php
class DB {
  private static ?mysqli $conn = null;

  /**
   * The one shared connection. It always starts in MOVIRA_CORE_SCHEMA, but every query in this code base qualifies its schema
   * ({core}.table / {DB_SCHEMA}.table), so nothing should depend on the default database. The old $dbName argument called
   * select_db() on the shared handle and silently changed the default for everything after it (A1-024), so it is ignored now.
   */
  public static function conn(?string $dbName = null): mysqli {
    try {
      return self::connectOrThrow();
    } catch (mysqli_sql_exception $e) {
      error_log('DB connect failed: ' . $e->getMessage());
      self::failRequest();
    }
  }

  /** Same connection, but a failure is thrown instead of answered: for callers that must survive it (the request logger at shutdown). */
  public static function connectOrThrow(): mysqli {
    if (self::$conn instanceof mysqli) {
      return self::$conn;
    }

    $host = $_ENV['DB_HOST'] ?? '127.0.0.1';
    $port = (int)($_ENV['DB_PORT'] ?? 3306);
    $user = $_ENV['DB_USER'] ?? '';
    $pass = $_ENV['DB_PASS'] ?? '';
    $defaultDb = $_ENV['MOVIRA_CORE_SCHEMA'] ?? '';

    // mysqli throws mysqli_sql_exception (PHP >= 8.1); the old `if ($conn->connect_error)` branch could never run.
    $conn = mysqli_init();
    // Set per connection by the server itself instead of an extra round trip after every connect.
    $conn->options(MYSQLI_INIT_COMMAND, "SET time_zone = '+07:00'");
    $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
    $conn->real_connect($host, $user, $pass, $defaultDb, $port);
    $conn->set_charset('utf8mb4');

    self::$conn = $conn;
    return self::$conn;
  }

  private static function failRequest(): never {
    if (class_exists('RequestLogger')) {
      RequestLogger::setOutcome(500, 'ERR_COMMON_005', 'Database connection failed');
    }
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
      http_response_code(500);
      header('Content-Type: application/json; charset=utf-8');
      header('Cache-Control: no-store');
    }
    echo json_encode([
      'success' => false,
      'message' => 'Database connection failed',
      'data' => null,
      'meta' => null,
      'error' => [
        'code' => 'ERR_COMMON_005',
        'message' => 'Database connection failed',
        'http_status' => 500,
        'details' => [],
        'request_id' => class_exists('RequestLogger') ? RequestLogger::requestId() : '00000000-0000-7000-8000-000000000000',
      ],
    ]);
    exit;
  }

  /** Runs a query; returns the result set, or true for statements without one. Prepared statements are closed before returning. */
  public static function query(string $sql, array $params = []): mysqli_result|bool {
    $conn = self::conn();

    if (empty($params)) {
      return $conn->query($sql);
    }

    $stmt = $conn->prepare($sql);
    $types = '';
    foreach ($params as $p) {
      $types .= is_int($p) ? 'i' : (is_float($p) ? 'd' : 's');
    }

    $stmt->bind_param($types, ...$params);
    $stmt->execute();

    // get_result() needs mysqlnd (also what the rest of this code base assumes); the result stays usable after close().
    $res = $stmt->get_result();
    $stmt->close();
    return $res ?: true;
  }
}
