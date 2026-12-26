<?php
$pageTitle = 'My Appointments';
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/csrf.php';
requireRole('customer');

$customerId = (int) $_SESSION['user_id'];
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
    if (!in_array($action, ['cancel'], true)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }
    $rawId = $_POST['appt_id'] ?? '';
    if (!(preg_match('/^[1-9][0-9]{0,9}$/D', $rawId) && $rawId <= 4294967295)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }

    $apptId = (int) $rawId;
    if ($apptId > 0) {
        $cancelStmt = $pdo->prepare("
            UPDATE appointments
            SET status = 'Cancelled'
            WHERE appt_id = :appt_id
              AND customer_id = :customer_id
              AND status IN ('Pending', 'Confirmed')
        ");
        $cancelStmt->execute([
            'appt_id'     => $apptId,
            'customer_id' => $customerId,
        ]);

        if ($cancelStmt->rowCount() > 0) {
            $success = 'Appointment #' . $apptId . ' has been cancelled.';
        } else {
            $error = 'Unable to cancel this appointment (it may already be completed or cancelled).';
        }
    }
}

$apptStmt = $pdo->prepare("
    SELECT
        a.appt_id,
        a.appt_date,
        a.time_slot,
        a.status,
        a.customer_notes,
        p.name AS pet_name,
        p.species AS pet_species,
        v.full_name AS vet_name
    FROM appointments a
    INNER JOIN pets p ON a.pet_id = p.pet_id
    LEFT JOIN users v ON a.vet_id = v.user_id
    WHERE a.customer_id = :customer_id
    ORDER BY a.appt_date DESC, a.time_slot DESC, a.appt_id DESC
");
$apptStmt->execute(['customer_id' => $customerId]);
$appointments = $apptStmt->fetchAll();

// Fetch services grouped by appt_id for this customer's appointments
$servicesByAppt = [];
if (!empty($appointments)) {
    $apptIds = array_map(static fn($row) => (int) $row['appt_id'], $appointments);
    $placeholders = implode(',', array_fill(0, count($apptIds), '?'));
    $srvStmt = $pdo->prepare("
        SELECT aps.appt_id, s.name, aps.unit_price
        FROM appointment_services aps
        INNER JOIN services s ON aps.service_id = s.service_id
        WHERE aps.appt_id IN ($placeholders)
        ORDER BY s.name ASC
    ");
    $srvStmt->execute($apptIds);
    foreach ($srvStmt->fetchAll() as $row) {
        $servicesByAppt[(int) $row['appt_id']][] = $row;
    }
}

$badgeMap = [
    'Pending'   => 'warning text-dark',
    'Confirmed' => 'info text-dark',
    'Completed' => 'success',
    'Cancelled' => 'secondary',
];

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <h3 class="mb-0">My Appointments</h3>
  <a href="/vet-clinic/customer/book.php" class="btn btn-primary btn-sm">+ Book Appointment</a>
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
      <div class="p-4 text-center text-muted">
        No appointments yet. <a href="/vet-clinic/customer/book.php">Book your first visit</a>.
      </div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th>#</th>
              <th>Date &amp; Time</th>
              <th>Pet</th>
              <th>Assigned Vet</th>
              <th>Services</th>
              <th>Estimated Total</th>
              <th>Status</th>
              <th class="text-end">Action</th>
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
              ?>
              <tr>
                <td><?= $aid ?></td>
                <td>
                  <div class="fw-semibold"><?= htmlspecialchars($appt['appt_date']) ?></div>
                  <div class="small text-muted"><?= htmlspecialchars($appt['time_slot']) ?></div>
                </td>
                <td>
                  <?= htmlspecialchars($appt['pet_name']) ?>
                  <span class="text-muted small">(<?= htmlspecialchars($appt['pet_species']) ?>)</span>
                </td>
                <td><?= htmlspecialchars($appt['vet_name'] ?? 'Unassigned / Grooming') ?></td>
                <td>
                  <?php if (empty($apptServices)): ?>
                    <span class="text-muted small">—</span>
                  <?php else: ?>
                    <ul class="list-unstyled mb-0 small">
                      <?php foreach ($apptServices as $s): ?>
                        <li>
                          <?= htmlspecialchars($s['name']) ?>
                          <span class="text-muted">($<?= number_format((float) $s['unit_price'], 2) ?>)</span>
                        </li>
                      <?php endforeach; ?>
                    </ul>
                  <?php endif; ?>
                  <?php if (!empty($appt['customer_notes'])): ?>
                    <div class="small text-muted fst-italic mt-1">Note: <?= htmlspecialchars($appt['customer_notes']) ?></div>
                  <?php endif; ?>
                </td>
                <td class="fw-semibold">$<?= number_format($total, 2) ?></td>
                <td>
                  <span class="badge bg-<?= $badgeClass ?>"><?= htmlspecialchars($appt['status']) ?></span>
                </td>
                <td class="text-end">
                  <?php if (in_array($appt['status'], ['Pending', 'Confirmed'], true)): ?>
                    <form method="POST" action="" class="d-inline" onsubmit="return confirm('Cancel this appointment?');">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="cancel">
                      <input type="hidden" name="appt_id" value="<?= $aid ?>">
                      <button type="submit" class="btn btn-outline-danger btn-sm">Cancel</button>
                    </form>
                  <?php else: ?>
                    <span class="text-muted small">—</span>
                  <?php endif; ?>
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
