<?php
// Shared CLI utilities for the two appointment suites. Never bootstrap an application connection.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
date_default_timezone_set('Asia/Ho_Chi_Minh');

// Select one exact target per process. The fresh DB creator cannot opt in.
$entryPoint = realpath($_SERVER['SCRIPT_FILENAME']);
define('REHEARSAL_TEST', $entryPoint !== false && $argc === 2 && (
    ($entryPoint === realpath(__DIR__ . '/appointment_regression.php')
        && in_array($argv[1], ['--rehearsal', '--rehearsal-worker'], true))
    || ($entryPoint === realpath(__DIR__ . '/clinical_review.php')
        && $argv[1] === '--rehearsal')
));
unset($entryPoint);
define('TEST_DB', REHEARSAL_TEST ? 'pawcare_v2_cl08_rehearsal' : 'pawcare_v2_test');
const TABLES = ['appointments', 'appointment_services', 'resource_reservations', 'appointment_status_history'];
const ROOT = __DIR__ . '/..';

final class TestFailure extends RuntimeException {}

function expect(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new TestFailure($reason);
    }
}

function guard(PDO $db): void
{
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== TEST_DB) {
        throw new LogicException('Refusing non-test database');
    }
}

// The hook runs after the real driver succeeds, inside the engine's transaction.
final class TestStatement extends PDOStatement
{
    public static ?Closure $after = null;
    public static ?Closure $inserted = null;
    protected function __construct() {}

    public function execute(?array $params = null): bool
    {
        $ok = parent::execute($params);
        if ($ok && self::$inserted && preg_match('/^\s*INSERT INTO ([a-z_]+)\b/i', $this->queryString, $match)) {
            (self::$inserted)($match[1], $this->rowCount());
        }
        if ($ok && self::$after !== null) {
            (self::$after)($this->queryString);
        }
        return $ok;
    }
}

// Both isolated installation and regression use the reviewed V1 objects.
// Strip only the exact rehearsal qualifier from their declaration headers.
function clinicalObjectDefinitions(): array
{
    $source = str_replace("\r\n", "\n", file_get_contents(ROOT . '/database/migrations/20261227_cl08/V1.sql'));
    expect(hash('sha256', $source) === '81d5e8f993dddada99e15f55ad026ea67851fc7852fbc28e268dffe0ff02a548',
        'Review clinical enforcement definitions');
    $parts = preg_split('/^-- @(trigger|procedure) ([a-z0-9_]+)\n/m', $source, -1, PREG_SPLIT_DELIM_CAPTURE);
    array_shift($parts);
    $objects = [];
    foreach (array_chunk($parts, 3) as [$type,$name,$body]) {
        $objects[$name] = str_replace('pawcare_v2_cl08_rehearsal.', '', rtrim(trim($body), ';'));
    }
    expect(count($objects) === 8, 'Expected six clinical triggers and two routines');
    return $objects;
}

