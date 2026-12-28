<?php

require_once __DIR__ . '/availability.php';
require_once __DIR__ . '/auth_guard.php';
require_once __DIR__ . '/csrf.php';

/**
 * Call from a customer POST with normalized integer IDs and a local Y-m-d H:i slot.
 * Returns the committed plan plus appt_id. BookingUnavailable messages are safe to
 * show escaped. A preview from planBooking() must never be submitted as authority.
 *
 * Writer protocol (including cancellation, reassignment and rescheduling):
 * begin before current reads. Lock customer shared, pets exclusive, services and
 * clinic hours shared, ascending primary keys within each group. Discover candidate
 * IDs without locks. Include existing reservations' resource IDs even if inactive.
 * Lock the union of old and candidate resources one primary key at a time, ascending,
 * before checking conflicts, even if no reservations exist. If more IDs are needed,
 * roll back and rediscover in a new transaction. Never allocate from the snapshot.
 * Use current reads for resource eligibility, appointments, vet accounts, schedules
 * and reservations. Hold locks through all writes and commit or rollback.
 * UNIQUE(active_service_id) alone cannot prevent overlapping resource intervals.
 */
function createBooking(PDO $pdo, int $petId, array $serviceIds, string $slot,
    ?int $preferredVetId = null, string $notes = ''): array
{
    requireRole('customer');
    verifyCsrf();
    $customerId = (int) $_SESSION['user_id'];
    $notes = trim($notes, " \t\r\n");
    if (strlen($notes) > 65535 || str_contains($notes, "\0") || !preg_match('//u', $notes)) {
        throw new BookingUnavailable('Invalid appointment notes.');
    }
    if ($pdo->inTransaction()) {
        throw new LogicException('Booking must own its transaction.');
    }

    try {
        $pdo->beginTransaction();
        $plan = planBooking($pdo, $customerId, $petId, $serviceIds, $slot, $preferredVetId, true);
        bookingStart($slot); // Lock waits may have consumed the remaining lead time.
        bookingQuery($pdo, "INSERT INTO appointments
            (customer_id, pet_id, preferred_vet_id, start_at, end_at, customer_notes)
            VALUES (?, ?, ?, ?, ?, ?)", [
            $customerId, $petId, $plan['preferred_vet_id'], $plan['start_at'], $plan['end_at'],
            $notes === '' ? null : $notes,
        ]);
        $apptId = (int) $pdo->lastInsertId();
        $migrated = hasVaccinationSnapshots($pdo);
        $column = $migrated ? ', is_vaccination' : '';
        $parameter = $migrated ? ', ?' : '';
        $insertService = $pdo->prepare("INSERT INTO appointment_services
            (appt_id, service_id, service_name, unit_price, duration_minutes, requires_vet,
             resource_type, start_at, end_at$column)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?$parameter)");
        $reserve = $pdo->prepare('INSERT INTO resource_reservations
            (appointment_service_id, resource_id, start_at, end_at) VALUES (?, ?, ?, ?)');

        foreach ($plan['services'] as $s) {
            $insertService->execute([
                $apptId, $s['service_id'], $s['service_name'], $s['unit_price'], $s['duration_minutes'],
                $s['requires_vet'], $s['resource_type'], $s['start_at'], $s['end_at'],
                ...($migrated ? [$s['is_vaccination']] : []),
            ]);
            $reserve->execute([$pdo->lastInsertId(), $s['resource_id'], $s['start_at'], $s['end_at']]);
        }
        bookingQuery($pdo, "INSERT INTO appointment_status_history
            (appt_id, old_status, new_status, changed_by) VALUES (?, NULL, 'Pending', ?)",
            [$apptId, $customerId]);
        $pdo->commit();
        return ['appt_id' => $apptId] + $plan;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($error instanceof BookingUnavailable) {
            throw $error;
        }
        logPawCareError('Booking failed', $error);
        throw new BookingUnavailable('Could not save the appointment. Please try again later.');
    }
}
