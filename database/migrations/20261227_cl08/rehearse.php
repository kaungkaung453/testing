<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ini_set('display_errors', '0');
ini_set('log_errors', '0');
date_default_timezone_set('Asia/Ho_Chi_Minh');
require __DIR__ . '/archive.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new ErrorException('Local resource unavailable', 0, $severity, $file, $line);
});
try {
    $mode = $argv[1] ?? '';
    if ($mode === '--backup' && $argc === 2) {
        $run = 'cl08_' . date('Ymd_His') . '_' . bin2hex(random_bytes(5));
        echo "Backup set $run\n";
        archiveSources(STORAGE . "/$run");
        exit;
    }
    check($argc === 3 && preg_match('/^cl08_[0-9]{8}_[0-9]{6}_[a-f0-9]{10}$/D', $argv[2]) === 1,
        'Use --backup or --rehearse/--verify with an exact backup set name');
    $folder = STORAGE . '/' . $argv[2];
    require __DIR__ . '/migration.php';
    if ($mode === '--verify') {
        protectedCheck($folder);
        $db = connectLocal(TARGET);
        $db->exec('START TRANSACTION READ ONLY');
        verifyMigration($db, $folder);
        $db->rollBack();
        exit;
    }
    check($mode === '--rehearse', 'Unknown operation');
    require __DIR__ . '/checks.php';
    $db = createRehearsal($folder);
    try {
        migrate($db, $folder);
        verifyMigration($db, $folder);
        rehearseChecks($db, $folder);
        verifyMigration($db, $folder);
    } finally {
        protectedCheck($folder);
    }
} catch (Throwable $e) {
    $reason = $e instanceof StopRun ? $e->getMessage() : get_class($e) . ' code ' . ($e->errorInfo[1] ?? $e->getCode());
    fwrite(STDERR, "STOP $reason at " . basename($e->getFile()) . ':' . $e->getLine() . "\n");
    exit(1);
}
