<?php
$pageTitle = 'Manage Appointments';
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/csrf.php';
requireRole('admin');

$error = '';
$success = '';

// Every appointment status with its badge colour
$badgeMap = [
    'Pending'     => 'warning text-dark',
    'Confirmed'   => 'info text-dark',
    'Checked in'  => 'primary',
    'In progress' => 'dark',
    'Completed'   => 'success',
    'Cancelled'   => 'secondary',
    'No-show'     => 'danger',
];
$allStatuses = array_keys($badgeMap);

// Fetch active veterinarians for assignment dropdowns
$vetsStmt = $pdo->query("
    SELECT user_id, full_name, specialization
    FROM users
    WHERE role = 'vet' AND status = 'active'
    ORDER BY full_name ASC
");
$vets = $vetsStmt->fetchAll();
$validVetIds = array_map(static fn($v) => (int) $v['user_id'], $vets);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    foreach ($_POST as $field => $value) {
        if (!is_string($value) || str_contains($value, "\0")) {
            http_response_code(400);
            exit('Invalid form data. Please check your entries and try again.');
        }
    }
    $action = $_POST['action'] ?? '';
    if (!in_array($action, ['update_appt'], true)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }
    $rawId = $_POST['appt_id'] ?? '';
    if (!(preg_match('/^[1-9][0-9]{0,9}$/D', $rawId) && $rawId <= 4294967295)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }
    $vetIdRaw = $_POST['vet_id'] ?? '';
    if ($vetIdRaw !== '' && $vetIdRaw !== '0' && !(preg_match('/^[1-9][0-9]{0,9}$/D', $vetIdRaw) && $vetIdRaw <= 4294967295)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }


    $apptId = (int) $rawId;
    $newStatus = trim($_POST['status'] ?? '');

    $newVetId = ($vetIdRaw === '' || $vetIdRaw === '0') ? null : (int) $vetIdRaw;

    if ($apptId <= 0) {
        $error = 'Invalid appointment selected.';
    } elseif (!in_array($newStatus, $allStatuses, true)) {
        $error = 'Invalid status selected.';
    } elseif ($newVetId !== null && !in_array($newVetId, $validVetIds, true)) {
        $error = 'Selected veterinarian is not active or does not exist.';
    } else {
        $updStmt = $pdo->prepare("
            UPDATE appointments
            SET status = :status,
                vet_id = :vet_id
            WHERE appt_id = :appt_id
        ");
        $updStmt->execute([
            'status'  => $newStatus,
            'vet_id'  => $newVetId,
            'appt_id' => $apptId,
        ]);

        if ($updStmt->rowCount() > 0) {
            $success = 'Appointment #' . $apptId . ' updated successfully.';
        } else {
            $success = 'Appointment #' . $apptId . ' saved (no changes were needed).';
        }
    }
}

// Fetch all appointments with customer, pet, and assigned vet details
$apptStmt = $pdo->query("
    SELECT
        a.appt_id,
        a.start_at,
        a.end_at,
        a.status,
        a.vet_id,
        a.customer_notes,
        p.name AS pet_name,
        p.species AS pet_species,
        c.full_name AS customer_name,
        c.phone AS customer_phone
    FROM appointments a
    INNER JOIN pets p ON a.pet_id = p.pet_id
    INNER JOIN users c ON a.customer_id = c.user_id
    ORDER BY a.start_at DESC, a.appt_id DESC
");
$appointments = $apptStmt->fetchAll();

// Fetch services grouped by appt_id
$servicesByAppt = [];
if (!empty($appointments)) {
    $apptIds = array_map(static fn($row) => (int) $row['appt_id'], $appointments);
    $placeholders = implode(',', array_fill(0, count($apptIds), '?'));
    $srvStmt = $pdo->prepare("
        SELECT appt_id, service_name, unit_price
        FROM appointment_services
        WHERE appt_id IN ($placeholders)
        ORDER BY start_at ASC, id ASC
    ");
    $srvStmt->execute($apptIds);
    foreach ($srvStmt->fetchAll() as $row) {
        $servicesByAppt[(int) $row['appt_id']][] = $row;
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <h3 class="mb-0">Clinic Appointments (Admin)</h3>
</div>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>

<div class="card shadow-sm">
  <div class="card-body p-0">
    <?php if (empty($appointments)): ?>
      <div class="p-4 text-center text-muted">No appointments found in the system yet.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th>#</th>
              <th>Date &amp; Time</th>
              <th>Owner &amp; Pet</th>
              <th>Services</th>
              <th>Current Status</th>
              <th>Assign Vet &amp; Status</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($appointments as $appt): ?>
              <?php
              $aid = (int) $appt['appt_id'];
              $apptServices = $servicesByAppt[$aid] ?? [];
              $total = 0.0;
              foreach ($apptServices as $s) {
                  $total += (float) $s['unit_price'];
              }
              $badgeClass = $badgeMap[$appt['status']] ?? 'secondary';
              $currentVetId = $appt['vet_id'] !== null ? (int) $appt['vet_id'] : 0;
              ?>
              <tr>
                <td><?= $aid ?></td>
                <td>
                  <div class="fw-semibold"><?= date('Y-m-d', strtotime($appt['start_at'])) ?></div>
                  <div class="small text-muted"><?= date('H:i', strtotime($appt['start_at'])) ?> – <?= date('H:i', strtotime($appt['end_at'])) ?></div>
                </td>
                <td>
                  <div class="fw-semibold"><?= htmlspecialchars($appt['customer_name']) ?></div>
                  <div class="small text-muted">
                    Pet: <?= htmlspecialchars($appt['pet_name']) ?> (<?= htmlspecialchars($appt['pet_species']) ?>)
                  </div>
                  <?php if (!empty($appt['customer_phone'])): ?>
                    <div class="small text-muted"><?= htmlspecialchars($appt['customer_phone']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if (empty($apptServices)): ?>
                    <span class="text-muted small">—</span>
                  <?php else: ?>
                    <ul class="list-unstyled mb-0 small">
                      <?php foreach ($apptServices as $s): ?>
                        <li><?= htmlspecialchars($s['service_name']) ?> ($<?= number_format((float) $s['unit_price'], 2) ?>)</li>
                      <?php endforeach; ?>
                    </ul>
                    <div class="small fw-semibold mt-1">Total: $<?= number_format($total, 2) ?></div>
                  <?php endif; ?>
                  <?php if (!empty($appt['customer_notes'])): ?>
                    <div class="small text-muted fst-italic mt-1">Note: <?= htmlspecialchars($appt['customer_notes']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="badge bg-<?= $badgeClass ?>"><?= htmlspecialchars($appt['status']) ?></span>
                </td>
                <td style="min-width: 310px;">
                  <form method="POST" action="" class="d-flex flex-wrap gap-2 align-items-center">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="update_appt">
                    <input type="hidden" name="appt_id" value="<?= $aid ?>">

                    <select name="vet_id" class="form-select form-select-sm" style="width: 150px;">
                      <option value="">-- Unassigned --</option>
                      <?php foreach ($vets as $vet): ?>
                        <?php $vid = (int) $vet['user_id']; ?>
                        <option value="<?= $vid ?>" <?= ($currentVetId === $vid) ? 'selected' : '' ?>>
                          <?= htmlspecialchars($vet['full_name']) ?>
                        </option>
                      <?php endforeach; ?>
                    </select>

                    <select name="status" class="form-select form-select-sm" style="width: 125px;">
                      <?php foreach ($allStatuses as $st): ?>
                        <option value="<?= $st ?>" <?= ($appt['status'] === $st) ? 'selected' : '' ?>>
                          <?= $st ?>
                        </option>
                      <?php endforeach; ?>
                    </select>

                    <button type="submit" class="btn btn-primary btn-sm">Update</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
