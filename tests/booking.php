<?php
/**
 * CLI: C:\xampp\php\php.exe tests\booking.php --run
 * Creates a fresh local pawcare_v2_test and keeps it. Never reuses or drops a DB.
 * --preflight performs the source and existence checks without creating anything.
 */
declare(strict_types=1);

require_once __DIR__ . '/appointment_test_support.php';
const SUITE_SCRIPT = __FILE__;

function bootstrapConnection(): PDO
{
    $c = require ROOT . '/config/db.local.php';
    $dsn = 'mysql:host=127.0.0.1;port=3306;charset=utf8mb4';
    $db = new PDO($dsn, $c['username'], $c['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
    expect($db->query('SELECT DATABASE() IS NULL')->fetchColumn() == 1, 'Unexpected default database');
    $exists = $db->query("SELECT COUNT(*) FROM information_schema.schemata
        WHERE LOWER(schema_name) = 'pawcare_v2_test'")->fetchColumn();
    expect((int) $exists === 0, 'pawcare_v2_test already exists. Stopped.');
    return $db;
}

// Only the reviewed LF-normalized versions are accepted. Re-review any new SQL
// before updating the digests. Quoted sample text contains embedded semicolons.
function importStatements(string $kind): array
{
    $reviewed = [
        'schema' => 'b646ed07fe01fbf081425ab6a82cc9cf67e7d31107665e30e8e3938a0cf9884a',
        'seed' => 'd4de3bdbdc83b65eb7d71abf0bd34392e6b45ca1188c29fa3a59c5aeeed868b9',
    ];
    $sql = str_replace("\r\n", "\n", file_get_contents(ROOT . "/database/{$kind}_v2.sql"));
    expect(hash('sha256', $sql) === $reviewed[$kind], "Review changed $kind before running");
    $sql = preg_replace('/^[ \t]*--.*$/m', '', $sql);
    $safe = [];
    foreach (preg_split('/;[ \t]*(?:\n|$)/', $sql) as $statement) {
        $statement = trim($statement);
        if (in_array($statement, [
            '', 'CREATE DATABASE IF NOT EXISTS pawcare_v2 CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            'USE pawcare_v2', "SET time_zone = '+07:00'", 'START TRANSACTION', 'COMMIT',
            'SELECT COUNT(*) AS total_users FROM pawcare_v2.users',
            'SELECT COUNT(*) AS total_appointments FROM pawcare_v2.appointments',
        ], true)) {
            continue;
        }
        $prefix = $kind === 'schema' ? 'CREATE TABLE' : 'INSERT INTO';
        $structure = preg_replace("/'[^']*'/", "''", $statement);
        $structure = preg_replace('/\b\d+\.\d+\b/', '0', $structure);
        expect(preg_match("/^$prefix [a-z_]+ \(/", $structure) === 1
            && !preg_match('~[.;#@\x60]|/\*|--|\b(USE|DATABASE|CALL|SELECT|OUTFILE|TRIGGER|EXECUTE)\b~i', $structure),
            "Unsafe $kind statement");
        $safe[] = $statement;
    }
    expect(count($safe) === ($kind === 'schema' ? 18 : 16), "Unexpected $kind statement count");
    return $safe;
}

function runCase(string $group, string $name, Closure $test): void
{
    global $pdo, $results, $diagnostic;
    guard($pdo);
    $diagnostic = '';
    try {
        $test();
        expect(!$pdo->inTransaction(), 'Transaction left open');
        $results[$group][0]++;
        echo "PASS $group $name\n";
    } catch (Throwable $e) {
        $results[$group][1]++;
        echo "FAIL $group $name: " . safeFailure($e) . " $diagnostic\n";
    } finally {
        TestStatement::$after = null;
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

function book(int $pet, array $services, string $slot, ?int $vet = null): array
{
    global $pdo;
    guard($pdo);
    return createBooking($pdo, $pet, $services, $slot, $vet, 'Booking integration test');
}

try {
    $mode = $argv[1] ?? '';
    expect($argc === 2 && in_array($mode, ['--preflight','--run','--worker'], true), 'Use --preflight or --run');
    if ($mode === '--worker') {
        $pdo = connection();
        loadEngine();
        worker();
        exit(0);
    }

    $server = bootstrapConnection();
    $schema = importStatements('schema');
    $seed = importStatements('seed');
    expect(function_exists('proc_open'), 'PHP process support required');
    $server->query('SELECT COUNT(*) FROM information_schema.innodb_lock_waits')->fetchColumn();
    loadEngine();
    echo "Preflight OK: test DB absent, 18 local CREATE TABLE and 16 local INSERT statements\n";
    if ($mode === '--preflight') {
        exit(0);
    }
    // No IF NOT EXISTS: abort even if another creator won the race after preflight.
    $server->exec('CREATE DATABASE pawcare_v2_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    unset($server);
    $pdo = connection();
    $observer = connection();
    $parent = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $key = 'pawcare_v2_test:' . bin2hex(random_bytes(16));
    expect(rows('SELECT GET_LOCK(?,0) AS acquired', [$key])[0]['acquired'] === 1, 'Cannot register run');
    foreach ($schema as $sql) {
        guard($pdo);
        $pdo->exec($sql);
    }
    guard($pdo);
    $pdo->beginTransaction();
    foreach ($seed as $sql) {
        guard($pdo);
        $pdo->exec($sql);
    }
    expect(count(rows('SHOW TABLES')) === 18 && count(rows('SELECT appt_id FROM appointments')) === 15
        && count(rows('SELECT schedule_id FROM vet_schedules')) === 198, 'Unexpected import counts');
    $pdo->commit();
    echo "Imported into pawcare_v2_test. REPEATABLE-READ.\n";

    // Use a future Monday after the last demo schedule. Tuesday has no vets.
    guard($pdo);
    $day = (new DateTimeImmutable(max(date('Y-m-d'), '2027-03-07')))->modify('next monday');
    $mon = $day->format('Y-m-d');
    $tue = $day->modify('+1 day')->format('Y-m-d');
    $sun = $day->modify('+6 days')->format('Y-m-d');
    foreach ([2,3,5] as $vet) {
        bookingQuery($pdo, 'INSERT INTO vet_schedules (vet_id,start_at,end_at) VALUES (?,?,?)',
            [$vet, "$mon 08:00:00", "$mon 17:00:00"]);
    }
    $pdo->exec("INSERT INTO pets (owner_id,name,species,is_active) VALUES (4,'Archived fixture','Dog',0)");
    $archived = (int) $pdo->lastInsertId();
    $pdo->exec("INSERT INTO services (name,category,price,duration_minutes,requires_vet,resource_type)
        VALUES ('Test wash','Bathing',12.35,25,0,'bathing')");
    $wash = (int) $pdo->lastInsertId();
    $results = array_fill_keys(['A','B','C','D'], [0,0]);

    foreach ([
        ['clinical, preferred vet', 1, [5,1], [1,5], '09:00', 3, 3],
        ['non-clinical', 2, [4,3], [3,4], '10:30', null, null],
        ['mixed, one vet', 3, [4,5,3,1], [1,5,3,4], '12:30', null, 2],
        ['busy preference fallback', 2, [1], [1], '09:15', 3, 2],
    ] as [$name,$pet,$ids,$order,$time,$pref,$allocated]) {
        runCase('A', $name, static function () use ($mon,$pet,$ids,$order,$time,$pref,$allocated) {
            $r = book($pet, $ids, "$mon $time", $pref);
            verifyBooking($r, $pet, $order, "$mon $time", $pref, $allocated);
        });
    }
    runCase('A', 'historical decimal and duration', static function () use ($pdo,$wash,$mon) {
        $r = book(1, [$wash], "$mon 16:30");
        verifyBooking($r, 1, [$wash], "$mon 16:30", null, null);
        bookingQuery($pdo, 'UPDATE services SET price=22.70,duration_minutes=40,is_active=0 WHERE service_id=?', [$wash]);
        expect(rows('SELECT unit_price,duration_minutes FROM appointment_services WHERE appt_id=?', [$r['appt_id']])
            === [['unit_price'=>'12.35','duration_minutes'=>25]], 'Snapshot drift');
    });

    guard($pdo);
    book(2, [3], "$tue 08:00");
    book(3, [3], "$tue 08:00");
    foreach ([
        ['foreign pet', 4, [3], "$mon 10:00", 'Select an active pet'],
        ['archived pet', $archived, [3], "$mon 10:00", 'Select an active pet'],
        ['invalid service', 1, [999999], "$mon 10:00", 'A selected service'],
        ['inactive service', 1, [$wash], "$mon 10:00", 'A selected service'],
        ['duplicate service', 1, [1,1], "$mon 10:00", 'Select each service'],
        ['past', 1, [3], '2001-01-01 10:00', 'Select a future'],
        ['off grid', 1, [3], "$mon 10:01", 'Select a future'],
        ['closed day', 1, [3], "$sun 09:00", 'The entire visit'],
        ['after closing', 1, [4], "$mon 16:15", 'The entire visit'],
        ['no station', 1, [3], "$tue 08:00", 'No station'],
        ['off duty', 1, [1], "$tue 11:00", 'No veterinarian'],
        ['same pet overlap', 1, [4], "$mon 09:15", 'This pet already'],
    ] as [$name,$pet,$ids,$slot,$message]) {
        runCase('B', $name, static function () use ($pet,$ids,$slot,$message,$observer) {
            $before = snapshots($observer);
            try {
                book($pet, $ids, $slot);
                throw new TestFailure('Invalid booking accepted');
            } catch (BookingUnavailable $e) {
                expect(str_starts_with($e->getMessage(), $message), 'Wrong rejection');
            }
            expect(snapshots($observer) === $before, 'Rejected request changed data');
        });
    }

    guard($pdo);
    book(2, [4], "$tue 10:00"); // Only one grooming station remains.
    foreach ([
        ['pet', [1,[3],"$tue 09:00"], [1,[4],"$tue 09:00"]],
        ['last', [1,[4],"$tue 10:00"], [3,[4],"$tue 10:00"]],
        ['capacity', [1,[3],"$tue 11:00"], [3,[3],"$tue 11:00"]],
        ['adjacent', [1,[4],"$tue 12:00"], [3,[4],"$tue 13:00"]],
        ['independent', [1,[3],"$tue 15:00"], [3,[4],"$tue 15:00"]],
    ] as [$outcome,$first,$second]) {
        runCase('C', $outcome, static fn() => race($first, $second, $outcome));
    }

    foreach (TABLES as $table) {
        runCase('D', "rollback after $table", static function () use ($pdo,$observer,$mon,$table) {
            $before = snapshots($observer);
            $injected = false;
            TestStatement::$after = static function (string $sql) use ($table,&$injected) {
                if (str_starts_with(trim($sql), "INSERT INTO $table")) {
                    $injected = true;
                    throw new RuntimeException('Controlled test failure');
                }
            };
            try {
                book(1, [1,3], "$mon 15:15");
                throw new TestFailure('Failure injection missed');
            } catch (BookingUnavailable $e) {
                expect($injected && !$pdo->inTransaction(), 'Did not roll back injected failure');
            }
            expect(snapshots($observer) === $before && snapshots($pdo) === $before, 'Partial records survived');
        });
    }
    runCase('D', 'referential and interval integrity', integrity(...));
    $failed = 0;
    foreach ($results as $group => [$passed,$errors]) {
        echo "$group $passed passed, $errors failed\n";
        $failed += $errors;
    }
    exit($failed ? 1 : 0);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'STOP ' . safeFailure($e) . PHP_EOL);
    exit(1);
}
