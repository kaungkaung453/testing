<?php

// Only display these fixed messages to customers. PDO errors must stay private.
final class BookingUnavailable extends RuntimeException {}

function bookingQuery(PDO $pdo, string $sql, array $params): PDOStatement
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

// Transitional support for the original v2 installation. A partial migration
// must never silently fall back to the old booking or documentation rules.
function hasVaccinationSnapshots(PDO $pdo): bool
{
    static $schemas;
    $schemas ??= new WeakMap();
    if (!isset($schemas[$pdo])) {
        $columns = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.columns
            WHERE table_schema = DATABASE() AND (
              (table_name = 'appointment_services' AND column_name = 'is_vaccination')
              OR (table_name = 'vaccinations' AND column_name = 'appointment_service_id'))")->fetchColumn();
        if ($columns === 1 || ((defined('PAWCARE_VERIFIED_TARGET') || getenv('PAWCARE_DB_MODE', true) === 'migrated')
            && ($columns !== 2 || !defined('PAWCARE_VERIFIED_TARGET')
                || $pdo->query('SELECT DATABASE()')->fetchColumn() !== PAWCARE_VERIFIED_TARGET))) {
            throw new BookingUnavailable('Clinical database upgrade incomplete. Contact the clinic administrator.');
        }
        $schemas[$pdo] = $columns === 2;
    }
    return $schemas[$pdo];
}

function bookingResourceFree(PDO $pdo, int $id, string $start, string $end, bool $locked): bool
{
    return !bookingQuery($pdo, '
        SELECT reservation_id FROM resource_reservations
        WHERE resource_id = ? AND released_at IS NULL
          AND start_at < ? AND end_at > ? LIMIT 1' . ($locked ? ' FOR UPDATE' : ''),
        [$id, $end, $start])->fetchColumn();
}

function bookingVetOnDuty(PDO $pdo, int $vetId, string $start, string $end, bool $locked): bool
{
    return (bool) bookingQuery($pdo, '
        SELECT schedule_id FROM vet_schedules
        WHERE vet_id = ? AND start_at <= ? AND end_at >= ? LIMIT 1'
        . ($locked ? ' LOCK IN SHARE MODE' : ''), [$vetId, $start, $end])->fetchColumn();
}

// Compatibility preview. No availability read outside the writer protocol holds a slot.
function isVetFree(PDO $pdo, int $vetId, string $startAt, string $endAt): bool
{
    $id = bookingQuery($pdo, "
        SELECT r.resource_id FROM service_resources r JOIN users u ON u.user_id = r.vet_id
        WHERE r.vet_id = ? AND r.resource_type = 'vet' AND r.is_active = 1
          AND u.role = 'vet' AND u.status = 'active'", [$vetId])->fetchColumn();

    return $id && $startAt < $endAt
        && bookingVetOnDuty($pdo, $vetId, $startAt, $endAt, false)
        && bookingResourceFree($pdo, $id, $startAt, $endAt, false);
}

// Input is canonical local time, YYYY-MM-DD HH:MM. Only starts are grid-aligned.
function bookingStart(string $slot): DateTimeImmutable
{
    $zone = new DateTimeZone('Asia/Ho_Chi_Minh');
    $start = str_contains($slot, "\0") ? false : DateTimeImmutable::createFromFormat('!Y-m-d H:i', $slot, $zone);
    if (!$start || $start->format('Y-m-d H:i') !== $slot || (int) $start->format('i') % 15
        || $start <= new DateTimeImmutable('now', $zone)) {
        throw new BookingUnavailable('Select a future start on a 15-minute interval.');
    }
    return $start;
}

function bookingTimeline(DateTimeImmutable $start, array $hours, array $services): array
{
    $cursor = $start;
    foreach ($services as &$service) {
        $service['start_at'] = $cursor->format('Y-m-d H:i:s');
        $cursor = $cursor->modify('+' . (int) $service['duration_minutes'] . ' minutes');
        $service['end_at'] = $cursor->format('Y-m-d H:i:s');
    }
    unset($service);
    if (empty($hours['is_open']) || $start->format('H:i:s') < $hours['opens_at']
        || $cursor->format('Y-m-d') !== $start->format('Y-m-d')
        || $cursor->format('H:i:s') > $hours['closes_at']) {
        throw new BookingUnavailable('The entire visit must fit within clinic hours.');
    }
    return $services;
}

// Discovery is a nonlocking snapshot. Never use it to decide that a resource is free.
function bookingResources(PDO $pdo, array $types, string $start, ?string $clinicalEnd, bool $locked): array
{
    $marks = implode(',', array_fill(0, count($types), '?'));
    $sql = "SELECT r.resource_id, r.resource_type, r.vet_id FROM service_resources r
        WHERE r.is_active = 1 AND r.resource_type IN ($marks)";
    $params = $types;
    if ($locked && $clinicalEnd !== null) {
        // Avoid locking off-duty or inactive vets. Recheck both after locking.
        $sql .= " AND (r.resource_type <> 'vet' OR EXISTS (
            SELECT 1 FROM users u JOIN vet_schedules s ON s.vet_id = u.user_id
            WHERE u.user_id = r.vet_id AND u.role = 'vet' AND u.status = 'active'
              AND s.start_at <= ? AND s.end_at >= ?
        ))";
        $params[] = $start;
        $params[] = $clinicalEnd;
    }
    $candidates = bookingQuery($pdo, $sql . ' ORDER BY r.resource_id', $params)->fetchAll();
    if (!$locked || !$candidates) {
        return $candidates;
    }

    // One current read per primary key in ascending order, independent of the
    // optimizer's scan order. Discard deleted, deactivated or retyped candidates.
    $lock = $pdo->prepare('SELECT resource_id, resource_type, vet_id FROM service_resources
        WHERE resource_id = ? AND is_active = 1 AND resource_type = ? FOR UPDATE');
    $resources = [];
    foreach ($candidates as $candidate) {
        $lock->execute([$candidate['resource_id'], $candidate['resource_type']]);
        $resource = $lock->fetch();
        if ($resource !== false) {
            $resources[] = $resource;
        }
    }
    return $resources;
}

