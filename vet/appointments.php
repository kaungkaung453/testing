<?php
$pageTitle = 'Assigned Appointments';
require_once __DIR__ . '/../includes/clinical_records.php';
requireRole('vet');
header('Cache-Control: no-store');

$vetId = (int) $_SESSION['user_id'];
$migrated = hasVaccinationSnapshots($pdo);
$validId = static fn($id) => is_string($id) && preg_match('/^[1-9][0-9]{0,9}$/D', $id) && $id <= 4294967295;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $id = $_POST['appt_id'] ?? '';
    $action = $_POST['action'] ?? '';
    $item = $_POST['appointment_service_id'] ?? '';
    $expected = $_POST['expected_service_status'] ?? '';
    $target = $_POST['service_status'] ?? '';
    $reason = $_POST['cancellation_reason'] ?? '';
    $version = $_POST['record_version'] ?? '';
    $weight = $_POST['update_pet_weight'] ?? '';
    $document = in_array($action, ['add', 'edit', 'remove'], true);
    $kind = $_POST['kind'] ?? '';
    $entry = $_POST['entry_id'] ?? null;
    if (!$validId($id) || (!$document && !in_array($action, ['service', 'save_draft', 'finalize'], true))
        || ($document && (!in_array($kind, ['prescription', 'vaccination'], true)
            || ($action === 'add' ? $entry !== null : !$validId($entry))))
        || ($action === 'service' && (!$validId($item) || !is_string($expected)
            || !is_string($target) || !is_string($reason)))
        || ($action !== 'service' && (!is_string($version) || !in_array($weight, ['', '1'], true)))) {
        http_response_code(400);
        exit('Invalid appointment request.');
    }
    try {
        if ($action === 'service') {
            updateAppointmentService($pdo, (int) $id, (int) $item, $expected, $target, $reason);
            $message = "Service status changed to $target.";
        } elseif ($document) {
            saveClinicalDocumentation($pdo, (int) $id, $version, $kind, $action,
                $entry === null ? null : (int) $entry, $_POST);
            $message = ucfirst($kind) . ($action === 'remove' ? ' removed.' : ' saved.');
        } else {
            saveClinicalRecord($pdo, (int) $id, $version, $_POST, $action === 'finalize', $weight === '1');
            $message = $action === 'finalize' ? 'Medical record finalized.' : 'Examination draft saved.';
            if ($weight === '1') {
                $message .= ' Pet profile weight updated.';
            }
        }
        $_SESSION['vet_notice'][$vetId] = [(int) $id, 'success', $message, $document];
    } catch (BookingUnavailable $e) {
        $_SESSION['vet_notice'][$vetId] = [(int) $id, 'danger', $e->getMessage(), $document];
    }
    $anchor = $document ? 'documentation' : 'visit';
    header("Location: /vet-clinic/vet/appointments.php?visit=$id#$anchor", true, 303);
    exit;
}

$notice = $_SESSION['vet_notice'][$vetId] ?? null;
unset($_SESSION['vet_notice'][$vetId]);
$visits = vetAppointments($pdo);
$id = array_key_first($visits);
if (isset($_GET['visit'])) {
    $id = $validId($_GET['visit']) ? (int) $_GET['visit'] : 0;
}
$visit = $visits[$id] ?? null;
$history = $visit ? vetClinicalRecords($pdo, $id) : [];
$record = $history[$id] ?? null;
unset($history[$id]);
$badges = [
    'Pending' => 'warning text-dark', 'Confirmed' => 'info text-dark', 'Checked in' => 'primary',
    'In progress' => 'dark', 'Completed' => 'success', 'Cancelled' => 'secondary', 'No-show' => 'danger',
];
$observations = [
    'weight_kg' => ['Weight (kg)', '0.01', '99999.99', '0.01'],
    'temperature_c' => ['Temperature (°C)', '-999.9', '999.9', '0.1'],
    'heart_rate' => ['Heart rate (bpm)', '0', '65535', '1'],
    'respiratory_rate' => ['Breaths per minute', '0', '65535', '1'],
];
$notes = ['symptoms' => 'Symptoms', 'diagnosis' => 'Diagnosis', 'treatment' => 'Treatment', 'clinical_notes' => 'Clinical notes'];

