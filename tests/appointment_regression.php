<?php
/**
 * C:\xampp\php\php.exe tests\appointment_regression.php --run
 * Existing local pawcare_v2_test only. Needs the demo admin (1), customers (4, 6),
 * two eligible vets, clinical and bathing services, proc_open and InnoDB wait visibility.
 * Run on an idle test database. Any unexplained data change blocks cleanup.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/appointment_test_support.php';
const SUITE_SCRIPT = __FILE__;
const RUN_LOCK = 'pawcare_v2_test:appointment_regression';
// Allowlist in deletion order. Never infer ownership from a range of IDs.
const FIXTURES = [
    'resource_reservations' => 'reservation_id',
    'appointment_status_history' => 'history_id',
    'appointment_services' => 'id',
    'appointments' => 'appt_id',
    'pets' => 'pet_id',
    'vet_schedules' => 'schedule_id',
];

function marker(): string
{
    global $key;
    return 'appointment-test-' . substr(hash('sha256', $key), 0, 24);
}

function passed(string $label, bool $ok = true): void
{
    global $count, $pdo;
    expect($ok && !$pdo->inTransaction(), $label);
    ++$count;
    echo "PASS $label\n";
}

// Fingerprint each existing row, including unrelated tables, without logging its contents.
function databaseState(PDO $db): array
{
    guard($db);
    $keys = $db->query("SELECT c.table_name, c.column_name FROM information_schema.columns c
        JOIN information_schema.tables t USING (table_schema,table_name)
        WHERE c.table_schema=DATABASE() AND c.column_key='PRI' AND t.engine='InnoDB'
        ORDER BY c.table_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    expect(count($keys) === 18 && !array_diff_assoc(FIXTURES, $keys), 'Unexpected v2 tables or keys');
    $state = [];
    foreach ($keys as $table => $pk) {
        expect(preg_match('/^[a-z_]+$/D', $table) && preg_match('/^[a-z_]+$/D', $pk), 'Unknown identifier');
        $state[$table] = [];
        foreach ($db->query("SELECT * FROM $table ORDER BY $pk") as $row) {
            $state[$table][$row[$pk]] = hash('sha256', serialize($row));
        }
    }
    return $state;
}

// The driver reports the new ID immediately after each real, single-row insert.
// The two competing workers must both lose. An unexpected worker commit is
// untracked and will prevent deletion, just like any other external write.
function recordInsert(string $table, int $affected): void
{
    global $pdo, $made, $baseline;
    $id = (int) $pdo->lastInsertId();
    expect(isset(FIXTURES[$table]) && $affected === 1 && $id > 0
        && !isset($baseline[$table][$id]) && !isset($made[$table][$id]), 'Unidentified insert');
    $made[$table][$id] = true;
}

function cleanup(PDO $db): void
{
    global $baseline, $made, $shifts;
    guard($db);
    $db->beginTransaction();
    try {
        // Lock parents first. Verify every recorded key and its chain back to this run.
        foreach (array_reverse(FIXTURES, true) as $table => $pk) {
            foreach ($made[$table] ?? [] as $id => $_) {
                $row = bookingQuery($db, "SELECT * FROM $table WHERE $pk=? FOR UPDATE", [$id])->fetch();
                expect($row && match ($table) {
                    'pets' => $row['owner_id'] === 4 && $row['notes'] === marker(),
                    'appointments' => $row['customer_id'] === 4 && $row['customer_notes'] === marker()
                        && isset($made['pets'][$row['pet_id']]),
                    'appointment_services', 'appointment_status_history' => isset($made['appointments'][$row['appt_id']]),
                    'resource_reservations' => isset($made['appointment_services'][$row['appointment_service_id']]),
                    'vet_schedules' => [$row['vet_id'], $row['start_at'], $row['end_at']] === ($shifts[$id] ?? null),
                }, "Cannot verify $table #$id");
            }
        }
        $rest = databaseState($db);
        foreach ($made as $table => $ids) {
            $rest[$table] = array_diff_key($rest[$table], $ids);
        }
        expect($rest === $baseline, 'Unexplained database changes');
        foreach (FIXTURES as $table => $pk) {
            foreach ($made[$table] ?? [] as $id => $_) {
                $delete = bookingQuery($db, "DELETE FROM $table WHERE $pk=?", [$id]);
                expect($delete->rowCount() === 1, "Unexpected delete count for $table #$id");
            }
        }
        expect(databaseState($db) === $baseline, 'Cleanup did not restore the baseline');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function reportRetained(): void
{
    global $made, $observer;
    $ids = array_map('array_keys', $made);
    try {
        guard($observer);
        $ids['marked_appointments'] = bookingQuery($observer,
            'SELECT appt_id FROM appointments WHERE customer_notes=?', [marker()])->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable) {
        // The recorded IDs and unique marker are still available if the connection was lost.
    }
    fwrite(STDERR, 'Cleanup unconfirmed. Inspect ' . marker() . ' ' . json_encode($ids) . PHP_EOL);
}

function asUser(int $id): void
{
    $_SESSION = ['user_id' => $id, 'role' => $id === 1 ? 'admin' : 'customer'];
    $_POST = ['csrf_token' => csrfToken()];
}

function book(int $pet, array $services, string $slot, ?int $vet = null): array
{
    global $pdo;
    guard($pdo);
    expect((bool) rows('SELECT pet_id FROM pets WHERE pet_id=? AND owner_id=4 AND notes=?', [$pet, marker()]),
        'Booking requires a pet from this run');
    return createBooking($pdo, $pet, $services, $slot, $vet, marker());
}

function visitState(int $id): array
{
    global $pdo;
    $visit = adminAppointmentList($pdo)[$id];
    return adminAssignmentState($visit['vet_id'], $visit['services']);
}

function changeVisit(int $id, string $from, string $to, ?int $vet = null, ?array $state = null): void
{
    global $pdo, $made;
    guard($pdo);
    expect(isset($made['appointments'][$id]), 'Untracked administrator target');
    asUser(1);
    updateAdminAppointment($pdo, $id, $from, $to, $vet, $state);
}

function cancelVisit(int $id, int $owner = 4): void
{
    global $pdo, $made;
    guard($pdo);
    expect(isset($made['appointments'][$id]), 'Untracked cancellation target');
    asUser($owner);
    cancelCustomerAppointment($pdo, $id);
}

function history(int $id): array
{
    return array_column(rows('SELECT new_status FROM appointment_status_history WHERE appt_id=? ORDER BY history_id',
        [$id]), 'new_status');
}

// Check both the writing connection and an independent observer after each rejection.
function reject(string $label, string $message, Closure $attempt): void
{
    global $pdo, $observer, $made;
    guard($pdo);
    $before = snapshots($observer);
    $prior = $made;
    try {
        $attempt();
        throw new TestFailure("$label accepted");
    } catch (BookingUnavailable $e) {
        expect(!$pdo->inTransaction() && snapshots($pdo) === $before && snapshots($observer) === $before,
            "$label left changes");
        $made = $prior; // Discard IDs seen only inside the verified rollback.
        passed($label, str_starts_with($e->getMessage(), $message));
    } finally {
        TestStatement::$after = null;
    }
}

function injectFailure(string $table, Closure $attempt): void
{
    $hit = false;
    TestStatement::$after = static function (string $sql) use ($table, &$hit) {
        if (str_starts_with(trim($sql), "INSERT INTO $table")) {
            $hit = true;
            throw new RuntimeException('Controlled rollback');
        }
    };
    reject("rollback after $table insert", 'Could not save', $attempt);
    expect($hit, 'Failure injection missed');
}

// Find three disjoint grid-aligned intervals for the workflow and the two races.
// Prefer real shifts. After demo schedules expire, use two tracked, non-overlapping
// shifts only in a completely unused window, without editing any existing shifts.
function findWindow(int $mixed, int $petRace, int $stationRace): array
{
    global $pdo, $shifts;
    guard($pdo);
    $hours = array_column(rows('SELECT * FROM clinic_settings WHERE is_open=1'), null, 'weekday');
    $eligible = "SELECT u.user_id FROM users u JOIN service_resources t ON t.vet_id=u.user_id
        WHERE u.role='vet' AND u.status='active' AND t.resource_type='vet' AND t.is_active=1";
    $round = static fn(int $minutes) => (int) (ceil($minutes / 15) * 15);
    $day = new DateTimeImmutable('tomorrow');
    $fallback = null;
    for ($d = 0; $d < 90; ++$d, $day = $day->modify('+1 day')) {
        $h = $hours[$day->format('N')] ?? null;
        if (!$h) {
            continue;
        }
        $open = $day->modify($h['opens_at']);
        $close = $day->modify($h['closes_at']);
        $first = (int) ceil(($open->getTimestamp() - $day->getTimestamp()) / 900) * 15;
        for ($start = $day->modify("+$first minutes"); ; $start = $start->modify('+15 minutes')) {
            $second = $start->modify('+' . $round($mixed) . ' minutes');
            $third = $second->modify('+' . $round($petRace) . ' minutes');
            $end = $third->modify("+$stationRace minutes");
            if ($end > $close) {
                break;
            }
            $from = $start->format('Y-m-d H:i:s');
            $to = $end->format('Y-m-d H:i:s');
            if (rows('SELECT 1 FROM appointments WHERE start_at < ? AND end_at > ? LIMIT 1', [$to, $from])
                || rows('SELECT 1 FROM resource_reservations WHERE start_at < ? AND end_at > ? LIMIT 1', [$to, $from])) {
                continue;
            }
            $slots = array_map(fn($t) => $t->format('Y-m-d H:i'), [$start, $second, $third]);
            $vets = rows("$eligible AND EXISTS (SELECT 1 FROM vet_schedules v
                WHERE v.vet_id=u.user_id AND v.start_at<=? AND v.end_at>=?) ORDER BY u.user_id LIMIT 2", [$from, $to]);
            if (count($vets) === 2) {
                return [$slots, array_column($vets, 'user_id')];
            }
            if (!$fallback) {
                $free = rows("$eligible AND NOT EXISTS (SELECT 1 FROM vet_schedules v
                    WHERE v.vet_id=u.user_id AND v.start_at<? AND v.end_at>?) ORDER BY u.user_id LIMIT 2", [$to, $from]);
                if (count($free) === 2) {
                    $fallback = [$slots, array_column($free, 'user_id'), $from, $to];
                }
            }
            // Skip the remaining quarter-hours once all demo shifts have expired.
            if ($fallback && !rows('SELECT 1 FROM vet_schedules WHERE end_at>=? LIMIT 1', [$to])) {
                break 2;
            }
        }
    }
    expect($fallback !== null, 'No unused open interval with two eligible veterinarians');
    [$slots, $vets, $from, $to] = $fallback;
    foreach ($vets as $vet) {
        bookingQuery($pdo, 'INSERT INTO vet_schedules (vet_id,start_at,end_at) VALUES (?,?,?)', [$vet, $from, $to]);
        $shifts[(int) $pdo->lastInsertId()] = [$vet, $from, $to];
    }
    return [$slots, $vets];
}

function fixtures(): array
{
    global $pdo;
    guard($pdo);
    expect(count(rows("SELECT user_id FROM users WHERE status='active'
        AND ((user_id=1 AND role='admin') OR (user_id IN (4,6) AND role='customer'))")) === 3, 'Missing demo actors');
    $clinical = rows('SELECT service_id,duration_minutes FROM services
        WHERE is_active=1 AND requires_vet=1 ORDER BY service_id LIMIT 2');
    $bath = rows("SELECT service_id,duration_minutes FROM services
        WHERE is_active=1 AND resource_type='bathing' ORDER BY service_id LIMIT 1");
    $capacity = count(rows("SELECT resource_id FROM service_resources WHERE resource_type='bathing' AND is_active=1"));
    expect(count($clinical) === 2 && $bath && $capacity > 0, 'Missing services or capacity');
    $duration = $bath[0]['duration_minutes'];
    [$slots, $vets] = findWindow(array_sum(array_column($clinical, 'duration_minutes')) + $duration,
        max($clinical[0]['duration_minutes'], $duration), $duration);
    $pets = [];
    for ($i = 0; $i <= $capacity; ++$i) {
        bookingQuery($pdo, "INSERT INTO pets (owner_id,name,species,notes) VALUES (4,?,'Dog',?)",
            [marker() . "-$i", marker()]);
        $pets[] = (int) $pdo->lastInsertId();
    }
    echo 'Slots ' . implode(', ', $slots) . ' / pets ' . implode(',', $pets) . PHP_EOL;
    return [$pets, [...array_column($clinical, 'service_id'), $bath[0]['service_id']], $slots, $vets];
}

function workflow(array $pets, array $order, string $slot, array $vets): void
{
    global $pdo;
    [$pet] = $pets;
    [$first, $other] = $vets;
    $ids = array_reverse($order);
    asUser(6);
    reject('foreign pet', 'Select an active pet', fn() => book($pet, $ids, $slot));
    asUser(4);
    foreach (TABLES as $table) {
        injectFailure($table, fn() => book($pet, $ids, $slot, $first));
    }

    $result = book($pet, $ids, $slot, $first);
    $id = $result['appt_id'];
    verifyBooking($result, $pet, $order, $slot, $first, $first);
    passed('sequential mixed booking, snapshots, provisional veterinarian and initial history');
    $mine = customerAppointments($pdo)[$id] ?? null;
    asUser(6);
    passed('customer listing isolation', $mine && count($mine['services']) === 3 && !isset(customerAppointments($pdo)[$id]));
    reject('foreign cancellation', 'This appointment is no longer', fn() => cancelVisit($id, 6));
    reject('skip confirmation', 'This action is unavailable', fn() => changeVisit($id, 'Pending', 'Checked in'));

    asUser(1);
    $pending = visitState($id);
    passed('null assignment and two active clinical IDs', $pending['vet_id'] === 'null'
        && count(json_decode($pending['reservations'], true, 4, JSON_THROW_ON_ERROR)) === 2);
    changeVisit($id, 'Pending', 'Confirmed', $first, $pending);
    $original = visitState($id);
    passed('clinical confirmation', $original['vet_id'] === (string) $first && history($id) === ['Pending', 'Confirmed']);
    reject('early no-show', 'A no-show can only', fn() => changeVisit($id, 'Confirmed', 'No-show'));
    reject('missing expected state', ADMIN_STALE_VISIT, fn() => changeVisit($id, 'Confirmed', 'reassign', $other));
    injectFailure('resource_reservations', fn() => changeVisit($id, 'Confirmed', 'reassign', $other, $original));
    changeVisit($id, 'Confirmed', 'reassign', $other, $original);
    $changed = visitState($id);
    $reserved = rows("SELECT t.vet_id FROM appointment_services s JOIN resource_reservations r ON r.active_service_id=s.id
        JOIN service_resources t ON t.resource_id=r.resource_id WHERE s.appt_id=? AND s.requires_vet=1", [$id]);
    passed('both clinical reservations moved', $changed['vet_id'] === (string) $other
        && array_column($reserved, 'vet_id') === [$other, $other]);
    $staleVet = ['vet_id' => $original['vet_id']] + $changed;
    reject('stale assignment only', ADMIN_STALE_VISIT, fn() => changeVisit($id, 'Confirmed', 'reassign', $first, $staleVet));
    changeVisit($id, 'Confirmed', 'reassign', $first, $changed);
    $back = visitState($id);
    passed('return to original vet preserves history', $back['vet_id'] === $original['vet_id']
        && $back['reservations'] !== $original['reservations'] && history($id) === ['Pending', 'Confirmed']
        && count(rows('SELECT r.reservation_id FROM resource_reservations r JOIN appointment_services s
            ON s.id=r.appointment_service_id WHERE s.appt_id=? AND r.released_at IS NOT NULL', [$id])) === 4);
    reject('stale reservations after return', ADMIN_STALE_VISIT,
        fn() => changeVisit($id, 'Confirmed', 'reassign', $other, $original));

    $from = $result['start_at'];
    $to = $result['services'][1]['end_at'];
    expect(!isVetFree($pdo, $first, $from, $to), 'Expected occupied clinical interval');
    cancelVisit($id);
    passed('customer cancellation releases all reservations and restores availability',
        history($id) === ['Pending', 'Confirmed', 'Cancelled'] && isVetFree($pdo, $first, $from, $to)
        && !rows("SELECT s.id FROM appointment_services s LEFT JOIN resource_reservations r ON r.active_service_id=s.id
            WHERE s.appt_id=? AND (s.status<>'Cancelled' OR r.reservation_id IS NOT NULL)", [$id]));
    reject('repeated cancellation', 'This appointment is no longer', fn() => cancelVisit($id));
    reject('reopen terminal appointment', 'This action is unavailable', fn() => changeVisit($id, 'Cancelled', 'Checked in'));

    asUser(4);
    $next = book($pet, $ids, $slot, $first);
    verifyBooking($next, $pet, $order, $slot, $first, $first);
    $id = $next['appt_id'];
    asUser(1);
    changeVisit($id, 'Pending', 'Confirmed', $first, visitState($id));
    changeVisit($id, 'Confirmed', 'Checked in');
    reject('cancel after check-in', 'This appointment is no longer', fn() => cancelVisit($id));
    changeVisit($id, 'Checked in', 'In progress');
    passed('rebook released slot and progress through check-in', history($id) === ['Pending', 'Confirmed', 'Checked in', 'In progress']);
    reject('premature completion', 'All services must be completed', fn() => changeVisit($id, 'In progress', 'Completed'));
}

function concurrency(array $pets, array $order, string $same, string $last): void
{
    global $pdo, $made;
    asUser(4);
    $wash = [$order[2]];
    race([$pets[0], $wash, $same], [$pets[0], [$order[0]], $same], 'pet');
    passed('same pet, different resources, one winner');
    $id = array_key_last($made['appointments']);
    changeVisit($id, 'Pending', 'Confirmed');
    changeVisit($id, 'Confirmed', 'Checked in');
    changeVisit($id, 'Checked in', 'In progress');
    // Simulate resolved non-clinical work on the first winner's sole fixture service.
    $service = array_key_last($made['appointment_services']);
    $done = bookingQuery($pdo, "UPDATE appointment_services SET status='Completed',completed_by=1,completed_at=NOW()
        WHERE id=? AND appt_id=? AND requires_vet=0 AND status='Pending'", [$service, $id]);
    expect($done->rowCount() === 1, 'Fixture service not resolved');
    changeVisit($id, 'In progress', 'Completed');
    passed('resolved non-clinical completion', history($id) === ['Pending','Confirmed','Checked in','In progress','Completed']
        && !rows('SELECT 1 FROM resource_reservations WHERE active_service_id=?', [$service]));

    asUser(4);
    foreach (array_slice($pets, 2) as $filler) {
        book($filler, $wash, $last);
    }
    race([$pets[0], $wash, $last], [$pets[1], $wash, $last], 'last');
    passed('different pets competing for the last station');
    $id = array_key_last($made['appointments']);
    changeVisit($id, 'Pending', 'Cancelled');
    passed('administrator cancellation', history($id) === ['Pending', 'Cancelled']);
}

$count = 0;
$made = $shifts = [];
$failed = false;
try {
    expect($argc === 2 && in_array($argv[1], ['--run', '--worker'], true),
        'Use --run on the existing local pawcare_v2_test only');
    $pdo = connection();
    guard($pdo);
    loadEngine(true);
    if ($argv[1] === '--worker') {
        worker();
        exit(0);
    }

    $observer = connection();
    expect(function_exists('proc_open'), 'PHP process support required');
    $observer->query('SELECT COUNT(*) FROM information_schema.innodb_lock_waits')->fetchColumn();
    expect($pdo->query('SELECT @@foreign_key_checks')->fetchColumn() === 1
        && !rows('SELECT 1 FROM information_schema.triggers WHERE trigger_schema=DATABASE() LIMIT 1'),
        'Expected foreign key enforcement and no triggers');
    $parent = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $key = TEST_DB . ':' . bin2hex(random_bytes(16));
    foreach ([RUN_LOCK, $key] as $lock) {
        expect(rows('SELECT GET_LOCK(?,0) AS acquired', [$lock])[0]['acquired'] === 1, 'Suite already active');
    }
    echo 'pawcare_v2_test / ' . marker() . PHP_EOL;
    $baseline = databaseState($observer);
    integrity();
    passed('baseline integrity');
    TestStatement::$inserted = recordInsert(...);
    [$pets, $order, $slots, $vets] = fixtures();
    workflow($pets, $order, $slots[0], $vets);
    concurrency($pets, $order, $slots[1], $slots[2]);
    guard($pdo);
    integrity();
    passed('integrity with live fixtures');
} catch (Throwable $e) {
    $failed = true;
    fwrite(STDERR, 'STOP ' . safeFailure($e) . PHP_EOL);
} finally {
    TestStatement::$after = TestStatement::$inserted = null;
    if (isset($baseline)) {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            cleanup($observer);
            echo 'Removed ' . json_encode(array_map('count', $made)) . PHP_EOL;
            expect(databaseState($pdo) === $baseline, 'Post-commit difference');
            integrity();
            passed('cleanup and 18-table baseline match');
        } catch (Throwable $e) {
            $failed = true;
            fwrite(STDERR, 'STOP ' . safeFailure($e) . PHP_EOL);
            reportRetained();
        }
    }
}
echo "$count passed, " . (int) $failed . " failed (fail fast)\n";
exit($failed ? 1 : 0);
