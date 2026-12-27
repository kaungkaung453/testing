<?php
$pageTitle = 'Manage Appointments';
require_once __DIR__ . '/../includes/admin_appointments.php';
requireRole('admin');
header('Cache-Control: no-store');

$adminId = (int) $_SESSION['user_id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $id = $_POST['appt_id'] ?? '';
    $vet = $_POST['vet_id'] ?? '';
    $expected = $_POST['expected_status'] ?? '';
    $target = $_POST['status'] ?? '';
    $validId = static fn($value) => is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value)
        && $value <= 4294967295;
    if (($_POST['action'] ?? '') !== 'update_appt' || !$validId($id) || ($vet !== '' && !$validId($vet))
        || !is_string($expected) || !is_string($target) || $expected === '' || $target === '') {
        http_response_code(400);
        exit('Invalid appointment request.');
    }
    try {
        updateAdminAppointment($pdo, (int) $id, $expected, $target, $vet === '' ? null : (int) $vet, [
            'vet_id' => $_POST['expected_vet_id'] ?? null,
            'reservations' => $_POST['expected_reservations'] ?? null,
        ]);
        $message = $target === 'reassign' ? 'Veterinarian reservation updated.' : "Status changed to $target.";
        $_SESSION['admin_visit_notice'][$adminId] = ['success', $message, (int) $id];
    } catch (BookingUnavailable $e) {
        $_SESSION['admin_visit_notice'][$adminId] = ['danger', $e->getMessage(), (int) $id];
    }
    header("Location: /vet-clinic/admin/appointments.php#visit-$id", true, 303);
    exit;
}

