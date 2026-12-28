<?php
/**
 * C:\xampp\php\php.exe tests\appointment_regression.php --run
 * --run targets only pawcare_v2_test. --rehearsal targets only pawcare_v2_cl08_rehearsal.
 * Needs the demo admin (1), customers (4, 6),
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
const RUN_LOCK = TEST_DB . ':appointment_regression';
// Allowlist in deletion order. Never infer ownership from a range of IDs.
const FIXTURES = [
    'resource_reservations' => 'reservation_id',
    'vaccinations' => 'vaccination_id',
    'medical_records' => 'record_id',
    'appointment_status_history' => 'history_id',
    'appointment_services' => 'id',
    'appointments' => 'appt_id',
    'services' => 'service_id',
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
// A successful booking worker returns its own recorded IDs for the same checks.
// Untracked commits prevent deletion, just like any other external write.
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
                    'services' => REHEARSAL_TEST && $row['description'] === marker(),
                    'vaccinations' => REHEARSAL_TEST && isset($made['medical_records'][$row['record_id']])
                        && isset($made['appointment_services'][$row['appointment_service_id']])
                        && $row['vaccine_name'] === marker(),
                    'pets' => $row['owner_id'] === 4 && $row['notes'] === marker(),
                    'appointments' => $row['customer_id'] === 4 && $row['customer_notes'] === marker()
                        && isset($made['pets'][$row['pet_id']]),
                    'appointment_services', 'appointment_status_history', 'medical_records'
                        => isset($made['appointments'][$row['appt_id']]),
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
    $role = rows("SELECT role FROM users WHERE user_id=? AND status='active'", [$id])[0]['role'] ?? null;
    expect($role !== null, 'Missing active test actor');
    $_SESSION = ['user_id' => $id, 'role' => $role];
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

function closeVisit(int $id, string $reason, string $expected = 'In progress'): void
{
    global $pdo;
    guard($pdo);
    expect((bool) rows('SELECT appt_id FROM appointments WHERE appt_id=? AND customer_notes=? AND customer_id=4',
        [$id, marker()]), 'Untracked closure target');
    updateAdminAppointment($pdo, $id, $expected, 'Cancelled', null, closureReason: $reason);
}

function regressionWorker(array $args): array
{
    global $made;
    if (REHEARSAL_TEST && isset($args['finalize'])) {
        return competeForDraft($args);
    }
    if (isset($args['close'])) {
        asUser($args['actor']);
        closeVisit($args['close'], 'All requested services were declined');
        return ['closed' => true];
    }
    if (isset($args['rebook'])) {
        TestStatement::$inserted = recordInsert(...);
        $result = book(...$args['rebook']);
        return ['booking' => $result, 'made' => $made];
    }
    return ['id' => book(...$args)['appt_id']];
}

// requireRole terminates unauthorized requests, so exercise it in a separate process.
function rejectCustomerClosure(int $id): void
{
    global $observer, $key, $parent;
    $before = snapshots($observer);
    [$process, $pipes] = startTestWorker();
    try {
        fwrite($pipes[0], json_encode([$key, $parent, ['close' => $id, 'actor' => 4]], JSON_THROW_ON_ERROR) . "\n");
        fclose($pipes[0]);
        $response = stream_get_contents($pipes[1]);
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $exit = proc_close($process);
    }
    passed('administrator guard rejects customer closure', $exit === 0 && str_contains($response, '403 Access Denied')
        && snapshots($observer) === $before);
}

// Check both the writing connection and an independent observer after each rejection.
function reject(string $label, string $message, Closure $attempt): void
{
    global $pdo, $observer, $made;
    guard($pdo);
    $before = databaseState($observer);
    $prior = $made;
    try {
        $attempt();
        throw new TestFailure("$label accepted");
    } catch (BookingUnavailable $e) {
        expect(!$pdo->inTransaction() && databaseState($pdo) === $before && databaseState($observer) === $before,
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
    $clinicalItem = rows('SELECT id FROM appointment_services WHERE appt_id=? AND requires_vet=1 ORDER BY id', [$id])[0]['id'];
    $bathItem = rows('SELECT id FROM appointment_services WHERE appt_id=? AND requires_vet=0', [$id])[0]['id'];
    asUser($first);
    reject('CL01 execution before visit start', 'Services can only', fn() =>
        updateAppointmentService($pdo, $id, $clinicalItem, 'Pending', 'In progress'));
    changeVisit($id, 'Checked in', 'In progress');
    passed('rebook released slot and progress through check-in', history($id) === ['Pending', 'Confirmed', 'Checked in', 'In progress']);
    reject('premature completion', 'All services must be completed', fn() => changeVisit($id, 'In progress', 'Completed'));
    foreach ([[1,$clinicalItem],[$other,$clinicalItem],[$first,$bathItem],[4,$bathItem]] as [$actor,$itemId]) {
        asUser($actor);
        foreach (['In progress','Cancelled'] as $target) {
            reject("CL02/03 denied $target by actor $actor", 'You cannot update', fn() =>
                updateAppointmentService($pdo, $id, $itemId, 'Pending', $target, 'Declined by owner'));
        }
    }
    asUser($first);
    reject('CL01 skipped transition', 'Invalid service transition', fn() =>
        updateAppointmentService($pdo, $id, $clinicalItem, 'Pending', 'Completed'));
    reject('CL04 missing service reason', 'Enter a reason', fn() =>
        updateAppointmentService($pdo, $id, $clinicalItem, 'Pending', 'Cancelled', '...'));

    $items = rows('SELECT id, requires_vet FROM appointment_services WHERE appt_id=?', [$id]);
    foreach ($items as $item) {
        if ($item['requires_vet']) {
            asUser($first);
            updateAppointmentService($pdo, $id, $item['id'], 'Pending', 'Cancelled', 'Owner declined clinical work');
        } else {
            asUser(1);
            updateAppointmentService($pdo, $id, $item['id'], 'Pending', 'In progress');
            reject('CL05 stale service state', 'The service changed', fn() =>
                updateAppointmentService($pdo, $id, $item['id'], 'Pending', 'Cancelled', 'Old submission'));
            updateAppointmentService($pdo, $id, $item['id'], 'In progress', 'Completed');
            reject('CL01 terminal service', 'Invalid service transition', fn() =>
                updateAppointmentService($pdo, $id, $item['id'], 'Completed', 'Cancelled', 'Invalid request'));
            passed('CL05 completion attribution, timestamp and active reservation', (bool) rows(
                "SELECT 1 FROM appointment_services s JOIN resource_reservations r ON r.active_service_id=s.id
                 WHERE s.id=? AND s.completed_by=1 AND s.completed_at IS NOT NULL", [$item['id']]));
        }
    }
    asUser(1);
    reject('mixed completed and cancelled work blocks closure', 'Closure requires',
        fn() => closeVisit($id, 'Owner requested cancellation'));
    changeVisit($id, 'In progress', 'Completed');
    passed('ordinary completion still accepts resolved mixed work', history($id)[4] === 'Completed');
}

function exceptionalClosure(int $pet, array $order, string $slot, array $vets): void
{
    global $pdo;
    guard($pdo);
    [$original, $assigned] = $vets;
    asUser(4);
    $plan = book($pet, $order, $slot, $original);
    $id = $plan['appt_id'];
    asUser(1);
    // Reassign before check-in so this visit has both historical and live reservations.
    changeVisit($id, 'Pending', 'Confirmed', $original, visitState($id));
    changeVisit($id, 'Confirmed', 'reassign', $assigned, visitState($id));
    changeVisit($id, 'Confirmed', 'Checked in');
    $reason = 'Customer declined all remaining care';
    reject('no exceptional closure at check-in', 'Closure requires', fn() => closeVisit($id, $reason, 'Checked in'));
    changeVisit($id, 'Checked in', 'In progress');
    $itemsSql = 'SELECT * FROM appointment_services WHERE appt_id=? ORDER BY start_at';
    $items = rows($itemsSql, [$id]);
    $recordSql = 'SELECT * FROM medical_records WHERE appt_id=?';
    bookingQuery($pdo, "INSERT INTO medical_records (appt_id,vet_id,exam_date,diagnosis,treatment)
        VALUES (?,?,CURRENT_DATE,'Fixture draft','No treatment given')", [$id, $assigned]);
    $draft = rows($recordSql, [$id]);
    asUser($assigned);
    foreach (array_slice($items, 0, 2) as $item) {
        updateAppointmentService($pdo, $id, $item['id'], 'Pending', 'Cancelled', 'Owner declined ' . $item['service_name']);
    }
    asUser(1);
    $last = $items[2]['id'];
    reject('pending service blocks closure', 'Closure requires', fn() => closeVisit($id, $reason));
    updateAppointmentService($pdo, $id, $last, 'Pending', 'In progress');
    reject('in-progress service blocks closure', 'Closure requires', fn() => closeVisit($id, $reason));
    [, $reply, $sync] = contend(
        fn() => updateAppointmentService($pdo, $id, $last, 'In progress', 'Cancelled', 'Bath declined'),
        ['close' => $id, 'actor' => 1], 'UPDATE appointment_services');
    passed('closure waits for concurrent service change and rejects stale discovery',
        $sync === 'lock wait' && ($reply['error'] ?? '') === ADMIN_STALE_VISIT
        && history($id) === ['Pending','Confirmed','Checked in','In progress']);
    $cancelled = rows($itemsSql, [$id]);
    expect(allServicesCancelled(array_column($cancelled, 'status')), 'Expected all fixture services cancelled');
    rejectCustomerClosure($id);
    reject('owner cannot cancel after all service cancellations', 'This appointment is no longer', fn() => cancelVisit($id));
    reject('ordinary post-check-in cancellation blocked', 'This action is unavailable',
        fn() => changeVisit($id, 'In progress', 'Cancelled'));
    reject('all-cancelled completion blocked', 'All services were cancelled', fn() => changeVisit($id, 'In progress', 'Completed'));
    reject('stale expected appointment status', ADMIN_STALE_VISIT, fn() => closeVisit($id, $reason, 'Confirmed'));
    foreach (['  ', '!!!', "bad\0input", "\xffreason", str_repeat('x', 65536)] as $n => $bad) {
        reject("invalid closure reason $n", 'Enter a reason', fn() => closeVisit($id, $bad));
    }
    $reservationSql = 'SELECT r.* FROM resource_reservations r JOIN appointment_services s
        ON r.appointment_service_id=s.id WHERE s.appt_id=? ORDER BY r.reservation_id';
    $before = rows($reservationSql, [$id]);
    $from = $items[0]['start_at'];
    $until = $items[1]['end_at'];
    expect(count($before) === 5 && !isVetFree($pdo, $assigned, $from, $until), 'Missing held capacity');
    injectFailure('appointment_status_history', fn() => closeVisit($id, $reason));
    closeVisit($id, "  $reason  ");
    $after = rows($reservationSql, [$id]);
    foreach ($before as $index => $row) {
        if ($row['released_at'] === null) {
            expect($after[$index]['released_at'] !== null, 'Reservation still active');
            $row['released_at'] = $after[$index]['released_at'];
            $row['active_service_id'] = null;
        }
        expect($after[$index] === $row, 'Reservation history changed');
    }
    passed('CL07 releases only active reservations and restores availability',
        count($before) === count($after) && isVetFree($pdo, $assigned, $from, $until));
    passed('closure preserves service reasons, snapshots and clinical draft',
        rows($itemsSql, [$id]) === $cancelled && rows($recordSql, [$id]) === $draft);
    passed('cancelled visit, administrator history and no invoice',
        rows('SELECT status FROM appointments WHERE appt_id=?', [$id])[0]['status'] === 'Cancelled'
        && rows("SELECT old_status,changed_by,reason FROM appointment_status_history
            WHERE appt_id=? AND new_status='Cancelled'", [$id])
            === [['old_status' => 'In progress', 'changed_by' => 1, 'reason' => $reason]]
        && !rows('SELECT 1 FROM invoices WHERE appt_id=?', [$id]));
    reject('repeated exceptional closure', ADMIN_STALE_VISIT, fn() => closeVisit($id, $reason));
}

function concurrency(array $pets, array $order, string $same, string $last): void
{
    global $pdo, $made, $baseline;
    asUser(4);
    $wash = [$order[2]];
    race([$pets[0], $wash, $same], [$pets[0], [$order[0]], $same], 'pet');
    passed('same pet, different resources, one winner');
    $id = array_key_last($made['appointments']);
    changeVisit($id, 'Pending', 'Confirmed');
    changeVisit($id, 'Confirmed', 'Checked in');
    changeVisit($id, 'Checked in', 'In progress');
    $service = array_key_last($made['appointment_services']);
    updateAppointmentService($pdo, $id, $service, 'Pending', 'In progress');
    updateAppointmentService($pdo, $id, $service, 'In progress', 'Completed');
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

    // The fillers still occupy all other stations. A second customer request
    // must wait for the closure to commit before taking the final station.
    asUser(4);
    $held = book($pets[0], $wash, $last);
    $id = $held['appt_id'];
    changeVisit($id, 'Pending', 'Confirmed');
    changeVisit($id, 'Confirmed', 'Checked in');
    changeVisit($id, 'Checked in', 'In progress');
    $service = array_key_last($made['appointment_services']);
    updateAppointmentService($pdo, $id, $service, 'Pending', 'Cancelled', 'Bath declined');
    [, $reply, $sync] = contend(fn() => closeVisit($id, 'Owner declined the visit'),
        ['rebook' => [$pets[1], $wash, $last]]);
    expect(isset($reply['booking']['appt_id'], $reply['made']), 'Waiting booking failed');
    // Accept only the worker's own four driver-reported keys. Cleanup verifies
    // all foreign keys, run markers and the full pre-run baseline again.
    expect(array_keys($reply['made']) === TABLES, 'Unexpected worker tables');
    foreach ($reply['made'] as $table => $ids) {
        expect(count($ids) === 1 && !array_intersect_key($ids, $made[$table] + $baseline[$table]), 'Unexpected worker IDs');
        $made[$table] += $ids;
    }
    $new = $reply['booking']['appt_id'];
    verifyBooking($reply['booking'], $pets[1], $wash, $last, null, null);
    passed('waiting booking obtains the station released by CL07', $sync === 'lock wait'
        && rows('SELECT r.resource_id FROM resource_reservations r JOIN appointment_services s
            ON r.active_service_id=s.id WHERE s.appt_id=?', [$new])[0]['resource_id'] === $held['services'][0]['resource_id']
        && history($id)[4] === 'Cancelled');
}

$count = 0;
$made = $shifts = [];
$failed = false;
try {
    expect($argc === 2 && in_array($argv[1], REHEARSAL_TEST ? ['--rehearsal', '--rehearsal-worker'] : ['--run', '--worker'], true),
        'Use --run for pawcare_v2_test or --rehearsal for pawcare_v2_cl08_rehearsal');
    $pdo = connection();
    guard($pdo);
    loadEngine(true);
    if (REHEARSAL_TEST) {
        require __DIR__ . '/clinical_regression.php';
    }
    if (in_array($argv[1], ['--worker', '--rehearsal-worker'], true)) {
        worker(regressionWorker(...));
        exit(0);
    }

    $observer = connection();
    expect(function_exists('proc_open'), 'PHP process support required');
    $observer->query('SELECT COUNT(*) FROM information_schema.innodb_lock_waits')->fetchColumn();
    expect($pdo->query('SELECT @@foreign_key_checks AND @@check_constraint_checks')->fetchColumn() === 1,
        'Expected constraint enforcement');
    if (hasVaccinationSnapshots($pdo)) {
        verifyClinicalObjects(REHEARSAL_TEST && getenv('PAWCARE_FIXTURE_SECRET', true) !== false ? connection(true) : $pdo);
    } else {
        expect(!REHEARSAL_TEST && !rows('SELECT 1 FROM information_schema.triggers WHERE trigger_schema=DATABASE() LIMIT 1'),
            'Expected original test schema without triggers');
    }
    $parent = (int) $pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $key = TEST_DB . ':' . bin2hex(random_bytes(16));
    foreach ([RUN_LOCK, $key] as $lock) {
        expect(rows('SELECT GET_LOCK(?,0) AS acquired', [$lock])[0]['acquired'] === 1, 'Suite already active');
    }
    echo TEST_DB . ' / ' . marker() . PHP_EOL;
    $baseline = databaseState($observer);
    integrity();
    passed('baseline integrity');
    TestStatement::$inserted = recordInsert(...);
    [$pets, $order, $slots, $vets] = fixtures();
    exceptionalClosure($pets[0], $order, $slots[0], $vets);
    workflow($pets, $order, $slots[0], $vets);
    concurrency($pets, $order, $slots[1], $slots[2]);
    if (REHEARSAL_TEST) {
        vaccinationWorkflow($pets[0]);
    }
    guard($pdo);
    integrity();
    passed('integrity with live fixtures');
    // Deliberately incomplete fixture, created last and removed in the same
    // verified cleanup as all other appointments before the final integrity check.
    bookingQuery($pdo, "INSERT INTO appointments (customer_id,pet_id,start_at,end_at,status,customer_notes)
        VALUES (4,?,?,DATE_ADD(?, INTERVAL 15 MINUTE),'In progress',?)", [$pets[0], $slots[1], $slots[1], marker()]);
    $empty = (int) $pdo->lastInsertId();
    asUser(1);
    reject('zero services cannot qualify for closure', 'Closure requires',
        fn() => closeVisit($empty, 'No services recorded'));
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