function vetServiceFields(int $id, array $service): void
{
    echo csrfField();
    ?>
    <input type="hidden" name="action" value="service">
    <input type="hidden" name="appt_id" value="<?= $id ?>">
    <input type="hidden" name="appointment_service_id" value="<?= (int) $service['id'] ?>">
    <input type="hidden" name="expected_service_status" value="<?= htmlspecialchars($service['status']) ?>">
    <?php
}

function clinicalEntryForm(int $id, string $version, string $kind, ?array $entry, ?array $eligible): void
{
    $key = $entry[$kind . '_id'] ?? null;
    $prefix = $kind . '-' . ($key ?? 'new');
    $prescription = $kind === 'prescription';
    if (!$prescription && $eligible !== null && $entry && !isset($eligible[$entry['appointment_service_id']])) {
        echo '<p class="small text-muted">Historical entry · ' . htmlspecialchars($entry['vaccine_name'])
            . ' · ' . htmlspecialchars($entry['administered_at']) . ' · Read-only</p>';
        return;
    }
    $fields = $prescription
        ? ['medication_name' => ['Medication', 150], 'dosage' => ['Dosage', 120],
           'frequency' => ['Frequency', 120], 'duration' => ['Duration', 120]]
        : ['vaccine_name' => ['Vaccine name', 120]];
    ?>
    <details class="border rounded p-3 mt-2">
      <summary class="fw-semibold text-primary">
        <?php if ($entry): ?>
          <?= htmlspecialchars($prescription ? $entry['medication_name'] : $entry['vaccine_name']) ?>
          <span class="small fw-normal text-muted">
            · <?= htmlspecialchars($prescription ? $entry['dosage'] : $entry['administered_at']) ?> · Edit
          </span>
        <?php else: ?>
          Add <?= $kind ?>
        <?php endif; ?>
      </summary>
      <form method="post" class="mt-3">
        <?= csrfField() ?>
        <input type="hidden" name="appt_id" value="<?= $id ?>">
        <input type="hidden" name="record_version" value="<?= $version ?>">
        <input type="hidden" name="kind" value="<?= $kind ?>">
        <?php if ($entry): ?>
          <input type="hidden" name="entry_id" value="<?= (int) $key ?>">
        <?php endif; ?>
        <div class="row g-3">
          <?php foreach ($fields as $field => [$label, $limit]): ?>
            <div class="<?= $prescription ? 'col-sm-6' : 'col-12' ?>">
              <label class="form-label" for="<?= $prefix . '-' . $field ?>"><?= $label ?></label>
              <input class="form-control" required maxlength="<?= $limit ?>" name="<?= $field ?>"
                     id="<?= $prefix . '-' . $field ?>" value="<?= htmlspecialchars($entry[$field] ?? '') ?>">
            </div>
          <?php endforeach; ?>
          <?php if ($prescription): ?>
            <div class="col-12">
              <label class="form-label" for="<?= $prefix ?>-instructions">Instructions for the owner (optional)</label>
              <textarea class="form-control" rows="2" name="instructions" id="<?= $prefix ?>-instructions"><?= htmlspecialchars($entry['instructions'] ?? '') ?></textarea>
            </div>
          <?php else: ?>
            <?php if ($eligible !== null): ?>
              <div class="col-12">
                <label class="form-label" for="<?= $prefix ?>-service">Completed vaccination service</label>
                <select name="vaccination_service_id" id="<?= $prefix ?>-service" class="form-select" required>
                  <option value="">Choose a service</option>
                  <?php foreach ($eligible as $sid => $service): ?>
                    <option value="<?= (int) $sid ?>" <?= ($entry['appointment_service_id'] ?? null) === $sid ? 'selected' : '' ?>>
                      #<?= (int) $sid ?> · <?= htmlspecialchars($service['service_name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
            <?php endif; ?>
            <?php foreach (['administered_at' => 'Date given', 'next_due_date' => 'Next due (optional)'] as $field => $label): ?>
              <div class="col-sm-6">
                <label class="form-label" for="<?= $prefix . '-' . $field ?>"><?= $label ?></label>
                <input type="date" class="form-control" name="<?= $field ?>" id="<?= $prefix . '-' . $field ?>"
                       min="1000-01-01" max="<?= $field === 'administered_at' ? date('Y-m-d') : '9999-12-31' ?>"
                       <?= $field === 'administered_at' ? 'required' : '' ?>
                       value="<?= htmlspecialchars($entry[$field] ?? '') ?>">
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
        <div class="d-flex flex-wrap gap-2 mt-3">
          <button class="btn btn-primary" name="action" value="<?= $entry ? 'edit' : 'add' ?>">Save <?= $kind ?></button>
          <?php if ($entry): ?>
            <button class="btn btn-outline-danger" formnovalidate name="action" value="remove">Remove</button>
          <?php endif; ?>
        </div>
      </form>
    </details>
    <?php
}