$notice = $_SESSION['admin_visit_notice'][$adminId] ?? null;
unset($_SESSION['admin_visit_notice'][$adminId]);
$visits = adminAppointmentList($pdo);
$vets = $pdo->query("SELECT u.user_id, u.full_name FROM users u
    JOIN service_resources t ON t.vet_id = u.user_id AND t.resource_type = 'vet' AND t.is_active = 1
    WHERE u.role = 'vet' AND u.status = 'active' ORDER BY u.full_name, u.user_id")->fetchAll(PDO::FETCH_KEY_PAIR);

$badges = [
    'Pending' => 'warning', 'Confirmed' => 'info', 'Checked in' => 'primary', 'In progress' => 'dark',
    'Completed' => 'success', 'Cancelled' => 'secondary', 'No-show' => 'danger',
];
$labels = [
    'Confirmed' => 'Confirm visit', 'Checked in' => 'Check in', 'In progress' => 'Start visit',
    'Completed' => 'Complete visit', 'Cancelled' => 'Cancel visit', 'No-show' => 'Mark no-show',
];

function adminVisitFields(int $id, string $status): void
{
    echo csrfField();
    ?>
    <input type="hidden" name="action" value="update_appt">
    <input type="hidden" name="appt_id" value="<?= $id ?>">
    <input type="hidden" name="expected_status" value="<?= htmlspecialchars($status) ?>">
    <?php
}

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Clinic Appointments</h3>
<?php if ($notice && !isset($visits[$notice[2]])): ?>
  <div class="alert alert-<?= htmlspecialchars($notice[0]) ?>" role="alert"><?= htmlspecialchars($notice[1]) ?></div>
<?php endif; ?>
<?php if (!$visits): ?>
  <div class="card shadow-sm p-4 text-center text-muted">No appointments found.</div>
<?php endif; ?>

<?php foreach ($visits as $id => $visit): ?>
  <?php
  $status = $visit['status'];
  $choices = ADMIN_VISIT_TRANSITIONS[$status] ?? [];
  $pickVet = $visit['clinical'] && in_array($status, ['Pending', 'Confirmed'], true);
  $selected = $status === 'Pending' ? $visit['provisional'] : $visit['vet_id'];
  ?>
  <article class="card shadow-sm mb-3 text-break" id="visit-<?= (int) $id ?>">
    <div class="card-header bg-white d-flex flex-wrap align-items-center gap-2">
      <h4 class="h6 mb-0 me-auto">
        <span class="text-muted me-2">#<?= (int) $id ?></span>
        <?= date('D, j M Y · H:i', strtotime($visit['start_at'])) ?> – <?= date('H:i', strtotime($visit['end_at'])) ?>
      </h4>
      <span class="badge bg-<?= $badges[$status] ?? 'secondary' ?>"><?= htmlspecialchars($status) ?></span>
    </div>
    <div class="card-body">
      <?php if ($notice && $notice[2] === $id): ?>
        <div class="alert alert-<?= htmlspecialchars($notice[0]) ?>" role="alert"><?= htmlspecialchars($notice[1]) ?></div>
      <?php endif; ?>
      <div class="row g-3">
        <div class="col-lg-4">
          <div class="fw-semibold"><?= htmlspecialchars($visit['customer']) ?></div>
          <div class="small text-muted"><?= htmlspecialchars($visit['phone'] ?? '') ?></div>
          <div class="mt-2">
            <strong><?= htmlspecialchars($visit['pet']) ?></strong> · <?= htmlspecialchars($visit['species']) ?>
            <?php if ($visit['breed']): ?> · <?= htmlspecialchars($visit['breed']) ?><?php endif; ?>
          </div>
          <div class="small mt-2">
            <?php if ($visit['clinical'] && $status === 'Pending'): ?>
              <div>Provisional veterinarian · <?= htmlspecialchars($vets[$selected] ?? 'Needs review') ?></div>
            <?php elseif ($visit['assigned']): ?>
              <div>Assigned veterinarian · <?= htmlspecialchars($visit['assigned']) ?></div>
            <?php elseif (!$visit['clinical'] && $status !== 'Cancelled' && $status !== 'No-show'): ?>
              <div>No veterinarian required</div>
            <?php endif; ?>
            <?php if ($visit['preference']): ?>
              <div class="text-muted">Customer preference · <?= htmlspecialchars($visit['preference']) ?></div>
            <?php endif; ?>
          </div>
          <?php if ($visit['customer_notes']): ?>
            <div class="small text-muted mt-2">Notes · <?= htmlspecialchars($visit['customer_notes']) ?></div>
          <?php endif; ?>
        </div>
        <div class="col-lg-8">
          <?php foreach ($visit['services'] as $item): ?>
            <div class="d-flex justify-content-between gap-2 mb-2">
              <div>
                <div class="fw-semibold"><?= htmlspecialchars($item['service_name']) ?></div>
                <div class="small text-muted">
                  <?= date('H:i', strtotime($item['service_start'])) ?> – <?= date('H:i', strtotime($item['service_end'])) ?>
                  · <?= (int) $item['duration_minutes'] ?> min · <?= htmlspecialchars($item['service_status']) ?>
                </div>
                <?php if (!$item['reservations']): ?>
                  <div class="small text-muted">No reservation</div>
                <?php endif; ?>
                <?php foreach ($item['reservations'] as $r): ?>
                  <div class="small <?= $r['released_at'] ? 'text-muted' : 'fw-semibold' ?>">
                    <?= $r['released_at'] ? 'Released' : 'Reserved' ?> · <?= htmlspecialchars($r['reserved_vet'] ?? $r['resource_name']) ?>
                    · <?= date('H:i', strtotime($r['reserved_from'])) ?> – <?= date('H:i', strtotime($r['reserved_to'])) ?>
                  </div>
                <?php endforeach; ?>
              </div>
              <span class="<?= $item['service_status'] === 'Cancelled' ? 'text-muted text-decoration-line-through' : '' ?>">
                $<?= number_format((float) $item['unit_price'], 2) ?>
              </span>
            </div>
          <?php endforeach; ?>
          <div class="border-top pt-2 d-flex justify-content-between gap-2">
            <span class="text-muted">Estimated total</span>
            <strong>$<?= number_format($visit['total'], 2) ?></strong>
          </div>
        </div>
      </div>

      <?php if ($status === 'In progress'): ?>
        <p class="small text-muted mt-3 mb-0">
          Complete or cancel each service before closing the visit.
          <?php if ($visit['clinical']): ?>The assigned veterinarian must finalize the medical record for completed clinical work.<?php endif; ?>
        </p>
      <?php endif; ?>
      <?php if ($choices): ?>
        <div class="border-top mt-3 pt-3 d-flex flex-wrap align-items-end justify-content-between gap-3">
          <?php if ($pickVet): ?>
            <form method="post" class="d-flex flex-wrap align-items-end gap-2 mw-100">
              <?php
              adminVisitFields($id, $status);
              $state = adminAssignmentState($visit['vet_id'], $visit['services']);
              ?>
              <input type="hidden" name="expected_vet_id" value="<?= htmlspecialchars($state['vet_id']) ?>">
              <input type="hidden" name="expected_reservations" value="<?= htmlspecialchars($state['reservations']) ?>">
              <div class="mw-100">
                <label class="form-label small" for="vet-<?= (int) $id ?>">Veterinarian for all clinical services</label>
                <select class="form-select form-select-sm" id="vet-<?= (int) $id ?>" name="vet_id" required>
                  <option value="">Select veterinarian</option>
                  <?php foreach ($vets as $vetId => $name): ?>
                    <option value="<?= (int) $vetId ?>" <?= $selected === $vetId ? 'selected' : '' ?>><?= htmlspecialchars($name) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
              <?php if ($status === 'Pending'): ?>
                <button class="btn btn-primary btn-sm" name="status" value="Confirmed">Confirm visit</button>
              <?php endif; ?>
              <button class="btn btn-outline-primary btn-sm" name="status" value="reassign">
                <?= $status === 'Pending' ? 'Change provisional vet' : 'Reassign vet' ?>
              </button>
            </form>
          <?php endif; ?>
          <form method="post" class="d-flex gap-2 flex-wrap ms-auto">
            <?php adminVisitFields($id, $status); ?>
            <?php foreach ($choices as $next): ?>
              <?php
              if (($pickVet && $next === 'Confirmed') || ($next === 'No-show' && !$visit['started'])) {
                  continue;
              }
              $closing = in_array($next, ['Cancelled','No-show'], true);
              ?>
              <button name="status" value="<?= htmlspecialchars($next) ?>"
                class="btn btn-sm <?= $closing ? 'btn-outline-danger' : 'btn-primary' ?>"
                <?php if ($closing): ?>onclick="return confirm('<?= $labels[$next] ?> and release the reserved time?')"<?php endif; ?>>
                <?= $labels[$next] ?>
              </button>
            <?php endforeach; ?>
          </form>
        </div>
      <?php endif; ?>
    </div>
  </article>
<?php endforeach; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
