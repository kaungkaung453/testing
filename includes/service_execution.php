<?php
require_once __DIR__ . '/admin_appointments.php';

const SERVICE_TRANSITIONS = [
    'Pending' => ['In progress', 'Cancelled'],
    'In progress' => ['Completed', 'Cancelled'],
];

// Both roles use the same locks. The ID identifies appointment_services.id,
// not a catalogue service. Only the stored snapshot determines who may act.
function updateAppointmentService(PDO $pdo, int $apptId, int $itemId, string $expected,
    string $target, string $reason = ''): void
{
    requireLogin();
    verifyCsrf();
    $actor = (int) $_SESSION['user_id'];
    $role = $_SESSION['role'];
    $denied = 'You cannot update this service.';
    if (!in_array($role, ['admin', 'vet'], true)) {
        throw new BookingUnavailable($denied);
    }
    if ($apptId < 1 || $apptId > 4294967295 || $itemId < 1 || $itemId > 4294967295
        || !in_array($target, SERVICE_TRANSITIONS[$expected] ?? [], true)) {
        throw new BookingUnavailable('Invalid service transition. Refresh and review the appointment.');
    }
    if ($target === 'Cancelled') {
        if (strlen($reason) > 65535 || str_contains($reason, "\0") || !preg_match('/\p{L}.*\p{L}/us', $reason)) {
            throw new BookingUnavailable('Enter a reason explaining why the service is being cancelled.');
        }
        $reason = trim($reason);
    }
    if ($pdo->inTransaction()) {
        throw new LogicException('Service changes require their own transaction.');
    }

    try {
        $pdo->beginTransaction();
        if (!bookingQuery($pdo, "SELECT user_id FROM users WHERE user_id = ? AND role = ?
            AND status = 'active' LOCK IN SHARE MODE", [$actor, $role])->fetchColumn()) {
            throw new BookingUnavailable($denied);
        }
        // Lock the pet and all existing resources in booking order, then use
        // the current appointment, services and reservations returned under lock.
        [$visit, $items] = lockAdminVisit($pdo, $apptId, null);
        $item = array_column($items, null, 'id')[$itemId] ?? null;
        if (!$item || ($item['requires_vet']
            ? $role !== 'vet' || $visit['vet_id'] !== $actor
            : $role !== 'admin')) {
            throw new BookingUnavailable($denied);
        }
        if ($visit['status'] !== 'In progress') {
            throw new BookingUnavailable('Services can only be changed while the appointment is in progress.');
        }
        if ($item['status'] !== $expected) {
            throw new BookingUnavailable('The service changed. Refresh and review its current status.');
        }

        // The parent visit owns reservation release, status history and closure.
        $where = ' WHERE id = ? AND appt_id = ? AND status = ?';
        $keys = [$itemId, $apptId, $expected];
        $changed = match ($target) {
            'In progress' => bookingQuery($pdo, "UPDATE appointment_services SET status = 'In progress'" . $where, $keys),
            'Completed' => bookingQuery($pdo, "UPDATE appointment_services SET status = 'Completed',
                completed_by = ?, completed_at = CURRENT_TIMESTAMP" . $where, [$actor, ...$keys]),
            'Cancelled' => bookingQuery($pdo, "UPDATE appointment_services SET status = 'Cancelled',
                cancellation_reason = ?" . $where, [$reason, ...$keys]),
        };
        if ($changed->rowCount() !== 1) {
            throw new BookingUnavailable('The service changed. Refresh and review its current status.');
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof BookingUnavailable) {
            throw $e;
        }
        logPawCareError('Service update failed', $e);
        throw new BookingUnavailable('Could not save the service change. Please refresh and try again.');
    }
}
