<?php

// Is this vet working and free for the whole time?
// Times are text like '2026-12-28 09:00:00'.
function isVetFree(PDO $pdo, int $vetId, string $startAt, string $endAt): bool
{
    // 1. One row of working hours must cover the whole time
    $stmt = $pdo->prepare('
        SELECT COUNT(*)
        FROM vet_schedules
        WHERE vet_id = ? AND start_at <= ? AND end_at >= ?
    ');
    $stmt->execute([$vetId, $startAt, $endAt]);

    if ((int) $stmt->fetchColumn() === 0) {
        return false;
    }

    // 2. Reservations use the vet's resource_id, which is not the same as the user id
    $stmt = $pdo->prepare('
        SELECT resource_id
        FROM service_resources
        WHERE vet_id = ? AND is_active = 1
    ');
    $stmt->execute([$vetId]);
    $resourceId = $stmt->fetchColumn();

    if ($resourceId === false) {
        return false;
    }

    // 3. Look for a reservation that overlaps. Two times overlap when the old one
    //    starts before the new one ends, and ends after the new one starts.
    //    Released reservations no longer count.
    $stmt = $pdo->prepare('
        SELECT COUNT(*)
        FROM resource_reservations
        WHERE resource_id = ?
          AND released_at IS NULL
          AND start_at < ?
          AND end_at > ?
    ');
    $stmt->execute([$resourceId, $endAt, $startAt]);

    return (int) $stmt->fetchColumn() === 0;
}
