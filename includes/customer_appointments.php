<?php
require_once __DIR__ . '/booking.php';

function customerCanCancel(string $status): bool
{
    return in_array($status, ['Pending', 'Confirmed'], true);
}

function customerAppointments(PDO $pdo): array
{
    // One consistent view. The unique active_service_id excludes released and
    // superseded reservations, so a reassignment cannot multiply a service price.
    $rows = bookingQuery($pdo, "
        SELECT a.appt_id, a.start_at, a.end_at, a.status, a.customer_notes,
               p.name AS pet_name, p.species, p.breed,
               assigned.full_name AS assigned_vet, preferred.full_name AS preferred_vet,
               provisional.full_name AS provisional_vet,
               s.id, s.service_name, s.duration_minutes, s.unit_price, s.requires_vet,
               s.status AS service_status, s.start_at AS service_start, s.end_at AS service_end,
               SUM(CASE WHEN a.status = 'Cancelled' OR s.status = 'Cancelled' THEN 0
                        ELSE COALESCE(s.unit_price, 0) END) OVER (PARTITION BY a.appt_id) AS estimate
        FROM appointments a
        JOIN pets p ON p.pet_id = a.pet_id AND p.owner_id = a.customer_id
        LEFT JOIN users assigned ON assigned.user_id = a.vet_id
        LEFT JOIN users preferred ON preferred.user_id = a.preferred_vet_id
        LEFT JOIN appointment_services s ON s.appt_id = a.appt_id
        LEFT JOIN resource_reservations r ON r.active_service_id = s.id
            AND a.status = 'Pending' AND s.requires_vet = 1 AND s.status <> 'Cancelled'
        LEFT JOIN service_resources resource ON resource.resource_id = r.resource_id
        LEFT JOIN users provisional ON provisional.user_id = resource.vet_id
        WHERE a.customer_id = ?
        ORDER BY a.start_at DESC, a.appt_id DESC, s.start_at, s.id", [(int) $_SESSION['user_id']]);

    $appointments = [];
    foreach ($rows as $row) {
        $id = $row['appt_id'];
        $appointments[$id] ??= $row + ['services' => [], 'clinical' => false];
        if ($row['id'] !== null) {
            $appointments[$id]['services'][] = $row;
            $appointments[$id]['clinical'] = $appointments[$id]['clinical'] || $row['requires_vet'];
            $appointments[$id]['provisional_vet'] ??= $row['provisional_vet'];
        }
    }
    return $appointments;
}

function cancelCustomerAppointment(PDO $pdo, int $apptId): void
{
    requireRole('customer');
    verifyCsrf();
    $customerId = (int) $_SESSION['user_id'];
    if ($pdo->inTransaction()) {
        throw new LogicException('Cancellation must own its transaction.');
    }

    $unavailable = 'This appointment is no longer available for cancellation.';
    $reason = 'Cancelled by customer';
    try {
        $pdo->beginTransaction();
        $customer = bookingQuery($pdo, "SELECT user_id FROM users
            WHERE user_id = ? AND role = 'customer' AND status = 'active' LOCK IN SHARE MODE",
            [$customerId])->fetchColumn();

        // Discovery only. As in booking.php, lock the pet before the resources
        // and the appointment afterwards. Archived pets can still have bookings.
        $visit = bookingQuery($pdo, 'SELECT pet_id, start_at, WEEKDAY(start_at) + 1 AS day_number
            FROM appointments WHERE appt_id = ? AND customer_id = ?', [$apptId, $customerId])->fetch();
        if (!$customer || !$visit || !bookingQuery($pdo, 'SELECT pet_id FROM pets
            WHERE pet_id = ? AND owner_id = ? FOR UPDATE', [$visit['pet_id'], $customerId])->fetchColumn()) {
            throw new BookingUnavailable($unavailable);
        }

        $itemsSql = 'SELECT s.id, s.service_id, s.status, r.reservation_id, r.resource_id
            FROM appointment_services s
            LEFT JOIN resource_reservations r ON r.active_service_id = s.id
            WHERE s.appt_id = ? ORDER BY s.id';
        $items = bookingQuery($pdo, $itemsSql, [$apptId])->fetchAll();
        $serviceIds = array_column($items, 'service_id');
        sort($serviceIds, SORT_NUMERIC);
        foreach ($serviceIds as $id) {
            bookingQuery($pdo, 'SELECT service_id FROM services WHERE service_id = ? LOCK IN SHARE MODE', [$id]);
        }
        bookingQuery($pdo, 'SELECT weekday FROM clinic_settings WHERE weekday = ? LOCK IN SHARE MODE',
            [$visit['day_number']]);

        // Only existing allocations are affected. Never filter out inactive resources.
        $resourceIds = array_unique(array_filter(array_column($items, 'resource_id')));
        sort($resourceIds, SORT_NUMERIC);
        foreach ($resourceIds as $id) {
            bookingQuery($pdo, 'SELECT resource_id FROM service_resources WHERE resource_id = ? FOR UPDATE', [$id]);
        }

        $status = bookingQuery($pdo, 'SELECT status FROM appointments
            WHERE appt_id = ? AND customer_id = ? AND pet_id = ? AND start_at = ? FOR UPDATE',
            [$apptId, $customerId, $visit['pet_id'], $visit['start_at']])->fetchColumn();
        if (!$status || !customerCanCancel($status)) {
            throw new BookingUnavailable($unavailable);
        }

        // A current read must match the discovered lock set. Never acquire an
        // additional resource out of order or overwrite work already started.
        $current = bookingQuery($pdo, $itemsSql . ' FOR UPDATE', [$apptId])->fetchAll();
        if ($current !== $items) {
            throw new BookingUnavailable('Your appointment changed. Please review it and try again.');
        }
        foreach ($current as $item) {
            if (!in_array($item['status'], ['Pending', 'Cancelled'], true)) {
                throw new BookingUnavailable($unavailable);
            }
        }

        $changed = bookingQuery($pdo, "UPDATE appointments SET status = 'Cancelled'
            WHERE appt_id = ? AND customer_id = ? AND status = ?", [$apptId, $customerId, $status]);
        if ($changed->rowCount() !== 1) {
            throw new BookingUnavailable($unavailable);
        }
        bookingQuery($pdo, "UPDATE appointment_services SET status = 'Cancelled', cancellation_reason = ?
            WHERE appt_id = ? AND status = 'Pending'", [$reason, $apptId]);
        foreach ($current as $item) {
            if ($item['reservation_id'] !== null) {
                $release = bookingQuery($pdo, 'UPDATE resource_reservations SET released_at = CURRENT_TIMESTAMP
                    WHERE reservation_id = ? AND released_at IS NULL', [$item['reservation_id']]);
                if ($release->rowCount() !== 1) {
                    throw new BookingUnavailable($unavailable);
                }
            }
        }
        bookingQuery($pdo, "INSERT INTO appointment_status_history
            (appt_id, old_status, new_status, changed_by, reason) VALUES (?, ?, 'Cancelled', ?, ?)",
            [$apptId, $status, $customerId, $reason]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof BookingUnavailable) {
            throw $e;
        }
        logPawCareError('Customer cancellation failed', $e);
        throw new BookingUnavailable('Could not cancel your appointment. Please try again later.');
    }
}
