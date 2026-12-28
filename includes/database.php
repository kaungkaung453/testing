<?php
// The threaded Windows Apache service shares its process with other sites.
// Load its deployment settings per request. Never publish them with putenv().
$localApache = PHP_OS_FAMILY === 'Windows' && PHP_SAPI === 'apache2handler';
$mode = getenv('PAWCARE_DB_MODE', true);
if (!$localApache && ($mode === false || $mode === 'legacy') && getenv('PAWCARE_DB_TARGET', true) === false
    && getenv('PAWCARE_DB_SECRET', true) === false) {
    require_once __DIR__ . '/../config/db.php';
    // A missed configuration step must not enable the old writer after cutover.
    if ($pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND
        ((table_name='appointment_services' AND column_name='is_vaccination')
        OR (table_name='vaccinations' AND column_name='appointment_service_id')) LIMIT 1")->fetchColumn()) {
        http_response_code(503);
        exit('Service unavailable. Please contact the administrator.');
    }
    return;
}

ini_set('display_errors', '0');
date_default_timezone_set('Asia/Ho_Chi_Minh');
require_once __DIR__ . '/enforcement.php';
if (!function_exists('logPawCareError')) {
    function logPawCareError(string $operation, Throwable $error): void
    {
        error_log(sprintf('%s (%s, driver %d)', $operation, get_class($error),
            $error instanceof PDOException ? ($error->errorInfo[1] ?? 0) : 0));
    }
}
set_exception_handler(static function (Throwable $e): void {
    logPawCareError('PawCare request failed', $e);
    http_response_code(500);
    echo 'Unable to process your request. Please try again later.';
});

function pawCareSecretFile(string $path): string
{
    $value = @file_get_contents($path, false, null, 0, 65);
    if (!is_string($value) || !preg_match('/^[0-9a-f]{64}$/D', $value)) {
        throw new RuntimeException('Deployment credential unavailable');
    }
    return $value;
}

try {
    if ($localApache) {
        $site = require __DIR__ . '/../config/db.local.php';
        if (($site['mode'] ?? '') !== 'migrated' || ($site['target'] ?? '') !== 'pawcare_v2') {
            throw new RuntimeException('Working configuration unavailable');
        }
        $mode = $site['mode'];
        $target = $site['target'];
        // An empty file setting disables review, even if the host has CLI variables.
        define('PAWCARE_REVIEW_FILE', $site['review_file'] ?? '');
    } else {
        $target = (string) getenv('PAWCARE_DB_TARGET', true);
    }
    $allowed = ['pawcare_v2','pawcare_v2_test'];
    if (PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli') {
        $allowed[] = PawCare\Deploy\LAB;
    }
    if ($mode !== 'migrated' || !in_array($target,$allowed,true)) {
        throw new RuntimeException('Deployment mode');
    }
    $pdo = PawCare\Deploy\connectAs($target, PawCare\Deploy\identities($target)['app'],
        $localApache ? pawCareSecretFile($site['app_file']) : (string) getenv('PAWCARE_DB_SECRET', true));
    PawCare\Deploy\verifyRuntime($pdo,$target);
    define('PAWCARE_VERIFIED_TARGET', $target);
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.use_strict_mode','1');
        ini_set('session.use_only_cookies','1');
        session_set_cookie_params(['lifetime'=>0,'path'=>'/',
            'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly'=>true,'samesite'=>'Lax']);
        session_start();
    }
} catch (Throwable $e) {
    logPawCareError('Deployment verification failed', $e);
    http_response_code(503);
    exit('Service unavailable. Please contact the administrator.');
}