// Internal planner. Preview callers use the default unlocked mode. Never persist a preview.
function planBooking(PDO $pdo, int $customerId, int $petId, array $serviceIds,
    string $slot, ?int $preferredVetId = null, bool $locked = false): array
{
    if ($locked && !$pdo->inTransaction()) {
        throw new LogicException('Booking locks require a transaction.');
    }
    if (!$serviceIds || !array_is_list($serviceIds)) {
        throw new BookingUnavailable('Select at least one service.');
    }
    foreach ([$customerId, $petId, $preferredVetId ?? 1, ...$serviceIds] as $id) {
        if (!is_int($id) || $id < 1 || $id > 4294967295) {
            throw new BookingUnavailable('Invalid booking selection.');
        }
    }
    if (count(array_unique($serviceIds)) !== count($serviceIds)) {
        throw new BookingUnavailable('Select each service only once.');
    }

    $start = bookingStart($slot);
    $share = $locked ? ' LOCK IN SHARE MODE' : '';
    $write = $locked ? ' FOR UPDATE' : '';
    if (!bookingQuery($pdo, "SELECT user_id FROM users
        WHERE user_id = ? AND role = 'customer' AND status = 'active'" . $share, [$customerId])->fetchColumn()
        || !bookingQuery($pdo, 'SELECT pet_id FROM pets
        WHERE pet_id = ? AND owner_id = ? AND is_active = 1' . $write, [$petId, $customerId])->fetchColumn()) {
        throw new BookingUnavailable('Select an active pet from your account.');
    }

    $marks = implode(',', array_fill(0, count($serviceIds), '?'));
    $services = bookingQuery($pdo, "SELECT service_id, name AS service_name, price AS unit_price,
        duration_minutes, requires_vet, resource_type, (category = 'Vaccination') AS is_vaccination
        FROM services FORCE INDEX (PRIMARY)
        WHERE is_active = 1 AND service_id IN ($marks) ORDER BY service_id" . $share, $serviceIds)->fetchAll();
    if (count($services) !== count($serviceIds)) {
        throw new BookingUnavailable('A selected service is unavailable.');
    }
    // Stable sort retains ascending service_id within each group.
    usort($services, fn($a, $b) => $b['requires_vet'] <=> $a['requires_vet']);
    $hours = bookingQuery($pdo, 'SELECT opens_at, closes_at, is_open FROM clinic_settings
        WHERE weekday = ?' . $share, [$start->format('N')])->fetch();
    $services = bookingTimeline($start, $hours ?: [], $services);
    $from = $services[0]['start_at'];
    $until = end($services)['end_at'];
    $clinical = array_filter($services, fn($s) => $s['requires_vet']);
    $vetEnd = $clinical ? end($clinical)['end_at'] : null;
    if (!$clinical) {
        $preferredVetId = null;
    }

    $types = array_values(array_unique(array_column($services, 'resource_type')));
    $resources = bookingResources($pdo, $types, $from, $vetEnd, $locked);

    if (bookingQuery($pdo, "SELECT appt_id FROM appointments
        WHERE pet_id = ? AND status IN ('Pending','Confirmed','Checked in','In progress')
          AND start_at < ? AND end_at > ? LIMIT 1" . $write, [$petId, $until, $from])->fetchColumn()) {
        throw new BookingUnavailable('This pet already has an appointment during that time.');
    }

    $vet = null;
    if ($clinical) {
        $activeVet = fn($id) => bookingQuery($pdo, "SELECT user_id FROM users
            WHERE user_id = ? AND role = 'vet' AND status = 'active'" . $share, [$id])->fetchColumn();
        if ($preferredVetId !== null && !$activeVet($preferredVetId)) {
            throw new BookingUnavailable('Select an active veterinarian.');
        }
        foreach ($resources as $r) {
            if ($r['resource_type'] !== 'vet' || ($vet && (int) $r['vet_id'] !== $preferredVetId)) {
                continue;
            }
            if ($activeVet($r['vet_id']) && bookingVetOnDuty($pdo, $r['vet_id'], $from, $vetEnd, $locked)
                && bookingResourceFree($pdo, $r['resource_id'], $from, $vetEnd, $locked)) {
                $vet = $r;
            }
        }
        if (!$vet) {
            throw new BookingUnavailable('No veterinarian is available for the clinical services.');
        }
    }

    foreach ($services as &$s) {
        if ($s['requires_vet']) {
            $s['resource_id'] = $vet['resource_id'];
            continue;
        }
        foreach ($resources as $r) {
            if ($r['resource_type'] === $s['resource_type']
                && bookingResourceFree($pdo, $r['resource_id'], $s['start_at'], $s['end_at'], $locked)) {
                $s['resource_id'] = $r['resource_id'];
                continue 2;
            }
        }
        throw new BookingUnavailable('No station is available for a selected service.');
    }
    unset($s);
    $vetId = $vet ? (int) $vet['vet_id'] : null;
    return [
        'start_at' => $from, 'end_at' => $until, 'services' => $services,
        'preferred_vet_id' => $preferredVetId, 'provisional_vet_id' => $vetId,
        'used_alternative' => $preferredVetId !== null && $preferredVetId !== $vetId,
    ];
}