function verifyClinicalObjects(PDO $db): void
{
    $expected = clinicalObjectDefinitions();
    $triggers = $db->query('SELECT trigger_name,action_timing,event_manipulation,event_object_table,action_statement
        FROM information_schema.triggers WHERE trigger_schema=DATABASE()')->fetchAll(PDO::FETCH_NUM);
    $routines = $db->query('SELECT routine_name,routine_definition,security_type FROM information_schema.routines
        WHERE routine_schema=DATABASE()')->fetchAll(PDO::FETCH_NUM);
    expect(count($triggers) === 6 && count($routines) === 2, 'Unexpected database enforcement objects');
    foreach ($triggers as [$name,$timing,$event,$table,$body]) {
        expect(($expected[$name] ?? '') === "CREATE TRIGGER $name\n$timing $event ON $table FOR EACH ROW\n"
            . str_replace("\r\n","\n",$body), 'Unrecognized clinical trigger');
        unset($expected[$name]);
    }
    foreach ($routines as [$name,$body,$security]) {
        expect($security === 'DEFINER' && isset($expected[$name])
            && str_starts_with($expected[$name], "CREATE PROCEDURE $name(")
            && substr($expected[$name], strpos($expected[$name], 'BEGIN')) === str_replace("\r\n","\n",$body),
            'Unrecognized clinical procedure');
        unset($expected[$name]);
    }
    expect(!$expected, 'Missing enforcement definitions');
}

// A finalized vaccination cannot be removed by fixture cleanup. Observe the
// final transaction state, then force the application down its rollback path.
final class RehearsalConnection extends PDO
{
    public ?Closure $rollbackProbe = null;

    public function commit(): bool
    {
        if ($this->rollbackProbe !== null) {
            ($this->rollbackProbe)();
            throw new RuntimeException('Controlled failure before commit');
        }
        return parent::commit();
    }
}

function connection(bool $metadataOnly = false): PDO
{
    $c = require ROOT . '/config/db.local.php';
    $fixtureSecret = getenv('PAWCARE_FIXTURE_SECRET', true);
    if (REHEARSAL_TEST && !$metadataOnly && $fixtureSecret !== false) {
        $c = ['username'=>'pc_fixture_run','password'=>$fixtureSecret];
    }
    $dsn = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
    $driver = REHEARSAL_TEST ? RehearsalConnection::class : PDO::class;
    $db = new $driver($dsn . ';dbname=' . TEST_DB, $c['username'], $c['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
    guard($db);
    if ($metadataOnly) {
        expect(REHEARSAL_TEST, 'Metadata connection requires rehearsal');
        $db->exec('START TRANSACTION READ ONLY');
        return $db;
    }
    if (REHEARSAL_TEST && $fixtureSecret !== false) {
        expect($db->query('SELECT CURRENT_USER()')->fetchColumn() === 'pc_fixture_run@localhost', 'Fixture principal');
    }
    $db->exec("SET SESSION time_zone = '+07:00', innodb_lock_wait_timeout = 10");
    expect($db->query('SELECT @@tx_isolation')->fetchColumn() === 'REPEATABLE-READ', 'Unexpected isolation');
    $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [TestStatement::class, []]);
    return $db;
}

// Unchanged helpers resolve their relative includes in a private, ephemeral tree.
// The application DB bootstrap is never included. No credentials are copied.
function loadEngine(bool $management = false): void
{
    $dir = sys_get_temp_dir() . '/pawcare-' . bin2hex(random_bytes(12));
    expect(mkdir($dir, 0700), 'Cannot create isolated include directory');
    $files = ['availability.php', 'auth_guard.php', 'csrf.php', 'booking.php'];
    if ($management) {
        $files[] = 'customer_appointments.php';
        $files[] = 'admin_appointments.php';
        $files[] = 'service_execution.php';
        $files[] = 'clinical_documentation.php';
        $files[] = 'clinical_records.php';
        $files[] = 'classification_review.php';
    }
    try {
        expect(mkdir("$dir/includes") && mkdir("$dir/config"), 'Cannot prepare isolated includes');
        foreach ($files as $file) {
            expect(copy(ROOT . "/includes/$file", "$dir/includes/$file"), 'Helper copy failed');
        }
        expect(touch("$dir/includes/database.php"), 'Cannot isolate DB include');
        require "$dir/includes/booking.php";
        if ($management) {
            require "$dir/includes/customer_appointments.php";
            require "$dir/includes/service_execution.php";
            require "$dir/includes/clinical_records.php";
            require "$dir/includes/classification_review.php";
        }
    } finally {
        foreach ($files as $file) {
            if (is_file("$dir/includes/$file")) {
                unlink("$dir/includes/$file");
            }
        }
        if (is_file("$dir/includes/database.php")) {
            unlink("$dir/includes/database.php");
        }
        rmdir("$dir/config");
        rmdir("$dir/includes");
        rmdir($dir);
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SESSION = ['user_id' => 4, 'role' => 'customer'];
    $_POST = ['csrf_token' => csrfToken()];
}

function logPawCareError(string $operation, Throwable $error): void
{
    // Capture only safe diagnostics, including driver codes for lock failures.
    $GLOBALS['diagnostic'] = get_class($error) . '/' . (int) ($error instanceof PDOException ? ($error->errorInfo[1] ?? 0) : 0);
}

function rows(string $sql, array $params = []): array
{
    global $pdo;
    return bookingQuery($pdo, $sql, $params)->fetchAll();
}

function snapshots(PDO $db): array
{
    guard($db);
    $state = [];
    foreach (TABLES as $table) {
        $state[$table] = $db->query("SELECT * FROM $table ORDER BY 1")->fetchAll();
    }
    return $state;
}

function safeFailure(Throwable $e): string
{
    if ($e instanceof TestFailure || $e instanceof BookingUnavailable) {
        return $e->getMessage();
    }
    return get_class($e) . ' at line ' . $e->getLine() . ' code ' . (int) $e->getCode();
}

// Verify persisted values independently of the planner's returned timeline.
function verifyBooking(array $result, int $pet, array $order, string $slot, ?int $preferred, ?int $allocated): void
{
    $id = $result['appt_id'];
    $a = rows('SELECT * FROM appointments WHERE appt_id=?', [$id])[0];
    expect($a['customer_id'] === 4 && $a['pet_id'] === $pet && $a['status'] === 'Pending'
        && $a['vet_id'] === null && $a['preferred_vet_id'] === $preferred && $a['start_at'] === "$slot:00", 'Header');
    expect($result['provisional_vet_id'] === $allocated
        && $result['used_alternative'] === ($preferred !== null && $preferred !== $allocated), 'Preference fallback');
    $history = rows('SELECT old_status,new_status,changed_by FROM appointment_status_history WHERE appt_id=?', [$id]);
    expect($history === [['old_status'=>null, 'new_status'=>'Pending', 'changed_by'=>4]], 'Initial history');
    $items = rows("SELECT s.*, r.start_at AS rs, r.end_at AS re, t.resource_type AS rt, t.vet_id
        FROM appointment_services s JOIN resource_reservations r ON r.appointment_service_id=s.id
        JOIN service_resources t ON t.resource_id=r.resource_id
        WHERE s.appt_id=? AND r.released_at IS NULL ORDER BY s.start_at", [$id]);
    expect(array_column($items, 'service_id') === $order, 'Service order or reservation count');
    $cursor = new DateTimeImmutable($slot);
    foreach ($items as $item) {
        $service = rows('SELECT * FROM services WHERE service_id=?', [$item['service_id']])[0];
        if (hasVaccinationSnapshots($GLOBALS['pdo'])) {
            expect($item['is_vaccination'] === (int) ($service['category'] === 'Vaccination'), 'Vaccination snapshot');
        }
        expect($item['status'] === 'Pending' && $service['price'] === $item['unit_price']
            && $service['duration_minutes'] === $item['duration_minutes'] && $service['name'] === $item['service_name']
            && $service['requires_vet'] === $item['requires_vet'] && $service['resource_type'] === $item['resource_type']
            && $item['rt'] === $item['resource_type'] && $item['vet_id'] === ($service['requires_vet'] ? $allocated : null),
            'Service snapshot or resource');
        expect($item['start_at'] === $cursor->format('Y-m-d H:i:s') && $item['rs'] === $item['start_at'], 'Sequential start');
        $cursor = $cursor->modify('+' . $service['duration_minutes'] . ' minutes');
        expect($item['end_at'] === $cursor->format('Y-m-d H:i:s') && $item['re'] === $item['end_at'], 'Exact end');
    }
    expect($a['end_at'] === $cursor->format('Y-m-d H:i:s'), 'Visit end');
}

// Workers run only under a live suite. The random run key travels
// over stdin, never via argv. Each process uses its own session and PDO.
function worker(?Closure $handler = null): void
{
    global $pdo, $key;
    [$key, $parent, $args] = json_decode(trim(fgets(STDIN)), true, 8, JSON_THROW_ON_ERROR);
    guard($pdo);
    expect(preg_match('/^' . TEST_DB . ':[a-f0-9]{32}$/D', $key) === 1
        && (int) rows('SELECT IS_USED_LOCK(?) AS owner', [$key])[0]['owner'] === $parent && $parent > 0,
        'Missing live suite');
    $id = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    TestStatement::$after = static function (string $sql) use ($pdo, $id) {
        if ($pdo->inTransaction() && str_contains($sql, 'LOCK IN SHARE MODE')) {
            TestStatement::$after = null;
            fwrite(STDOUT, "active $id\n");
        }
    };
    try {
        $reply = $handler ? $handler($args) : ['id' => book(...$args)['appt_id']];
    } catch (BookingUnavailable $e) {
        $reply = ['error' => $e->getMessage(), 'driver' => $GLOBALS['diagnostic'] ?? ''];
    }
    expect(!$pdo->inTransaction(), 'Worker transaction open');
    fwrite(STDOUT, json_encode($reply, JSON_THROW_ON_ERROR) . "\n");
}

function startTestWorker(): array
{
    $process = proc_open([PHP_BINARY, SUITE_SCRIPT, REHEARSAL_TEST ? '--rehearsal-worker' : '--worker'], [['pipe','r'],['pipe','w'],['pipe','w']],
        $pipes, null, null, ['bypass_shell' => true]);
    expect(is_resource($process), 'Could not start PHP worker');
    return [$process, $pipes];
}

// Pause A after a real write, then witness B waiting for A or finishing independently.
function contend(Closure $first, array $second, string $pauseAfter = 'INSERT INTO appointment_status_history'): array
{
    global $observer, $key, $parent;
    guard($observer);
    [$process, $pipes] = startTestWorker();
    $sync = 'none';
    try {
        TestStatement::$after = static function (string $sql) use ($pipes, $key, $parent, $second, $observer, $pauseAfter, &$sync) {
            if (!str_contains($sql, $pauseAfter)) {
                return;
            }
            TestStatement::$after = null;
            fwrite($pipes[0], json_encode([$key, $parent, $second], JSON_THROW_ON_ERROR) . "\n");
            $message = fgets($pipes[1]);
            expect($message && preg_match('/^active (\d+)$/', trim($message), $m) === 1, 'Worker failed to synchronize');
            $child = (int) $m[1];
            expect($child !== $parent, 'Shared connection');
            $wait = $observer->prepare('SELECT COUNT(*) FROM information_schema.innodb_lock_waits w
                JOIN information_schema.innodb_trx a ON a.trx_id=w.blocking_trx_id
                JOIN information_schema.innodb_trx b ON b.trx_id=w.requesting_trx_id
                WHERE a.trx_mysql_thread_id=? AND b.trx_mysql_thread_id=?');
            $deadline = microtime(true) + 4;
            do {
                $wait->execute([$parent, $child]);
                if ($wait->fetchColumn()) {
                    $sync = 'lock wait';
                    return;
                }
                if (!$observer->query("SELECT COUNT(*) FROM information_schema.processlist WHERE ID=$child")->fetchColumn()) {
                    $sync = 'finished before first commit';
                    return;
                }
                usleep(150000);
            } while (microtime(true) < $deadline);
            $sync = 'timeout';
        };
        $a = $first();
        expect($sync !== 'none', 'First transaction missed the synchronization point');
        $response = fgets($pipes[1]);
        expect((bool) $response, 'Missing worker outcome');
        $b = json_decode($response, true, 8, JSON_THROW_ON_ERROR);
    } finally {
        TestStatement::$after = null;
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        $exit = proc_close($process);
    }
    expect($exit === 0 && in_array($sync, ['lock wait','finished before first commit'], true), 'Worker or barrier');
    return [$a, $b, $sync];
}

function race(array $first, array $second, string $outcome): void
{
    global $observer;
    $before = array_map('count', snapshots($observer));
    [$a, $b, $sync] = contend(static fn() => book(...$first), $second);
    echo "  $sync, first #{$a['appt_id']}, second " . ($b['id'] ?? $b['error']) . ' ' . ($b['driver'] ?? '') . "\n";
    $reject = in_array($outcome, ['pet','last'], true);
    $delta = $reject ? 1 : 2;
    foreach (snapshots($observer) as $table => $records) {
        expect(count($records) === $before[$table] + $delta, "Unexpected $table delta");
    }
    if ($outcome !== 'independent') {
        expect($sync === 'lock wait', 'Expected lock wait not observed');
    }
    if ($reject) {
        $reason = $outcome === 'pet' ? 'This pet already' : 'No station is available';
        expect(str_starts_with($b['error'] ?? '', $reason), 'Wrong competing rejection');
        return;
    }
    expect(isset($b['id']) && $a['appt_id'] !== $b['id'], 'Two distinct bookings required');
    $pair = rows('SELECT r.resource_id,r.start_at,r.end_at,t.resource_type FROM resource_reservations r
        JOIN appointment_services s ON s.id=r.appointment_service_id
        JOIN service_resources t ON t.resource_id=r.resource_id
        WHERE s.appt_id IN (?,?) AND r.released_at IS NULL ORDER BY s.appt_id', [$a['appt_id'], $b['id']]);
    expect(count($pair) === 2, 'Missing live reservations');
    [$x, $y] = $pair;
    expect(match ($outcome) {
        'capacity' => $x['resource_id'] !== $y['resource_id'] && $x['resource_type'] === $y['resource_type'],
        'adjacent' => $x['resource_id'] === $y['resource_id'] && $x['end_at'] === $y['start_at'],
        'independent' => $x['resource_type'] !== $y['resource_type'],
    }, 'Wrong allocation under contention');
}

function integrity(): void
{
    global $pdo;
    $checks = [
        'appointment without owner/pet/services/history' => "SELECT COUNT(*) FROM appointments a
            LEFT JOIN pets p ON p.pet_id=a.pet_id AND p.owner_id=a.customer_id
            LEFT JOIN users u ON u.user_id=a.customer_id
            WHERE p.pet_id IS NULL OR u.user_id IS NULL
            OR NOT EXISTS (SELECT 1 FROM appointment_services s WHERE s.appt_id=a.appt_id)
            OR NOT EXISTS (SELECT 1 FROM appointment_status_history h WHERE h.appt_id=a.appt_id)",
        'orphan service or missing active reservation' => "SELECT COUNT(*) FROM appointment_services s
            LEFT JOIN appointments a ON a.appt_id=s.appt_id LEFT JOIN services t ON t.service_id=s.service_id
            WHERE a.appt_id IS NULL OR t.service_id IS NULL OR (s.status='Pending' AND
            (SELECT COUNT(*) FROM resource_reservations r WHERE r.appointment_service_id=s.id AND released_at IS NULL)<>1)",
        'orphan or mismatched reservation' => "SELECT COUNT(*) FROM resource_reservations r
            LEFT JOIN appointment_services s ON s.id=r.appointment_service_id
            LEFT JOIN service_resources t ON t.resource_id=r.resource_id
            WHERE s.id IS NULL OR t.resource_id IS NULL OR r.start_at<>s.start_at OR r.end_at<>s.end_at OR t.resource_type<>s.resource_type",
        'orphan history' => "SELECT COUNT(*) FROM appointment_status_history h
            LEFT JOIN appointments a ON a.appt_id=h.appt_id WHERE a.appt_id IS NULL",
        'resource overlaps' => "SELECT COUNT(*) FROM resource_reservations a JOIN resource_reservations b
            ON a.resource_id=b.resource_id AND a.reservation_id<b.reservation_id
            AND a.start_at<b.end_at AND a.end_at>b.start_at WHERE a.released_at IS NULL AND b.released_at IS NULL",
        'pet overlaps' => "SELECT COUNT(*) FROM appointments a JOIN appointments b
            ON a.pet_id=b.pet_id AND a.appt_id<b.appt_id AND a.start_at<b.end_at AND a.end_at>b.start_at
            WHERE a.status IN ('Pending','Confirmed','Checked in','In progress')
            AND b.status IN ('Pending','Confirmed','Checked in','In progress')",
    ];
    foreach ($checks as $label => $query) {
        $n = (int) $pdo->query($query)->fetchColumn();
        echo "  $label: $n\n";
        expect($n === 0, $label);
    }
}
