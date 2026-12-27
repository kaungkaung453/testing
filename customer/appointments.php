<?php
$pageTitle = 'My Appointments';
require_once __DIR__ . '/../includes/customer_appointments.php';
requireRole('customer');
header('Cache-Control: no-store');

$customerId = (int) $_SESSION['user_id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $rawId = $_POST['appt_id'] ?? '';
    if (($_POST['action'] ?? '') !== 'cancel' || !is_string($rawId)
        || !preg_match('/^[1-9][0-9]{0,9}$/D', $rawId) || $rawId > 4294967295) {
        http_response_code(400);
        exit('Invalid cancellation request.');
    }

    try {
        cancelCustomerAppointment($pdo, (int) $rawId);
        $_SESSION['appointment_notice'][$customerId] = ['success', "Appointment #$rawId has been cancelled."];
    } catch (BookingUnavailable $e) {
        $_SESSION['appointment_notice'][$customerId] = ['danger', $e->getMessage()];
    }
    header('Location: /vet-clinic/customer/appointments.php', true, 303);
    exit;
}

$notice = $_SESSION['appointment_notice'][$customerId] ?? null;
unset($_SESSION['appointment_notice'][$customerId]);
$appointments = customerAppointments($pdo);
$badgeMap = [
    'Pending' => 'warning',
    'Confirmed' => 'info',
    'Checked in' => 'primary',
    'In progress' => 'dark',
    'Completed' => 'success',
    'Cancelled' => 'secondary',
    'No-show' => 'danger',
];

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
  <h3 class="mb-0">My Appointments</h3>
  <a href="/vet-clinic/customer/book.php" class="btn btn-primary btn-sm">+ Book Appointment</a>
</div>

<?php if ($notice): ?>
  <div class="alert alert-<?= htmlspecialchars($notice[0]) ?>" role="alert"><?= htmlspecialchars($notice[1]) ?></div>
<?php endif; ?>

<?php if (!$appointments): ?>
  <div class="card shadow-sm p-4 text-center text-muted">
    <div>No appointments yet. <a href="/vet-clinic/customer/book.php">Book your first visit</a>.</div>
  </div>
<?php endif; ?>

<?php foreach ($appointments as $id => $appt): ?>
  <?php
  $start = new DateTimeImmutable($appt['start_at']);
  $end = new DateTimeImmutable($appt['end_at']);
  $endFormat = $start->format('Y-m-d') === $end->format('Y-m-d') ? 'H:i' : 'j M Y, H:i';
  $pending = $appt['status'] === 'Pending';
  ?>
  <article class="card shadow-sm mb-3" aria-labelledby="visit-<?= (int) $id ?>">
    <div class="card-header bg-white d-flex align-items-center flex-wrap gap-2">
      <h4 id="visit-<?= (int) $id ?>" class="h6 mb-0 me-auto">
        <span class="text-muted me-2">#<?= (int) $id ?></span>
        <?= $start->format('D, j M Y') ?> · <?= $start->format('H:i') ?> – <?= $end->format($endFormat) ?>
      </h4>
      <span class="badge bg-<?= $badgeMap[$appt['status']] ?? 'secondary' ?>"><?= htmlspecialchars($appt['status']) ?></span>
    </div>
    <div class="card-body text-break">
      <div class="row g-3">
        <div class="col-lg-4">
          <div class="fw-semibold"><?= htmlspecialchars($appt['pet_name']) ?></div>
          <div class="small text-muted mb-2">
            <?= htmlspecialchars($appt['species']) ?>
            <?php if ($appt['breed']): ?> · <?= htmlspecialchars($appt['breed']) ?><?php endif; ?>
          </div>
          <div class="small">
            <?php if (!$appt['clinical']): ?>
              No veterinarian required
            <?php elseif ($pending && $appt['provisional_vet']): ?>
              <div class="fw-semibold">Provisional veterinarian</div>
              <?= htmlspecialchars($appt['provisional_vet']) ?>
              <div class="text-muted">Subject to clinic confirmation</div>
            <?php elseif (!$pending && $appt['assigned_vet']): ?>
              <div class="fw-semibold"><?= $appt['status'] === 'Cancelled' ? 'Previously assigned' : 'Assigned veterinarian' ?></div>
              <?= htmlspecialchars($appt['assigned_vet']) ?>
            <?php elseif ($appt['status'] !== 'Cancelled'): ?>
              No veterinarian assigned
            <?php endif; ?>
            <?php if ($appt['preferred_vet']): ?>
              <div class="text-muted mt-1">Preference · <?= htmlspecialchars($appt['preferred_vet']) ?></div>
            <?php endif; ?>
          </div>
        </div>
        <div class="col-lg-8">
          <ul class="list-unstyled mb-0">
            <?php foreach ($appt['services'] as $service): ?>
              <li class="d-flex justify-content-between gap-2 mb-2">
                <div>
                  <div class="fw-semibold"><?= htmlspecialchars($service['service_name']) ?></div>
                  <div class="text-muted small">
                    <?= htmlspecialchars(substr($service['service_start'], 11, 5)) ?> – <?= htmlspecialchars(substr($service['service_end'], 11, 5)) ?>
                    · <?= (int) $service['duration_minutes'] ?> min · <?= htmlspecialchars($service['service_status']) ?>
                  </div>
                </div>
                <span class="<?= $service['service_status'] === 'Cancelled' ? 'text-muted text-decoration-line-through' : '' ?>">
                  $<?= number_format((float) $service['unit_price'], 2) ?>
                </span>
              </li>
            <?php endforeach; ?>
          </ul>
          <div class="d-flex justify-content-between flex-wrap gap-2 border-top pt-2">
            <span class="text-muted">Estimated total</span>
            <strong>$<?= number_format((float) $appt['estimate'], 2) ?></strong>
          </div>
        </div>
      </div>
      <?php if ($appt['customer_notes'] !== null && $appt['customer_notes'] !== ''): ?>
        <div class="small text-muted mt-3">Your notes · <?= htmlspecialchars($appt['customer_notes']) ?></div>
      <?php endif; ?>
      <?php if (customerCanCancel($appt['status'])): ?>
        <form method="post" action="/vet-clinic/customer/appointments.php" class="text-end mt-3"
          onsubmit="return confirm('Cancel this appointment and release its reserved time?');">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="cancel">
          <input type="hidden" name="appt_id" value="<?= (int) $id ?>">
          <button type="submit" class="btn btn-outline-danger btn-sm" aria-label="Cancel appointment #<?= (int) $id ?>">Cancel appointment</button>
        </form>
      <?php endif; ?>
    </div>
  </article>
<?php endforeach; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
