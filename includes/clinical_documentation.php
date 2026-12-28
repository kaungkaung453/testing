<?php
require_once __DIR__ . '/availability.php';

// Callers supply records keyed by appt_id from their authorized visit or
// ownership query. Writers lock the medical record first, then these lists.
function withClinicalDocuments(PDO $pdo, array $records, bool $lock = false): array
{
    if (!$records) {
        return [];
    }
    $keys = array_column($records, 'appt_id', 'record_id');
    $ids = array_keys($keys);
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $suffix = $lock ? ' FOR UPDATE' : '';
    $link = hasVaccinationSnapshots($pdo) ? ', appointment_service_id' : '';
    $queries = [
        'prescriptions' => "SELECT prescription_id, record_id, medication_name, dosage, frequency, duration, instructions
            FROM prescriptions WHERE record_id IN ($marks) ORDER BY prescription_id",
        'vaccinations' => "SELECT vaccination_id, record_id, vaccine_name, administered_at, next_due_date$link
            FROM vaccinations WHERE record_id IN ($marks) ORDER BY vaccination_id",
    ];
    foreach ($queries as $list => $sql) {
        foreach (bookingQuery($pdo, $sql . $suffix, $ids) as $row) {
            $records[$keys[$row['record_id']]][$list][] = $row;
        }
    }
    return $records;
}

function documentationText(mixed $value, string $label, ?int $limit = null): ?string
{
    if (!is_string($value) || strlen($value) > 65535 || str_contains($value, "\0")
        || !mb_check_encoding($value, 'UTF-8')) {
        throw new BookingUnavailable("Invalid or oversized $label.");
    }
    $text = preg_replace('/^[\s\p{Cf}]+|[\s\p{Cf}]+$/u', '', $value);
    if ($text === null) {
        throw new BookingUnavailable("Unable to validate $label.");
    }
    if ($limit !== null && ($text === '' || mb_strlen($text, 'UTF-8') > $limit)) {
        throw new BookingUnavailable("Enter $label using 1 to $limit characters.");
    }
    return $text === '' ? null : $text;
}

function vaccinationDate(mixed $value): string
{
    if (!is_string($value) || !preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
        || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
        throw new BookingUnavailable('Enter a valid vaccination date in YYYY-MM-DD format.');
    }
    return $value;
}

function documentationFields(string $kind, array $data): array
{
    if ($kind === 'prescription') {
        return [
            'medication_name' => documentationText($data['medication_name'] ?? null, 'medication name', 150),
            'dosage' => documentationText($data['dosage'] ?? null, 'dosage', 120),
            'frequency' => documentationText($data['frequency'] ?? null, 'frequency', 120),
            'duration' => documentationText($data['duration'] ?? null, 'duration', 120),
            'instructions' => documentationText($data['instructions'] ?? '', 'instructions'),
        ];
    }
    if ($kind !== 'vaccination') {
        throw new BookingUnavailable('Invalid documentation type.');
    }
    $given = vaccinationDate($data['administered_at'] ?? null);
    if ($given > date('Y-m-d')) {
        throw new BookingUnavailable('The administration date cannot be in the future.');
    }
    $due = $data['next_due_date'] ?? '';
    if ($due !== '' && vaccinationDate($due) <= $given) {
        throw new BookingUnavailable('The next due date must be after the administration date.');
    }
    return [
        'vaccine_name' => documentationText($data['vaccine_name'] ?? null, 'vaccine name', 120),
        'administered_at' => $given,
        'next_due_date' => $due === '' ? null : $due,
    ];
}

// Validate saved rows again on finalization, including records created outside
// this interface. A prescription is never required.
function documentationIssue(?array $record): ?string
{
    try {
        foreach ($record['prescriptions'] ?? [] as $row) {
            documentationFields('prescription', $row);
        }
        foreach ($record['vaccinations'] ?? [] as $row) {
            documentationFields('vaccination', $row);
        }
    } catch (BookingUnavailable $e) {
        return $e->getMessage();
    }
    return null;
}

// Both approval paths use the same locked appointment service IDs. An extra
// dose on one service cannot satisfy the requirement for a different service.
function completedVaccinationServices(array $services, int $vetId): array
{
    $eligible = [];
    foreach ($services as $s) {
        if ($s['requires_vet'] && $s['status'] === 'Completed' && $s['completed_by'] === $vetId
            && ($s['is_vaccination'] ?? null) === 1) {
            $eligible[$s['id']] = $s;
        }
    }
    return $eligible;
}

function clinicalFinalizationIssue(array $services, int $vetId, ?array $record, bool $migrated): ?string
{
    $completed = false;
    $legacyHold = false;
    foreach ($services as $item) {
        if (!$item['requires_vet'] || $item['status'] === 'Cancelled') {
            continue;
        }
        if ($item['status'] !== 'Completed') {
            return 'Complete or cancel all clinical services before finalizing.';
        }
        if ($item['completed_by'] !== $vetId) {
            return 'Clinical work must be completed by the assigned veterinarian.';
        }
        if ($migrated) {
            if (!in_array($item['is_vaccination'] ?? null, [0, 1], true)) {
                return 'An administrator must review the unresolved vaccination classification before finalization.';
            }
        } elseif ($item['category'] === 'Vaccination' || stripos($item['service_name'], 'vaccin') !== false) {
            // Only the original v2 schema needs the pre-migration hold.
            $legacyHold = true;
        }
        $completed = true;
    }
    if (!$completed) {
        return 'At least one clinical service must be completed before finalizing.';
    }
    if ($issue = documentationIssue($record)) {
        return $issue;
    }
    if (!$migrated) {
        return $legacyHold || !empty($record['vaccinations'])
            ? 'Vaccination visits cannot be finalized until the database upgrade.' : null;
    }
    $eligible = completedVaccinationServices($services, $vetId);
    $missing = $eligible;
    foreach ($record['vaccinations'] ?? [] as $dose) {
        $id = $dose['appointment_service_id'] ?? null;
        if (!isset($eligible[$id]) || $dose['record_id'] !== $record['record_id']) {
            return 'Review the vaccination entries. Each dose must link to a completed vaccination service on this visit.';
        }
        unset($missing[$id]);
    }
    return $missing ? 'Add vaccination documentation for each completed vaccination service. Missing service IDs: '
        . implode(', ', array_keys($missing)) . '.' : null;
}
