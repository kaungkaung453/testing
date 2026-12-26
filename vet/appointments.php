<?php
$pageTitle = 'Vet Appointments & Examinations';
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/csrf.php';
requireRole('vet');

$vetId = (int) $_SESSION['user_id'];
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    foreach ($_POST as $field => $value) {
        if (!is_string($value) || str_contains($value, "\0")) {
            http_response_code(400);
            exit('Invalid form data. Please check your entries and try again.');
        }
    }
    $action = $_POST['action'] ?? '';
    if (!in_array($action, ['save_exam'], true)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }
    $rawId = $_POST['appt_id'] ?? '';
    if (!(preg_match('/^[1-9][0-9]{0,9}$/D', $rawId) && $rawId <= 4294967295)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }

    $apptId = (int) $rawId;
    $weightRaw = trim($_POST['weight_kg'] ?? '');
    $symptoms = trim($_POST['symptoms'] ?? '');
    $diagnosis = trim($_POST['diagnosis'] ?? '');
    $treatment = trim($_POST['treatment'] ?? '');
    $vaccineName = trim($_POST['vaccine_name'] ?? '');
    $nextVaxDateRaw = trim($_POST['next_vaccination_date'] ?? '');

    // Verify appointment is assigned to this vet
    $verifyStmt = $pdo->prepare("
        SELECT appt_id, pet_id, status
        FROM appointments
        WHERE appt_id = :appt_id AND vet_id = :vet_id
        LIMIT 1
    ");
    $verifyStmt->execute([
        'appt_id' => $apptId,
        'vet_id'  => $vetId,
    ]);
    $appt = $verifyStmt->fetch();

    if (!$appt) {
        $error = 'Appointment not found or not assigned to you.';
    } elseif ($appt['status'] === 'Cancelled') {
        $error = 'Cannot record an examination for a cancelled appointment.';
    } elseif ($diagnosis === '' || $treatment === '') {
        $error = 'Diagnosis and treatment are required to complete an examination.';
    } else {
        $weightKg = null;
        if ($weightRaw !== '') {
            if (!is_numeric($weightRaw) || round((float) $weightRaw, 2) <= 0 || round((float) $weightRaw, 2) > 99999.99) {
                $error = 'Weight must be a valid positive number.';
            } else {
                $weightKg = number_format((float) $weightRaw, 2, '.', '');
            }
        }

        $nextVaxDate = null;
        if ($nextVaxDateRaw !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $nextVaxDateRaw);
            if (!$d || $d->format('Y-m-d') !== $nextVaxDateRaw) {
                $error = 'Next vaccination date must be a valid date.';
            } else {
                $nextVaxDate = $nextVaxDateRaw;
            }
        }

        if ($error === '') {
            try {
                $pdo->beginTransaction();

                $petId = (int) $appt['pet_id'];
                $todayDate = (new DateTime('today'))->format('Y-m-d');

                // Check if a medical record already exists for this appointment
                $existingStmt = $pdo->prepare("SELECT record_id FROM medical_records WHERE appt_id = :appt_id LIMIT 1");
                $existingStmt->execute(['appt_id' => $apptId]);
                $existingRecord = $existingStmt->fetch();

                if ($existingRecord) {
                    $updRec = $pdo->prepare("
                        UPDATE medical_records
                        SET pet_id = :pet_id,
                            vet_id = :vet_id,
                            exam_date = :exam_date,
                            weight_kg = :weight_kg,
                            symptoms = :symptoms,
                            diagnosis = :diagnosis,
                            treatment = :treatment,
                            vaccine_name = :vaccine_name,
                            next_vaccination_date = :next_vaccination_date
                        WHERE appt_id = :appt_id
                    ");
                    $updRec->execute([
                        'pet_id'               => $petId,
                        'vet_id'               => $vetId,
                        'exam_date'            => $todayDate,
                        'weight_kg'            => $weightKg,
                        'symptoms'             => $symptoms !== '' ? $symptoms : null,
                        'diagnosis'            => $diagnosis,
                        'treatment'            => $treatment,
                        'vaccine_name'         => $vaccineName !== '' ? $vaccineName : null,
                        'next_vaccination_date'=> $nextVaxDate,
                        'appt_id'              => $apptId,
                    ]);
                } else {
                    $insRec = $pdo->prepare("
                        INSERT INTO medical_records (
                            appt_id, pet_id, vet_id, exam_date, weight_kg,
                            symptoms, diagnosis, treatment, vaccine_name, next_vaccination_date
                        ) VALUES (
                            :appt_id, :pet_id, :vet_id, :exam_date, :weight_kg,
                            :symptoms, :diagnosis, :treatment, :vaccine_name, :next_vaccination_date
                        )
                    ");
                    $insRec->execute([
                        'appt_id'              => $apptId,
                        'pet_id'               => $petId,
                        'vet_id'               => $vetId,
                        'exam_date'            => $todayDate,
                        'weight_kg'            => $weightKg,
                        'symptoms'             => $symptoms !== '' ? $symptoms : null,
                        'diagnosis'            => $diagnosis,
                        'treatment'            => $treatment,
                        'vaccine_name'         => $vaccineName !== '' ? $vaccineName : null,
                        'next_vaccination_date'=> $nextVaxDate,
                    ]);
                }

                // Update pet's latest weight if recorded
                if ($weightKg !== null) {
                    $updPet = $pdo->prepare("UPDATE pets SET weight_kg = :weight_kg WHERE pet_id = :pet_id");
                    $updPet->execute([
                        'weight_kg' => $weightKg,
                        'pet_id'    => $petId,
                    ]);
                }

                // Mark appointment Completed
                $updAppt = $pdo->prepare("UPDATE appointments SET status = 'Completed' WHERE appt_id = :appt_id AND vet_id = :vet_id");
                $updAppt->execute([
                    'appt_id' => $apptId,
                    'vet_id'  => $vetId,
                ]);

                $pdo->commit();
                $success = 'Examination saved and appointment #' . $apptId . ' marked as Completed.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                logPawCareError('Examination save failed', $e);
                $error = 'Could not save the examination. Please try again later.';
            }
        }
    }
}

// Fetch appointments assigned to this vet
$stmt = $pdo->prepare("
    SELECT
        a.appt_id,
        a.appt_date,
        a.time_slot,
        a.status,
        a.customer_notes,
        p.name AS pet_name,
        p.species AS pet_species,
        p.breed AS pet_breed,
        p.weight_kg AS pet_weight,
        c.full_name AS owner_name,
        mr.symptoms,
        mr.diagnosis,
        mr.treatment,
        mr.vaccine_name,
        mr.next_vaccination_date
    FROM appointments a
    INNER JOIN pets p ON a.pet_id = p.pet_id
    INNER JOIN users c ON a.customer_id = c.user_id
    LEFT JOIN medical_records mr ON a.appt_id = mr.appt_id
    WHERE a.vet_id = :vet_id
    ORDER BY a.appt_date DESC, a.time_slot DESC, a.appt_id DESC
");
$stmt->execute(['vet_id' => $vetId]);
$appointments = $stmt->fetchAll();

$badgeMap = [
    'Pending'   => 'warning text-dark',
    'Confirmed' => 'info text-dark',
    'Completed' => 'success',
    'Cancelled' => 'secondary',
];

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <h3 class="mb-0">Assigned Appointments &amp; Examinations</h3>
</div>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>

<?php if (empty($appointments)): ?>
  <div class="card shadow-sm">
    <div class="card-body p-4 text-center text-muted">
      No appointments assigned to you yet. Once an admin assigns an appointment to your account, it will appear here.
    </div>
  </div>
<?php else: ?>
  <div class="row g-3">
    <?php foreach ($appointments as $row): ?>
      <?php
      $aid = (int) $row['appt_id'];
      $badgeClass = $badgeMap[$row['status']] ?? 'secondary';
      $prefillWeight = $row['pet_weight'] !== null ? $row['pet_weight'] : '';
      ?>
      <div class="col-12">
        <div class="card shadow-sm">
          <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
              <strong>#<?= $aid ?></strong> &middot;
              <span class="fw-semibold"><?= htmlspecialchars($row['appt_date']) ?></span> at
              <span><?= htmlspecialchars($row['time_slot']) ?></span> &middot;
              Pet: <strong><?= htmlspecialchars($row['pet_name']) ?></strong>
              <span class="text-muted">(<?= htmlspecialchars($row['pet_species']) ?><?= !empty($row['pet_breed']) ? ', ' . htmlspecialchars($row['pet_breed']) : '' ?>)</span>
              <span class="text-muted small">&middot; Owner: <?= htmlspecialchars($row['owner_name']) ?></span>
            </div>
            <span class="badge bg-<?= $badgeClass ?>"><?= htmlspecialchars($row['status']) ?></span>
          </div>

          <div class="card-body">
            <?php if (!empty($row['customer_notes'])): ?>
              <p class="small text-muted mb-3"><strong>Owner Notes:</strong> <?= htmlspecialchars($row['customer_notes']) ?></p>
            <?php endif; ?>

            <form method="POST" action="">
              <?= csrfField() ?>
              <input type="hidden" name="action" value="save_exam">
              <input type="hidden" name="appt_id" value="<?= $aid ?>">

              <div class="row g-3">
                <div class="col-md-3">
                  <label class="form-label">Weight (kg)</label>
                  <input type="number" step="0.01" min="0" name="weight_kg" class="form-control" value="<?= htmlspecialchars((string) $prefillWeight) ?>">
                </div>

                <div class="col-md-4">
                  <label class="form-label">Vaccine Administered (optional)</label>
                  <input type="text" name="vaccine_name" class="form-control" placeholder="e.g., Rabies, DHPPiL" value="<?= htmlspecialchars($row['vaccine_name'] ?? '') ?>">
                </div>

                <div class="col-md-5">
                  <label class="form-label">Next Vaccination Date (optional)</label>
                  <input type="date" name="next_vaccination_date" class="form-control" value="<?= htmlspecialchars($row['next_vaccination_date'] ?? '') ?>">
                </div>

                <div class="col-md-4">
                  <label class="form-label">Symptoms</label>
                  <textarea name="symptoms" rows="2" class="form-control" placeholder="Observed symptoms..."><?= htmlspecialchars($row['symptoms'] ?? '') ?></textarea>
                </div>

                <div class="col-md-4">
                  <label class="form-label">Diagnosis *</label>
                  <textarea name="diagnosis" rows="2" class="form-control" required placeholder="Clinical diagnosis..."><?= htmlspecialchars($row['diagnosis'] ?? '') ?></textarea>
                </div>

                <div class="col-md-4">
                  <label class="form-label">Treatment / Prescription *</label>
                  <textarea name="treatment" rows="2" class="form-control" required placeholder="Medication, care instructions..."><?= htmlspecialchars($row['treatment'] ?? '') ?></textarea>
                </div>

                <div class="col-12 d-flex justify-content-end">
                  <button type="submit" class="btn btn-success">Save Examination &amp; Complete</button>
                </div>
              </div>
            </form>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
