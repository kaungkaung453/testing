<?php
// Loaded only by appointment_regression.php --rehearsal and its CLI worker.
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || !defined('SUITE_SCRIPT') || !REHEARSAL_TEST) {
    exit(1);
}

function examFixture(): array
{
    return ['diagnosis' => marker(), 'treatment' => marker()] + array_fill_keys([
        'weight_kg', 'temperature_c', 'heart_rate', 'respiratory_rate', 'symptoms', 'clinical_notes',
    ], '');
}

function competeForDraft(array $args): array
{
    global $pdo;
    guard($pdo);
    $id = $args['finalize'];
    $visit = rows("SELECT vet_id FROM appointments WHERE appt_id=? AND customer_id=4
        AND status='In progress' AND customer_notes=?", [$id, marker()]);
    expect(count($visit) === 1, 'Unverified clinical worker target');
    asUser($visit[0]['vet_id']);
    $pdo->rollbackProbe = static function () {
        throw new TestFailure('Competing finalization reached commit');
    };
    saveClinicalRecord($pdo, $id, $args['version'], examFixture(), true, false);
    throw new TestFailure('Unexpected worker commit');
}

function vaccinationWorkflow(int $pet): void
{
    global $pdo, $observer, $made;
    guard($pdo);
    expect($pdo instanceof RehearsalConnection, 'Requires rehearsal connection');
    [[$slot], [$vet, $other]] = findWindow(60, 15, 15);
    $services = [];
    foreach (['Check-up', 'Vaccination', 'Vaccination', 'Vaccination'] as $i => $category) {
        bookingQuery($pdo, "INSERT INTO services
            (name,category,description,price,duration_minutes,requires_vet,resource_type)
            VALUES (?,?,?,15,15,1,'vet')", [$i ? "Package $i" : 'Vaccination consultation', $category, marker()]);
        $services[] = (int) $pdo->lastInsertId();
    }
    asUser(4);
    $id = book($pet, $services, $slot, $vet)['appt_id'];
    expect(isset($made['appointments'][$id], $made['services'][$services[2]]), 'Unknown booking fixtures');
    $changed = bookingQuery($pdo, "UPDATE services SET name='Renamed',category='Other'
        WHERE service_id=? AND description=?", [$services[2], marker()]);
    asUser(1);
    changeVisit($id, 'Pending', 'Confirmed', $vet, visitState($id));
    changeVisit($id, 'Confirmed', 'Checked in');
    changeVisit($id, 'Checked in', 'In progress');
    asUser($vet);
    $items = vetAppointments($pdo)[$id]['services'];
    passed('booking flags survive catalogue rename and reclassification despite misleading names',
        $changed->rowCount() === 1 && array_column($items, 'is_vaccination') === [0,1,1,1]
        && array_values($items)[2]['service_name'] === 'Package 2');
    [$exam, $first, $second, $cancelled] = array_keys($items);
    foreach ([$exam, $first, $second] as $item) {
        updateAppointmentService($pdo, $id, $item, 'Pending', 'In progress');
        updateAppointmentService($pdo, $id, $item, 'In progress', 'Completed');
    }
    updateAppointmentService($pdo, $id, $cancelled, 'Pending', 'Cancelled', 'Owner declined');
    $version = fn() => clinicalRecordVersion(vetAppointments($pdo)[$id], vetClinicalRecords($pdo, $id)[$id] ?? null);
    saveClinicalRecord($pdo, $id, $version(), examFixture(), false, false);
    $original = $version();
    $dose = static function (int $item, string $token, ?int $entry = null) use ($pdo, $id) {
        saveClinicalDocumentation($pdo, $id, $token, 'vaccination', $entry ? 'edit' : 'add', $entry, [
            'vaccination_service_id' => (string) $item, 'vaccine_name' => marker(),
            'administered_at' => date('Y-m-d'), 'next_due_date' => '',
        ]);
    };
    asUser($other);
    reject('another veterinarian cannot document', 'This appointment is unavailable',
        fn() => $dose($first, $original));
    asUser($vet);
    $foreign = rows("SELECT id FROM appointment_services WHERE appt_id<>? AND is_vaccination=1
        AND status='Completed' ORDER BY id LIMIT 1", [$id])[0]['id'];
    foreach (['non-vaccination' => $exam, 'cancelled' => $cancelled, 'foreign visit' => $foreign] as $label => $bad) {
        reject("reject $label link", 'Choose a completed vaccination', fn() => $dose($bad, $original));
    }
    $finalize = fn() => saveClinicalRecord($pdo, $id, $version(), examFixture(), true, false);
    reject('no doses', 'Add vaccination documentation', $finalize);
    injectFailure('vaccinations', fn() => $dose($first, $original));
    [, $reply, $sync] = contend(fn() => $dose($first, $original),
        ['finalize' => $id, 'version' => $original], 'INSERT INTO vaccinations');
    passed('concurrent finalization waits and rejects stale documentation',
        $sync === 'lock wait' && ($reply['error'] ?? null) === CLINICAL_STALE);
    $dose($first, $version());
    $doses = vetClinicalRecords($pdo, $id)[$id]['vaccinations'];
    passed('multiple doses on one service', array_column($doses, 'appointment_service_id') === [$first, $first]);
    reject('two doses cannot cover another service', 'Add vaccination documentation', $finalize);
    // Simulate a prematurely finalized record from an older writer. Never
    // commit this state. Test the administrator's independent coverage check.
    asUser(1);
    $recordId = $doses[0]['record_id'];
    expect(isset($made['medical_records'][$recordId]), 'Untracked record');
    reject('admin rejects a finalized record missing a service link', 'Add vaccination documentation',
        static function () use ($pdo, $id, $recordId) {
            $pdo->beginTransaction();
            try {
                [$visit, $items] = lockAdminVisit($pdo, $id, null);
                $changed = bookingQuery($pdo, 'UPDATE medical_records SET finalised_at=CURRENT_TIMESTAMP
                    WHERE record_id=? AND appt_id=? AND diagnosis=? AND finalised_at IS NULL',
                    [$recordId, $id, marker()]);
                expect($changed->rowCount() === 1, 'Unverified finalization fixture');
                finishAdminVisit($pdo, $visit, $items, 'Completed');
            } finally {
                $pdo->rollBack();
            }
        });
    asUser($vet);
    $prior = $version();
    $dose($second, $prior, $doses[1]['vaccination_id']);
    reject('link-only changes invalidate old forms', CLINICAL_STALE, fn() => $dose($second, $prior));
    $visit = vetAppointments($pdo)[$id];
    $record = vetClinicalRecords($pdo, $id)[$id];
    $unknown = $visit;
    $unknown['services'][$first]['is_vaccination'] = null;
    passed('unknown snapshot blocks finalization and changes version',
        clinicalRecordVersion($unknown, $record) !== $version()
        && str_contains(clinicalFinalizationIssue($unknown['services'], $vet, $record, true) ?? '', 'unresolved'));
    reject('admin cannot close a draft', 'The assigned veterinarian must finalize',
        fn() => changeVisit($id, 'In progress', 'Completed'));
    asUser($vet);
    $observed = false;
    $pdo->rollbackProbe = static function () use ($pdo, $observer, $id, &$observed) {
        $query = 'SELECT finalised_at FROM medical_records WHERE appt_id=?';
        $observed = is_string(bookingQuery($pdo, $query, [$id])->fetchColumn())
            && bookingQuery($observer, $query, [$id])->fetchColumn() === null;
    };
    try {
        reject('rollback after finalizing fully covered services', 'Could not save the medical record', $finalize);
    } finally {
        $pdo->rollbackProbe = null;
    }
    passed('finalization reached commit with cancelled service excluded', $observed);
}
