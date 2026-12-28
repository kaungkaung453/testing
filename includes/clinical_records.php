<?php
require_once __DIR__ . '/service_execution.php';
require_once __DIR__ . '/clinical_documentation.php';

const CLINICAL_STALE = 'The visit, record, documentation or pet weight changed. Review the latest values before saving again.';

function vetAppointments(PDO $pdo): array
{
    requireRole('vet');
    $migrated = hasVaccinationSnapshots($pdo);
    $classification = $migrated ? 's.is_vaccination' : 't.category';
    $catalogue = $migrated ? '' : 'JOIN services t ON t.service_id = s.service_id';
    $rows = bookingQuery($pdo, "
        SELECT a.appt_id, a.vet_id, a.pet_id, a.start_at, a.end_at, a.status, a.customer_notes,
               p.name AS pet, p.species, p.breed, p.gender, p.dob, p.weight_kg AS pet_weight,
               c.full_name AS owner_name, c.phone, s.id, s.service_name, s.unit_price,
               s.start_at AS service_start, s.end_at AS service_end, s.duration_minutes,
               s.requires_vet, s.status AS service_status, s.completed_by, s.cancellation_reason, $classification
        FROM appointments a
        JOIN users v ON v.user_id = a.vet_id AND v.role = 'vet' AND v.status = 'active'
        JOIN pets p ON p.pet_id = a.pet_id AND p.owner_id = a.customer_id
        JOIN users c ON c.user_id = a.customer_id
        JOIN appointment_services s ON s.appt_id = a.appt_id
        $catalogue
        WHERE a.vet_id = ?
        ORDER BY CASE a.status WHEN 'In progress' THEN 1 WHEN 'Checked in' THEN 2
                 WHEN 'Confirmed' THEN 3 ELSE 4 END,
                 CASE WHEN a.status = 'Confirmed' THEN a.start_at END,
                 a.start_at DESC, a.appt_id DESC, s.start_at, s.id", [(int) $_SESSION['user_id']]);
    $visits = [];
    foreach ($rows as $row) {
        $id = $row['appt_id'];
        $visits[$id] ??= $row + ['services' => []];
        $visits[$id]['services'][$row['id']] = [
            'id' => $row['id'], 'status' => $row['service_status'], 'requires_vet' => $row['requires_vet'],
            'service_name' => $row['service_name'], 'unit_price' => $row['unit_price'],
            'start_at' => $row['service_start'], 'end_at' => $row['service_end'],
            'duration_minutes' => $row['duration_minutes'],
            'is_vaccination' => $row['is_vaccination'] ?? null, 'category' => $row['category'] ?? null,
            'completed_by' => $row['completed_by'], 'cancellation_reason' => $row['cancellation_reason'],
        ];
    }
    return $visits;
}

// Resolve the patient from a current assignment. A past visit alone does not
// grant access to the patient's other records. Never accept a browser pet ID.
function vetClinicalRecords(PDO $pdo, int $apptId): array
{
    requireRole('vet');
    $records = bookingQuery($pdo, "
        SELECT m.*, author.full_name AS author
        FROM appointments a
        JOIN users v ON v.user_id = a.vet_id AND v.role = 'vet' AND v.status = 'active'
        JOIN appointments prior ON prior.pet_id = a.pet_id AND prior.customer_id = a.customer_id
        JOIN medical_records m ON m.appt_id = prior.appt_id AND m.vet_id = prior.vet_id
        JOIN users author ON author.user_id = m.vet_id
        WHERE a.appt_id = ? AND a.vet_id = ?
          AND ((prior.appt_id = a.appt_id AND (m.finalised_at IS NOT NULL OR a.status = 'In progress'))
            OR (prior.appt_id <> a.appt_id AND a.status IN ('Confirmed','Checked in','In progress')
                AND m.finalised_at IS NOT NULL AND EXISTS (
                    SELECT 1 FROM appointment_services s WHERE s.appt_id = a.appt_id
                    AND s.requires_vet = 1 AND s.status <> 'Cancelled')))
        ORDER BY m.exam_date DESC, m.record_id DESC", [$apptId, (int) $_SESSION['user_id']]);
    return withClinicalDocuments($pdo, array_column($records->fetchAll(), null, 'appt_id'));
}

// The schema has no record revision column. Compare the displayed state to a
// fresh locking read, including the absence of a record on first save.
function clinicalRecordVersion(array $visit, ?array $record): string
{
    unset($record['author']);
    $clinical = [];
    foreach ($visit['services'] as $item) {
        if ($item['requires_vet']) {
            $clinical[$item['id']] = [$item['status'], $item['completed_by'], $item['is_vaccination'] ?? null];
        }
    }
    return hash('sha256', serialize([
        $visit['appt_id'], $visit['vet_id'], $visit['pet_id'], $visit['pet_weight'], $clinical, $record,
    ]));
}

function clinicalInput(array $input, bool $finalize): array
{
    $data = [];
    foreach (['weight_kg', 'temperature_c', 'heart_rate', 'respiratory_rate',
              'symptoms', 'diagnosis', 'treatment', 'clinical_notes'] as $field) {
        $value = $input[$field] ?? null;
        if (!is_string($value) || strlen($value) > 65535 || str_contains($value, "\0")
            || !preg_match('//u', $value)) {
            throw new BookingUnavailable('Invalid or incomplete examination form. Review all fields.');
        }
        $data[$field] = preg_replace('/^[\s\p{Cf}]+|[\s\p{Cf}]+$/u', '', $value);
        if ($data[$field] === null) {
            throw new BookingUnavailable('Unable to validate the examination fields. Review the entered text.');
        }
    }
    $weight = $data['weight_kg'];
    if ($weight !== '' && (!preg_match('/^[0-9]{1,5}(?:\.[0-9]{1,2})?$/D', $weight)
        || !preg_match('/[1-9]/', $weight))) {
        throw new BookingUnavailable('Enter a weight from 0.01 to 99999.99 kg with up to two decimal places.');
    }
    if ($data['temperature_c'] !== '' && !preg_match('/^-?[0-9]{1,3}(?:\.[0-9])?$/D', $data['temperature_c'])) {
        throw new BookingUnavailable('Temperature must fit three digits and one decimal place.');
    }
    foreach (['heart_rate', 'respiratory_rate'] as $field) {
        if ($data[$field] !== '' && (!preg_match('/^[0-9]{1,5}$/D', $data[$field]) || (int) $data[$field] > 65535)) {
            throw new BookingUnavailable('Heart and respiratory rates must be whole numbers from 0 to 65535.');
        }
    }
    if ($finalize && ($data['diagnosis'] === '' || $data['treatment'] === '')) {
        throw new BookingUnavailable('Enter both diagnosis and treatment before finalizing.');
    }
    // Drafts use empty strings for the two NOT NULL fields, never invented findings.
    foreach ($data as $key => $value) {
        if ($value === '' && !in_array($key, ['diagnosis', 'treatment'], true)) {
            $data[$key] = null;
        }
    }
    return $data;
}

// One transaction per submission. The appointment lock serializes first saves
// even when no medical_records row exists yet. Never mutate the visit here.
function editClinicalDraft(PDO $pdo, int $apptId, string $expected, callable $write): void
{
    requireRole('vet');
    verifyCsrf();
    $vet = (int) $_SESSION['user_id'];
    if ($apptId < 1 || $apptId > 4294967295 || !preg_match('/^[a-f0-9]{64}$/D', $expected)) {
        throw new BookingUnavailable('Invalid examination request. Refresh the appointment.');
    }
    if ($pdo->inTransaction()) {
        throw new LogicException('Clinical changes require their own transaction.');
    }

    try {
        $pdo->beginTransaction();
        $denied = 'This appointment is unavailable for clinical editing.';
        if (!bookingQuery($pdo, "SELECT user_id FROM users WHERE user_id = ?
            AND role = 'vet' AND status = 'active' LOCK IN SHARE MODE", [$vet])->fetchColumn()) {
            throw new BookingUnavailable($denied);
        }

        // Reuse booking order through the resources, appointment, service and
        // reservation locks. Discovery is never used for authorization.
        [$visit, $items] = lockAdminVisit($pdo, $apptId, null);
        $clinical = array_filter($items, fn($s) => $s['requires_vet']);
        if ($visit['vet_id'] !== $vet || $visit['status'] !== 'In progress' || !$clinical) {
            throw new BookingUnavailable($denied);
        }

        // Pet and catalogue rows have already been locked by lockAdminVisit().
        $visit['pet_weight'] = bookingQuery($pdo, 'SELECT weight_kg FROM pets WHERE pet_id = ? FOR UPDATE',
            [$visit['pet_id']])->fetchColumn();
        $record = bookingQuery($pdo, 'SELECT * FROM medical_records WHERE appt_id = ? FOR UPDATE',
            [$apptId])->fetch() ?: null;
        if ($record && $record['vet_id'] !== $vet) {
            throw new BookingUnavailable($denied);
        }
        if ($record && $record['finalised_at'] !== null) {
            throw new BookingUnavailable('This medical record has been finalized and is read-only.');
        }
        $visit['services'] = $items;
        if ($record) {
            $record = withClinicalDocuments($pdo, [$apptId => $record], true)[$apptId];
        }
        if (!hash_equals(clinicalRecordVersion($visit, $record), $expected)) {
            throw new BookingUnavailable(CLINICAL_STALE);
        }

        $write($visit, $record, $clinical);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof BookingUnavailable) {
            throw $e;
        }
        logPawCareError('Clinical record save failed', $e);
        throw new BookingUnavailable('Could not save the medical record. Refresh and try again.');
    }
}

function saveClinicalRecord(PDO $pdo, int $apptId, string $expected, array $input,
    bool $finalize, bool $updatePetWeight): void
{
    editClinicalDraft($pdo, $apptId, $expected, static function (array $visit, ?array $record, array $clinical)
        use ($pdo, $apptId, $input, $finalize, $updatePetWeight): void {
        $vet = $visit['vet_id'];
        $fields = clinicalInput($input, $finalize);
        if ($updatePetWeight && $fields['weight_kg'] === null) {
            throw new BookingUnavailable('Enter the measured weight to update the pet profile.');
        }
        if ($finalize) {
            $migrated = hasVaccinationSnapshots($pdo);
            $details = $migrated ? $clinical : bookingQuery($pdo, 'SELECT s.service_name, s.status, s.requires_vet, s.completed_by, t.category
                FROM appointment_services s JOIN services t ON t.service_id = s.service_id
                WHERE s.appt_id = ? AND s.requires_vet = 1 ORDER BY s.start_at, s.id LOCK IN SHARE MODE',
                [$apptId])->fetchAll();
            if (count($details) !== count($clinical)) {
                throw new BookingUnavailable('Unable to verify the clinical services.');
            }
            $issue = clinicalFinalizationIssue($details, $vet, $record, $migrated);
            if ($issue !== null) {
                throw new BookingUnavailable($issue);
            }
        }

        $params = $fields + ['appt' => $apptId, 'vet' => $vet, 'finalize' => (int) $finalize];
        if (!$record) {
            unset($params['finalize']);
            bookingQuery($pdo, 'INSERT INTO medical_records
                (appt_id, vet_id, exam_date, weight_kg, temperature_c, heart_rate, respiratory_rate,
                 symptoms, diagnosis, treatment, clinical_notes)
                VALUES (:appt, :vet, CURRENT_DATE, :weight_kg, :temperature_c, :heart_rate, :respiratory_rate,
                 :symptoms, :diagnosis, :treatment, :clinical_notes)', $params);
            if ($finalize && bookingQuery($pdo, 'UPDATE medical_records SET finalised_at=CURRENT_TIMESTAMP
                WHERE record_id=? AND appt_id=? AND vet_id=? AND finalised_at IS NULL',
                [$pdo->lastInsertId(), $apptId, $vet])->rowCount() !== 1) {
                throw new BookingUnavailable(CLINICAL_STALE);
            }
        } else {
            bookingQuery($pdo, 'UPDATE medical_records SET
                weight_kg = :weight_kg, temperature_c = :temperature_c, heart_rate = :heart_rate,
                respiratory_rate = :respiratory_rate, symptoms = :symptoms, diagnosis = :diagnosis,
                treatment = :treatment, clinical_notes = :clinical_notes,
                finalised_at = IF(:finalize, CURRENT_TIMESTAMP, NULL)
                WHERE record_id = :record AND appt_id = :appt AND vet_id = :vet AND finalised_at IS NULL',
                $params + ['record' => $record['record_id']]);
        }
        if ($updatePetWeight) {
            bookingQuery($pdo, 'UPDATE pets SET weight_kg = ? WHERE pet_id = ? AND owner_id = ?',
                [$fields['weight_kg'], $visit['pet_id'], $visit['customer_id']]);
        }
    });
}

function saveClinicalDocumentation(PDO $pdo, int $apptId, string $expected, string $kind,
    string $action, ?int $entryId, array $input): void
{
    editClinicalDraft($pdo, $apptId, $expected, static function (array $visit, ?array $record)
        use ($pdo, $kind, $action, $entryId, $input): void {
        if (!$record) {
            throw new BookingUnavailable('Save the examination draft before adding documentation.');
        }
        // Identifiers come exclusively from this allowlist and the validated
        // field map. Browser IDs are matched against the locked parent list.
        [$table, $key] = match ($kind) {
            'prescription' => ['prescriptions', 'prescription_id'],
            'vaccination' => ['vaccinations', 'vaccination_id'],
            default => throw new BookingUnavailable('Invalid documentation type.'),
        };
        if (!in_array($action, ['add', 'edit', 'remove'], true)
            || ($action === 'add') !== ($entryId === null)
            || ($entryId !== null && !in_array($entryId, array_column($record[$table] ?? [], $key), true))) {
            throw new BookingUnavailable('Invalid documentation entry. Refresh and review this visit.');
        }
        $linked = $kind === 'vaccination' && hasVaccinationSnapshots($pdo);
        if ($linked && $entryId !== null) {
            $existing = array_column($record[$table], null, $key)[$entryId];
            if ($existing['appointment_service_id'] === null) {
                throw new BookingUnavailable('Historical vaccinations without a verified link are read-only.');
            }
        }
        $where = " WHERE record_id = ? AND $key = ?";
        $ids = [$record['record_id'], $entryId];
        if ($action === 'remove') {
            bookingQuery($pdo, "DELETE FROM $table" . $where, $ids);
            return;
        }
        $fields = documentationFields($kind, $input);
        if ($linked) {
            $item = $input['vaccination_service_id'] ?? null;
            $eligible = completedVaccinationServices($visit['services'], $visit['vet_id']);
            if (!is_string($item) || !preg_match('/^[1-9][0-9]{0,9}$/D', $item) || !isset($eligible[$item])) {
                throw new BookingUnavailable('Choose a completed vaccination service on this appointment.');
            }
            $fields['appointment_service_id'] = (int) $item;
        }
        $columns = array_keys($fields);
        if ($action === 'add') {
            $names = implode(', ', $columns);
            $marks = implode(', ', array_fill(0, count($fields), '?'));
            bookingQuery($pdo, "INSERT INTO $table (record_id, $names) VALUES (?, $marks)",
                [$record['record_id'], ...array_values($fields)]);
        } else {
            $set = implode(' = ?, ', $columns) . ' = ?';
            bookingQuery($pdo, "UPDATE $table SET $set" . $where, [...array_values($fields), ...$ids]);
        }
    });
}
