<?php
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Ho_Chi_Minh');

function logPawCareError(string $operation, Throwable $error): void
{
    // Keep SQL, request values and exception messages out of the log.
    error_log(sprintf(
        '%s: %s at %s:%d (driver code %d)',
        $operation,
        get_class($error),
        basename($error->getFile()),
        $error->getLine(),
        $error instanceof PDOException ? (int) ($error->errorInfo[1] ?? 0) : 0
    ));
}

set_exception_handler(static function (Throwable $error): void {
    logPawCareError('Unhandled application error', $error);
    http_response_code(500);
    echo 'Unable to process your request. Please try again later.';
});

// Secure session configuration
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS'])
                      && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

// Database configuration
$host    = '127.0.0.1';
$db      = 'pawcare_v2';
$charset = 'utf8mb4';

$dsn = "mysql:host=$host;dbname=$db;charset=$charset";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $configPath = __DIR__ . '/db.local.php';
    if (!is_file($configPath) || !is_readable($configPath)) {
        throw new RuntimeException('Database configuration unavailable');
    }

    $credentials = require $configPath;
    if (!is_array($credentials)
        || !is_string($credentials['username'] ?? null)
        || trim($credentials['username']) === ''
        || !is_string($credentials['password'] ?? null)
    ) {
        throw new RuntimeException('Invalid database configuration');
    }

    $pdo = new PDO($dsn, $credentials['username'], $credentials['password'], $options);
    unset($credentials);
    $pdo->exec("SET SESSION time_zone = '+07:00'");
} catch (Throwable $e) {
    logPawCareError('Database connection failed', $e);

    http_response_code(500);
    exit('Service unavailable. Please contact the administrator.');
}
