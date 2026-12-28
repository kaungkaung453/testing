<?php
require_once __DIR__ . '/booking.php';
require_once __DIR__ . '/clinical_documentation.php';

const ADMIN_VISIT_TRANSITIONS = [
    'Pending' => ['Confirmed', 'Cancelled'],
    'Confirmed' => ['Checked in', 'Cancelled', 'No-show'],
    'Checked in' => ['In progress'],
    'In progress' => ['Completed'],
];

const ADMIN_STALE_VISIT = 'The appointment may have changed. Refresh and review the current appointment before trying again.';

// Compare the exact form strings, including an explicit NULL assignment. A move
// away and back replaces the reservation IDs even if the veterinarian is the same.
function adminAssignmentState(?int $vetId, array $items): array
{
    $reservations = [];
    foreach ($items as $item) {
        if ($item['requires_vet'] && $item['reservation_id'] !== null) {
            $reservations[$item['id']] = $item['reservation_id'];
        }
    }
    ksort($reservations, SORT_NUMERIC);
    return [
        'vet_id' => (string) ($vetId ?? 'null'),
        'reservations' => json_encode($reservations, JSON_THROW_ON_ERROR),
    ];
}

function adminAppointmentList(PDO $pdo): array
{
    $classification = hasVaccinationSnapshots($pdo) ? 's.is_vaccination,' : '';
    // Group by service before adding prices. A service can have several past reservations.
    $rows = $pdo->query("
        SELECT a.appt_id, a.status, a.start_at, a.end_at, a.vet_id, a.customer_notes,
               a.start_at < CURRENT_TIMESTAMP AS started,
               c.full_name AS customer, c.phone, p.name AS pet, p.species, p.breed,
               pref.full_name AS preference, assigned.full_name AS assigned,
               s.id, s.service_name, s.unit_price, s.duration_minutes, s.requires_vet, $classification
               s.status AS service_status, s.cancellation_reason, s.start_at AS service_start, s.end_at AS service_end,
               r.reservation_id, r.start_at AS reserved_from, r.end_at AS reserved_to, r.released_at,
               t.name AS resource_name, t.vet_id AS reserved_vet_id, v.full_name AS reserved_vet
        FROM appointments a
        JOIN users c ON c.user_id = a.customer_id
        JOIN pets p ON p.pet_id = a.pet_id AND p.owner_id = a.customer_id
        LEFT JOIN users pref ON pref.user_id = a.preferred_vet_id
        LEFT JOIN users assigned ON assigned.user_id = a.vet_id
        LEFT JOIN appointment_services s ON s.appt_id = a.appt_id
        LEFT JOIN resource_reservations r ON r.appointment_service_id = s.id
        LEFT JOIN service_resources t ON t.resource_id = r.resource_id
        LEFT JOIN users v ON v.user_id = t.vet_id
        ORDER BY a.start_at DESC, a.appt_id DESC, s.start_at, s.id, r.reservation_id DESC");

    $visits = [];
    foreach ($rows as $row) {
        $id = $row['appt_id'];
        $sid = $row['id'];
        $visits[$id] ??= $row + ['services' => [], 'clinical' => false, 'provisional' => null, 'total' => 0];
        if ($sid === null) {
            continue;
        }
        if (!isset($visits[$id]['services'][$sid])) {
            // Match the locked service rows even when only released reservations exist.
            $visits[$id]['services'][$sid] = ['reservation_id' => null, 'reservations' => []] + $row;
            if ($row['service_status'] !== 'Cancelled') {
                $visits[$id]['total'] += (float) $row['unit_price'];
                $visits[$id]['clinical'] = $visits[$id]['clinical'] || $row['requires_vet'];
            }
        }
        if ($row['reservation_id'] !== null) {
            $visits[$id]['services'][$sid]['reservations'][] = $row;
            if ($row['released_at'] === null) {
                $visits[$id]['services'][$sid]['reservation_id'] = $row['reservation_id'];
                if ($row['requires_vet'] && $row['service_status'] !== 'Cancelled') {
                    $visits[$id]['provisional'] = $row['reserved_vet_id'];
                }
            }
        }
    }
    return $visits;
}

// Follow booking.php even for cancellation. Discovery identifies the lock set only.
// All mutation decisions use current reads after the ordered resource locks.
function lockAdminVisit(PDO $pdo, int $id, ?int $requestedVet): array
{
    $visitSql = 'SELECT appt_id, customer_id, pet_id, start_at, end_at, status, vet_id,
        WEEKDAY(start_at) + 1 AS weekday FROM appointments WHERE appt_id = ?';
    $classification = hasVaccinationSnapshots($pdo) ? 's.is_vaccination,' : '';
    $itemsSql = 'SELECT s.id, s.service_id, s.status, s.requires_vet, s.resource_type,' . $classification . '
        s.start_at, s.end_at, s.completed_by, r.reservation_id, r.resource_id,
        r.start_at AS reserved_from, r.end_at AS reserved_to
        FROM appointment_services s LEFT JOIN resource_reservations r ON r.active_service_id = s.id
        WHERE s.appt_id = ? ORDER BY s.start_at, s.id';
    $hint = bookingQuery($pdo, $visitSql, [$id])->fetch();
    if (!$hint) {
        throw new BookingUnavailable('Appointment not found.');
    }
    bookingQuery($pdo, 'SELECT user_id FROM users WHERE user_id = ? LOCK IN SHARE MODE', [$hint['customer_id']]);
    if (!bookingQuery($pdo, 'SELECT pet_id FROM pets WHERE pet_id = ? AND owner_id = ? FOR UPDATE',
        [$hint['pet_id'], $hint['customer_id']])->fetchColumn()) {
        throw new BookingUnavailable('The pet or owner has changed. Please refresh.');
    }
    $items = bookingQuery($pdo, $itemsSql, [$id])->fetchAll();
    $services = array_column($items, 'service_id');
    sort($services, SORT_NUMERIC);
    foreach ($services as $service) {
        bookingQuery($pdo, 'SELECT service_id FROM services WHERE service_id = ? LOCK IN SHARE MODE', [$service]);
    }
    $hours = bookingQuery($pdo, 'SELECT is_open, opens_at, closes_at FROM clinic_settings
        WHERE weekday = ? LOCK IN SHARE MODE', [$hint['weekday']])->fetch();

    $ids = array_filter(array_column($items, 'resource_id'));
    if ($requestedVet !== null) {
        $candidate = bookingQuery($pdo, 'SELECT resource_id FROM service_resources WHERE vet_id = ?',
            [$requestedVet])->fetchColumn();
        if ($candidate) {
            $ids[] = $candidate;
        }
    }
    $ids = array_unique($ids);
    sort($ids, SORT_NUMERIC);
    $resources = [];
    foreach ($ids as $resourceId) {
        $resources[$resourceId] = bookingQuery($pdo, 'SELECT resource_id, resource_type, is_active, vet_id
            FROM service_resources WHERE resource_id = ? FOR UPDATE', [$resourceId])->fetch();
    }

    $visit = bookingQuery($pdo, $visitSql . ' FOR UPDATE', [$id])->fetch();
    $current = bookingQuery($pdo, $itemsSql . ' FOR UPDATE', [$id])->fetchAll();
    if ($visit !== $hint || $items !== $current) {
        throw new BookingUnavailable(ADMIN_STALE_VISIT);
    }
    return [$visit, $current, $resources, $hours];
}

function releaseAdminReservation(PDO $pdo, int $reservationId): void
{
    $released = bookingQuery($pdo, 'UPDATE resource_reservations SET released_at = CURRENT_TIMESTAMP
        WHERE reservation_id = ? AND released_at IS NULL', [$reservationId]);
    if ($released->rowCount() !== 1) {
        throw new BookingUnavailable('The reservation has changed. Please refresh.');
    }
}

// Validate the existing visit, excluding only each service's own reservation.
// Never run the new-booking planner against a visit that already holds capacity.
function syncAdminReservations(PDO $pdo, array $visit, array $items, array $resources,
    array|false $hours, ?int $vetId, bool $canMove): bool
{
    $active = array_filter($items, fn($s) => $s['status'] !== 'Cancelled');
    if (!$active || empty($hours['is_open']) || substr($visit['start_at'], 0, 10) !== substr($visit['end_at'], 0, 10)
        || substr($visit['start_at'], 11) < $hours['opens_at'] || substr($visit['end_at'], 11) > $hours['closes_at']) {
        throw new BookingUnavailable('Check the services and clinic hours for this visit.');
    }
    if (bookingQuery($pdo, "SELECT appt_id FROM appointments WHERE pet_id = ? AND appt_id <> ?
        AND status IN ('Pending','Confirmed','Checked in','In progress')
        AND start_at < ? AND end_at > ? LIMIT 1 FOR UPDATE",
        [$visit['pet_id'], $visit['appt_id'], $visit['end_at'], $visit['start_at']])->fetchColumn()) {
        throw new BookingUnavailable('This pet has a conflicting appointment.');
    }

    $clinical = array_filter($active, fn($s) => $s['requires_vet']);
    $vetResource = null;
    if ($clinical) {
        foreach ($resources as $resource) {
            if ($resource && $resource['resource_type'] === 'vet' && $resource['is_active']
                && $resource['vet_id'] === $vetId) {
                $vetResource = $resource['resource_id'];
            }
        }
        if (!$vetResource || !bookingQuery($pdo, "SELECT user_id FROM users WHERE user_id = ?
            AND role = 'vet' AND status = 'active' LOCK IN SHARE MODE", [$vetId])->fetchColumn()) {
            throw new BookingUnavailable('Select an active veterinarian with an available clinic resource.');
        }
        if (!bookingVetOnDuty($pdo, $vetId, reset($clinical)['start_at'], end($clinical)['end_at'], true)) {
            throw new BookingUnavailable('This veterinarian is not scheduled for the full clinical visit.');
        }
    } elseif ($vetId !== null) {
        throw new BookingUnavailable('This visit does not require a veterinarian.');
    }

    $moved = false;
    $previousEnd = $visit['start_at'];
    foreach ($active as $s) {
        if ($s['start_at'] < $previousEnd || $s['end_at'] > $visit['end_at']) {
            throw new BookingUnavailable('The service times conflict with the visit schedule.');
        }
        $previousEnd = $s['end_at'];
        $target = $s['requires_vet'] ? $vetResource : $s['resource_id'];
        $resource = $resources[$target] ?? null;
        if (!$resource || !$resource['is_active'] || $resource['resource_type'] !== $s['resource_type']) {
            throw new BookingUnavailable('A required service resource is missing or inactive.');
        }
        if ($target === $s['resource_id']) {
            if ($s['reserved_from'] !== $s['start_at'] || $s['reserved_to'] !== $s['end_at']
                || bookingQuery($pdo, 'SELECT reservation_id FROM resource_reservations
                    WHERE resource_id = ? AND released_at IS NULL AND reservation_id <> ?
                    AND start_at < ? AND end_at > ? LIMIT 1 FOR UPDATE',
                    [$target, $s['reservation_id'], $s['end_at'], $s['start_at']])->fetchColumn()) {
                throw new BookingUnavailable('A service reservation conflicts with the schedule.');
            }
            continue;
        }
        if (!$canMove || !bookingResourceFree($pdo, $target, $s['start_at'], $s['end_at'], true)) {
            throw new BookingUnavailable('The veterinarian is unavailable or the reservation needs review.');
        }
        if ($s['reservation_id'] !== null) {
            releaseAdminReservation($pdo, $s['reservation_id']);
        }
        bookingQuery($pdo, 'INSERT INTO resource_reservations
            (appointment_service_id, resource_id, start_at, end_at) VALUES (?, ?, ?, ?)',
            [$s['id'], $target, $s['start_at'], $s['end_at']]);
        $moved = true;
    }
    return $moved;
}

function allServicesCancelled(array $statuses): bool
{
    return $statuses !== [] && !array_diff($statuses, ['Cancelled']);
}

function finishAdminVisit(PDO $pdo, array $visit, array $items, string $target): void
{
    $complete = $target === 'Completed';
    if ($complete && allServicesCancelled(array_column($items, 'status'))) {
        throw new BookingUnavailable('All services were cancelled. This visit cannot be completed or billed.');
    }
    $clinical = false;
    foreach ($items as $s) {
        if ($complete && !in_array($s['status'], ['Completed', 'Cancelled'], true)) {
            throw new BookingUnavailable('All services must be completed or cancelled before closing this visit.');
        }
        if ($complete && $s['requires_vet'] && $s['status'] === 'Completed') {
            $clinical = true;
            if (!$visit['vet_id'] || $s['completed_by'] !== $visit['vet_id']) {
                throw new BookingUnavailable('Clinical completion must match the assigned veterinarian.');
            }
        }
    }
    if ($clinical) {
        $id = $visit['appt_id'];
        $record = bookingQuery($pdo, "SELECT record_id, appt_id FROM medical_records
            WHERE appt_id = ? AND vet_id = ? AND finalised_at IS NOT NULL
            AND TRIM(diagnosis) <> '' AND TRIM(treatment) <> '' FOR UPDATE", [$id, $visit['vet_id']])->fetch();
        if (!$record) {
            throw new BookingUnavailable('The assigned veterinarian must finalize the medical record first.');
        }
        if (hasVaccinationSnapshots($pdo)) {
            $record = withClinicalDocuments($pdo, [$id => $record], true)[$id];
            $issue = clinicalFinalizationIssue($items, $visit['vet_id'], $record, true);
            if ($issue !== null) {
                throw new BookingUnavailable($issue);
            }
        }
    }
    if (!$complete && in_array('Pending', array_column($items, 'status'), true)) {
        $reason = $target === 'No-show' ? 'Appointment no-show' : 'Cancelled by administrator';
        bookingQuery($pdo, "UPDATE appointment_services SET status = 'Cancelled', cancellation_reason = ?
            WHERE appt_id = ? AND status = 'Pending'", [$reason, $visit['appt_id']]);
    }
    foreach ($items as $s) {
        if ($s['reservation_id'] !== null) {
            releaseAdminReservation($pdo, $s['reservation_id']);
        }
    }
}

// Reassignment changes capacity, not status. Pending assignments stay provisional.
function updateAdminAppointment(PDO $pdo, int $id, string $expected, string $target, ?int $vetId,
    ?array $expectedAssignment = null, ?string $closureReason = null): void
{
    requireRole('admin');
    verifyCsrf();
    $admin = (int) $_SESSION['user_id'];
    // Only the explicit CL07 action supplies a reason. Ordinary cancellation
    // stays limited to the transitions in ADMIN_VISIT_TRANSITIONS.
    if ($closureReason !== null) {
        if ($target !== 'Cancelled' || $vetId !== null || $expectedAssignment !== null) {
            throw new BookingUnavailable('Invalid appointment closure request.');
        }
        if (strlen($closureReason) > 65535 || str_contains($closureReason, "\0")
            || !preg_match('/\p{L}.*\p{L}/us', $closureReason)) {
            throw new BookingUnavailable('Enter a reason explaining why this appointment is being closed.');
        }
        $closureReason = trim($closureReason);
    }
    if ($pdo->inTransaction()) {
        throw new LogicException('Appointment changes require their own transaction.');
    }
    try {
        $pdo->beginTransaction();
        if (!bookingQuery($pdo, "SELECT user_id FROM users
            WHERE user_id = ? AND role = 'admin' AND status = 'active' LOCK IN SHARE MODE", [$admin])->fetchColumn()) {
            throw new BookingUnavailable('Administrator access is required.');
        }
        [$visit, $items, $resources, $hours] = lockAdminVisit($pdo, $id, $vetId);
        $old = $visit['status'];
        $reassign = $target === 'reassign';
        $assign = $reassign || $target === 'Confirmed';
        // Only locked rows determine capacity. Strict equality also rejects missing
        // or malformed fields without parsing any submitted IDs into lock targets.
        if ($expected !== $old || ($assign && $vetId !== null
            && $expectedAssignment !== adminAssignmentState($visit['vet_id'], $items))) {
            throw new BookingUnavailable(ADMIN_STALE_VISIT);
        }
        if ($closureReason !== null) {
            if ($old !== 'In progress' || !allServicesCancelled(array_column($items, 'status'))) {
                throw new BookingUnavailable('Closure requires a visit in progress with at least one service and all services cancelled.');
            }
        } elseif ($reassign
            ? !in_array($old, ['Pending','Confirmed'], true) || $vetId === null
            : !in_array($target, ADMIN_VISIT_TRANSITIONS[$old] ?? [], true)) {
            throw new BookingUnavailable('This action is unavailable for the current appointment status.');
        }
        if (!$items) {
            throw new BookingUnavailable('The appointment has no service details.');
        }
        if ($target !== 'Completed') {
            foreach ($items as $item) {
                if (!in_array($item['status'], ['Pending','Cancelled'], true)) {
                    throw new BookingUnavailable('Service execution has already started.');
                }
            }
        }
        if ($target === 'No-show' && !bookingQuery($pdo, 'SELECT CURRENT_TIMESTAMP > CAST(? AS DATETIME)',
            [$visit['start_at']])->fetchColumn()) {
            throw new BookingUnavailable('A no-show can only be recorded after the scheduled start.');
        }

        if (!$assign && $vetId !== null) {
            throw new BookingUnavailable('Change the veterinarian separately before check-in.');
        }
        $assigned = $visit['vet_id'];
        if (in_array($target, ['Completed','Cancelled','No-show'], true)) {
            finishAdminVisit($pdo, $visit, $items, $target);
        } else {
            $moved = syncAdminReservations($pdo, $visit, $items, $resources, $hours,
                $assign ? $vetId : $assigned, $assign);
            if ($reassign && !$moved && ($old === 'Pending' || $assigned === $vetId)) {
                throw new BookingUnavailable('That veterinarian is already reserved.');
            }
            if ($assign) {
                $assigned = $reassign && $old === 'Pending' ? null : $vetId;
            }
        }
        if (!$reassign || $assigned !== $visit['vet_id']) {
            $change = bookingQuery($pdo, 'UPDATE appointments SET status = ?, vet_id = ?
                WHERE appt_id = ? AND status = ?', [$reassign ? $old : $target, $assigned, $id, $old]);
            if ($change->rowCount() !== 1) {
                throw new BookingUnavailable('The appointment changed. Please refresh.');
            }
        }
        if (!$reassign) {
            bookingQuery($pdo, 'INSERT INTO appointment_status_history (appt_id, old_status, new_status, changed_by, reason)
                VALUES (?, ?, ?, ?, ?)', [$id, $old, $target, $admin, $closureReason]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof BookingUnavailable) {
            throw $e;
        }
        logPawCareError('Administrator appointment change failed', $e);
        throw new BookingUnavailable('Could not save this change. Please refresh and try again.');
    }
}