function showClinicalRecord(array $entry, array $observations, array $notes): void
{
    ?>
    <p class="small text-muted mb-2">
      Exam <?= htmlspecialchars($entry['exam_date']) ?> · <?= htmlspecialchars($entry['author']) ?>
      <?php if ($entry['finalised_at']): ?> · Finalized <?= htmlspecialchars($entry['finalised_at']) ?><?php endif; ?>
    </p>
    <div class="row g-2">
      <?php foreach ($observations as $field => [$label]): ?>
        <?php if ($entry[$field] !== null): ?>
          <div class="col-6 col-md-3">
            <div class="small text-muted"><?= htmlspecialchars($label) ?></div>
            <strong><?= htmlspecialchars((string) $entry[$field]) ?></strong>
          </div>
        <?php endif; ?>
      <?php endforeach; ?>
      <?php foreach ($notes as $field => $label): ?>
        <?php if ($entry[$field] !== null && $entry[$field] !== ''): ?>
          <div class="col-12 col-md-6">
            <div class="small fw-semibold"><?= htmlspecialchars($label) ?></div>
            <?= nl2br(htmlspecialchars($entry[$field])) ?>
          </div>
        <?php endif; ?>
      <?php endforeach; ?>
      <?php foreach ($entry['prescriptions'] ?? [] as $prescription): ?>
        <div class="col-12">
          <div class="small fw-semibold">Prescription</div>
          <?= htmlspecialchars(implode(' · ', [$prescription['medication_name'], $prescription['dosage'],
              $prescription['frequency'], $prescription['duration']])) ?>
          <?php if ($prescription['instructions'] !== null): ?>
            <div class="small"><?= nl2br(htmlspecialchars($prescription['instructions'])) ?></div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php foreach ($entry['vaccinations'] ?? [] as $vaccination): ?>
        <div class="col-12">
          <div class="small fw-semibold">Vaccination</div>
          <?= htmlspecialchars($vaccination['vaccine_name']) ?> · Given <?= htmlspecialchars($vaccination['administered_at']) ?>
          <?php if ($vaccination['next_due_date'] !== null): ?>
            · Next due <?= htmlspecialchars($vaccination['next_due_date']) ?>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php
}

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Assigned Appointments</h3>
<div class="row g-3 align-items-start">
  <aside class="col-lg-4">
    <div class="card shadow-sm">
      <div class="card-header d-flex justify-content-between align-items-center">
        <strong>My visits</strong><span class="badge bg-secondary"><?= count($visits) ?></span>
      </div>
      <nav aria-label="My assigned appointments" class="list-group list-group-flush overflow-auto" style="max-height: 50vh">
        <?php foreach ($visits as $appointmentId => $row): ?>
          <a class="list-group-item list-group-item-action text-break <?= $id === $appointmentId ? 'bg-light border-start border-primary border-3' : '' ?>"
             href="?visit=<?= (int) $appointmentId ?>#visit" <?= $id === $appointmentId ? 'aria-current="page"' : '' ?>>
            <div class="d-flex align-items-center flex-wrap gap-1">
              <strong class="me-auto"><?= htmlspecialchars($row['pet']) ?></strong>
              <span class="badge bg-<?= $badges[$row['status']] ?>"><?= htmlspecialchars($row['status']) ?></span>
            </div>
            <div class="small text-muted">
              #<?= (int) $appointmentId ?> · <?= date('D, j M Y · H:i', strtotime($row['start_at'])) ?>
            </div>
          </a>
        <?php endforeach; ?>
      </nav>
    </div>
  </aside>
  <section class="col-lg-8 text-break" id="visit">
    <?php if (!$visit): ?>
      <div class="card shadow-sm p-4 text-muted">
        <?= $id === null ? 'No appointments assigned to you yet.' : 'This visit is unavailable. Select an assigned appointment.' ?>
      </div>
    <?php else: ?>
      <?php
      $inProgress = $visit['status'] === 'In progress';
      $clinical = array_filter($visit['services'], fn($item) => $item['requires_vet']);
      $editable = $inProgress && $clinical && empty($record['finalised_at']);
      ?>
      <?php if ($notice && $notice[0] === $id && (empty($notice[3]) || !$editable)): ?>
        <div role="alert" class="alert alert-<?= htmlspecialchars($notice[1]) ?>"><?= htmlspecialchars($notice[2]) ?></div>
      <?php endif; ?>
      <div class="card shadow-sm mb-3">
        <div class="card-header d-flex flex-wrap align-items-center gap-2">
          <strong class="me-auto">Visit #<?= $id ?> · <?= date('D, j M Y · H:i', strtotime($visit['start_at'])) ?> – <?= date('H:i', strtotime($visit['end_at'])) ?></strong>
          <span class="badge bg-<?= $badges[$visit['status']] ?>"><?= htmlspecialchars($visit['status']) ?></span>
        </div>
        <div class="card-body">
          <div class="row g-3">
            <div class="col-md-7">
              <h4 class="h5 mb-1"><?= htmlspecialchars($visit['pet']) ?></h4>
              <?= htmlspecialchars(implode(' · ', array_filter([$visit['species'], $visit['breed'], $visit['gender']]))) ?>
              <div class="small text-muted">
                <?php if ($visit['dob']): ?>Born <?= htmlspecialchars($visit['dob']) ?> · <?php endif; ?>
                Profile weight <?= $visit['pet_weight'] === null ? 'unrecorded' : htmlspecialchars($visit['pet_weight']) . ' kg' ?>
              </div>
            </div>
            <div class="col-md-5">
              <div class="small text-muted">Owner</div>
              <strong><?= htmlspecialchars($visit['owner_name']) ?></strong>
              <div class="small"><?= htmlspecialchars($visit['phone'] ?? '') ?></div>
            </div>
          </div>
          <?php if ($visit['customer_notes']): ?>
            <div class="mt-3"><strong>Owner notes</strong><br><?= nl2br(htmlspecialchars($visit['customer_notes'])) ?></div>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($history): ?>
        <details class="card shadow-sm mb-3">
          <summary class="card-header fw-semibold">Finalized patient history (<?= count($history) ?>)</summary>
          <?php foreach ($history as $entry): ?>
            <div class="card-body border-top">
              <?php showClinicalRecord($entry, $observations, $notes); ?>
            </div>
          <?php endforeach; ?>
        </details>
      <?php endif; ?>

      <div class="card shadow-sm mb-3">
        <div class="card-header fw-semibold">Scheduled services</div>
        <div class="list-group list-group-flush">
          <?php foreach ($visit['services'] as $item): ?>
            <div class="list-group-item py-3">
              <div class="d-flex flex-wrap align-items-center gap-2">
                <strong class="me-auto"><?= htmlspecialchars($item['service_name']) ?></strong>
                <span class="badge bg-<?= $badges[$item['status']] ?>"><?= htmlspecialchars($item['status']) ?></span>
              </div>
              <div class="small text-muted">
                <?= date('H:i', strtotime($item['start_at'])) ?> – <?= date('H:i', strtotime($item['end_at'])) ?>
                · <?= (int) $item['duration_minutes'] ?> min · $<?= number_format((float) $item['unit_price'], 2) ?>
                · <?= $item['requires_vet'] ? 'Clinical' : 'Managed by administrator' ?>
              </div>
              <?php if ($item['cancellation_reason'] !== null): ?>
                <div class="small mt-1">Reason for cancellation · <?= htmlspecialchars($item['cancellation_reason']) ?></div>
              <?php endif; ?>
              <?php if ($migrated && $item['requires_vet']): ?>
                <?php if ($item['is_vaccination'] === null): ?>
                  <div class="small text-danger">Vaccination classification unresolved. Administrator review required for completed work.</div>
                <?php elseif ($item['is_vaccination']): ?>
                  <div class="small fw-semibold">Vaccination service #<?= (int) $item['id'] ?></div>
                <?php endif; ?>
              <?php endif; ?>
              <?php if ($inProgress && $item['requires_vet'] && isset(SERVICE_TRANSITIONS[$item['status']])): ?>
                <?php $pending = $item['status'] === 'Pending'; ?>
                <div class="d-flex flex-wrap align-items-start gap-3 mt-2">
                  <form method="post">
                    <?php vetServiceFields($id, $item); ?>
                    <button class="btn btn-sm btn-primary" name="service_status" value="<?= $pending ? 'In progress' : 'Completed' ?>">
                      <?= $pending ? 'Start service' : 'Complete service' ?>
                    </button>
                  </form>
                  <details class="mw-100">
                    <summary class="small text-danger py-1">Cancel service</summary>
                    <form method="post" class="mt-1">
                      <?php vetServiceFields($id, $item); ?>
                      <label class="form-label small" for="reason-<?= (int) $item['id'] ?>">Reason for cancellation</label>
                      <textarea class="form-control form-control-sm mb-2" rows="2" required
                        id="reason-<?= (int) $item['id'] ?>" name="cancellation_reason"></textarea>
                      <button class="btn btn-sm btn-outline-danger" name="service_status" value="Cancelled">Confirm cancellation</button>
                    </form>
                  </details>
                </div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="card shadow-sm">
        <div class="card-header d-flex flex-wrap align-items-center gap-2">
          <strong class="me-auto">Examination</strong>
          <?php if ($record): ?>
            <span class="badge <?= $record['finalised_at'] ? 'bg-success' : 'bg-warning text-dark' ?>">
              <?= $record['finalised_at'] ? 'Finalized' : 'Draft' ?>
            </span>
          <?php endif; ?>
        </div>
        <div class="card-body">
          <?php if ($editable): ?>
            <?php
            $version = clinicalRecordVersion($visit, $record);
            $issue = clinicalFinalizationIssue($clinical, $vetId, $record, $migrated);
            $eligible = $migrated ? completedVaccinationServices($clinical, $vetId) : null;
            ?>
            <form method="post" id="examination">
              <?= csrfField() ?>
              <input type="hidden" name="appt_id" value="<?= $id ?>">
              <input type="hidden" name="record_version" value="<?= $version ?>">
              <?php if ($record): ?>
                <div class="small text-muted mb-2">Exam date <?= htmlspecialchars($record['exam_date']) ?></div>
              <?php endif; ?>
              <div class="row g-3">
                <?php foreach ($observations as $field => [$label, $min, $max, $step]): ?>
                  <div class="col-6 col-xl-3">
                    <label class="form-label small" for="<?= $field ?>"><?= htmlspecialchars($label) ?></label>
                    <input type="number" name="<?= $field ?>" id="<?= $field ?>" class="form-control"
                      min="<?= $min ?>" max="<?= $max ?>" step="<?= $step ?>"
                      value="<?= htmlspecialchars((string) ($record[$field] ?? '')) ?>">
                  </div>
                <?php endforeach; ?>
                <div class="col-12">
                  <div class="form-check">
                    <input type="checkbox" class="form-check-input" id="update_pet_weight" name="update_pet_weight" value="1">
                    <label class="form-check-label small" for="update_pet_weight">Also update the pet profile with this measured weight</label>
                  </div>
                </div>
                <?php foreach ($notes as $field => $label): ?>
                  <div class="col-md-6">
                    <label class="form-label" for="<?= $field ?>"><?= htmlspecialchars($label) ?></label>
                    <textarea class="form-control" rows="3" name="<?= $field ?>" id="<?= $field ?>"><?= htmlspecialchars($record[$field] ?? '') ?></textarea>
                  </div>
                <?php endforeach; ?>
              </div>
              <p class="small text-muted mt-3 mb-2">
                Save your draft before changing services or adding documentation. Diagnosis and treatment are required to finalize.
              </p>
              <?php if ($issue !== null): ?>
                <div class="alert alert-info small py-2"><?= htmlspecialchars($issue) ?></div>
              <?php endif; ?>
              <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-primary" name="action" value="save_draft">Save draft</button>
                <?php if ($issue === null): ?>
                  <button class="btn btn-success" name="action" value="finalize">
                    Save and finalize
                  </button>
                <?php endif; ?>
              </div>
            </form>
            <script>
              document.getElementById('examination').addEventListener('submit', event => {
                if (event.defaultPrevented) return;
                const fields = event.currentTarget.elements;
                const finalizing = event.submitter?.value === 'finalize';
                const required = finalizing ? [fields.diagnosis, fields.treatment] : [];
                if (fields.update_pet_weight.checked) required.push(fields.weight_kg);
                for (const field of required) {
                  if (!field.value.trim()) {
                    event.preventDefault();
                    field.setCustomValidity('Enter a value before performing this action.');
                    field.reportValidity();
                    field.setCustomValidity('');
                    return;
                  }
                }
                if (finalizing && !confirm('Finalize this medical record? It will become read-only. The administrator closes the visit separately.')) {
                  event.preventDefault();
                }
              });
            </script>
          <?php elseif ($record): ?>
            <?php showClinicalRecord($record, $observations, $notes); ?>
          <?php else: ?>
            <p class="text-muted mb-0">
              <?= in_array($visit['status'], ['Confirmed', 'Checked in'], true)
                  ? 'The examination opens when the administrator starts this visit.'
                  : 'No finalized medical record is available for this visit.' ?>
            </p>
          <?php endif; ?>
        </div>
      </div>
      <?php if ($editable): ?>
        <div class="card shadow-sm mt-3" id="documentation">
          <div class="card-header fw-semibold">Prescriptions and vaccinations</div>
          <div class="card-body">
            <?php if ($notice && $notice[0] === $id && !empty($notice[3])): ?>
              <div role="alert" class="alert alert-<?= htmlspecialchars($notice[1]) ?>"><?= htmlspecialchars($notice[2]) ?></div>
            <?php endif; ?>
            <?php if (!$record): ?>
              <p class="text-muted mb-0">Save the examination draft to add entries.</p>
            <?php else: ?>
              <p class="small text-muted">Save each entry separately. Only finalized records are visible to the owner.</p>
              <?php foreach (['prescription', 'vaccination'] as $kind): ?>
                <?php $entries = $record[$kind . 's'] ?? []; ?>
                <h5 class="h6 mt-3"><?= ucfirst($kind) ?>s (<?= count($entries) ?>)</h5>
                <?php foreach ($entries as $entry) { clinicalEntryForm($id, $version, $kind, $entry, $eligible); } ?>
                <?php if ($kind === 'vaccination' && $eligible === []): ?>
                  <p class="small text-muted">No completed vaccination services are available for documentation.</p>
                <?php else: ?>
                  <?php clinicalEntryForm($id, $version, $kind, null, $eligible); ?>
                <?php endif; ?>
              <?php endforeach; ?>
              <p class="small text-muted mt-3 mb-0"><?= $migrated
                ? 'Record each dose separately. Every completed vaccination service needs at least one linked entry.'
                : 'Vaccinations can be saved in drafts. Finalization of vaccination visits is currently unavailable.' ?></p>
            <?php endif; ?>
          </div>
        </div>
        <script>
          const visitForms = document.getElementById('visit');
          visitForms.addEventListener('input', event => {
            const form = event.target.form;
            if (!form) return;
            form.dataset.edited = 'true';
            if (event.target.required && event.target.type === 'text') {
              event.target.setCustomValidity(event.target.value.trim() ? '' : 'Enter a value for this field.');
            }
            const due = form.elements.next_due_date;
            if (due) {
              const given = form.elements.administered_at.value;
              due.setCustomValidity(given && due.value && due.value <= given
                ? 'The next due date must be after the administration date.' : '');
            }
          });
          visitForms.addEventListener('submit', event => {
            if (event.defaultPrevented) return;
            const others = [...visitForms.querySelectorAll('form[data-edited]')].some(form => form !== event.target);
            if (others && !confirm('Other forms have unsaved changes. Discard those changes and continue?')) {
              event.preventDefault();
              return;
            }
            if (event.submitter?.value === 'remove' && !confirm('Remove this entry from the draft?')) {
              event.preventDefault();
            }
          }, true);
        </script>
      <?php endif; ?>
    <?php endif; ?>
  </section>
</div>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
