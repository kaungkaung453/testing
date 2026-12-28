<?php
$pageTitle = 'Manage Appointments';
require_once __DIR__ . '/../includes/service_execution.php';
require_once __DIR__ . '/../includes/classification_review.php';
requireRole('admin');
header('Cache-Control: no-store');

$adminId = (int) $_SESSION['user_id'];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $id = $_POST['appt_id'] ?? '';
    $vet = $_POST['vet_id'] ?? '';
    $expected = $_POST['expected_status'] ?? '';
    $target = $_POST['status'] ?? '';
    $action = $_POST['action'] ?? '';
    $itemId = $_POST['appointment_service_id'] ?? '';
    $serviceStatus = $_POST['expected_service_status'] ?? '';
    $reason = $_POST['cancellation_reason'] ?? '';
    $validId = static fn($value) => is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value)
        && $value <= 4294967295;
    if (!in_array($action, ['update_appt', 'update_service', 'close_cancelled_visit', 'review_classification'], true) || !$validId($id)
        || ($action === 'review_classification' && (!$validId($itemId) || $target !== '' || $vet !== ''))
        || ($vet !== '' && !$validId($vet))
        || ($action === 'close_cancelled_visit' && ($expected !== 'In progress' || $target !== 'Cancelled'
            || !is_string($reason) || $vet !== '' || $itemId !== '' || $serviceStatus !== ''))
        || ($action === 'update_service' && (!$validId($itemId) || $expected !== 'In progress'
            || !is_string($serviceStatus) || !is_string($reason) || $vet !== ''))
        || !is_string($expected) || !is_string($target) || $expected === ''
        || ($action !== 'review_classification' && $target === '')) {
        http_response_code(400);
        exit('Invalid appointment request.');
    }
    try {
        if ($action === 'review_classification') {
            resolveHistoricalClassification($pdo, reviewerConnection($pdo), (int) $id, (int) $itemId, $_POST);
            $message = 'Historical classification resolved and audited.';
        } elseif ($action === 'close_cancelled_visit') {
            updateAdminAppointment($pdo, (int) $id, $expected, 'Cancelled', null, closureReason: $reason);
            $message = 'Visit closed as cancelled. All remaining reservations have been released.';
        } elseif ($action === 'update_service') {
            updateAppointmentService($pdo, (int) $id, (int) $itemId, $serviceStatus, $target, $reason);
            $message = "Service status changed to $target.";
        } else {
            updateAdminAppointment($pdo, (int) $id, $expected, $target, $vet === '' ? null : (int) $vet, [
                'vet_id' => $_POST['expected_vet_id'] ?? null,
                'reservations' => $_POST['expected_reservations'] ?? null,
            ]);
            $message = $target === 'reassign' ? 'Veterinarian reservation updated.' : "Status changed to $target.";
        }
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
$canReview = classificationReviewEnabled($pdo);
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

function adminVisitFields(int $id, string $status, string $action = 'update_appt'): void
{
    echo csrfField();
    ?>
    <input type="hidden" name="action" value="<?= htmlspecialchars($action) ?>">
    <input type="hidden" name="appt_id" value="<?= $id ?>">
    <input type="hidden" name="expected_status" value="<?= htmlspecialchars($status) ?>">
    <?php
}

function adminServiceFields(int $id, array $item): void
{
    adminVisitFields($id, 'In progress', 'update_service');
    ?>
    <input type="hidden" name="appointment_service_id" value="<?= (int) $item['id'] ?>">
    <input type="hidden" name="expected_service_status" value="<?= htmlspecialchars($item['service_status']) ?>">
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
  $allCancelled = $status === 'In progress' && allServicesCancelled(array_column($visit['services'], 'service_status'));
  $choices = $allCancelled ? [] : (ADMIN_VISIT_TRANSITIONS[$status] ?? []);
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
                <div class="fw-semibold">
                  <?= htmlspecialchars($item['service_name']) ?>
                  <span class="badge bg-<?= $badges[$item['service_status']] ?? 'secondary' ?>">
                    <?= htmlspecialchars($item['service_status']) ?>
                  </span>
                </div>
                <div class="small text-muted">
                  <?= date('H:i', strtotime($item['service_start'])) ?> – <?= date('H:i', strtotime($item['service_end'])) ?>
                  · <?= (int) $item['duration_minutes'] ?> min
                </div>
                <?php if (!$item['reservations']): ?>
                  <div class="small text-muted">No reservation</div>
                <?php endif; ?>
                <?php if ($item['requires_vet'] && array_key_exists('is_vaccination', $item) && $item['is_vaccination'] === null): ?>
                  <?php $sid = (int) $item['id']; ?>
                  <div class="small fw-semibold text-danger mt-2">Vaccination classification unresolved · Service #<?= $sid ?></div>
                  <?php if ($canReview): ?>
                    <details class="mt-1">
                      <summary class="small">Review historical classification</summary>
                      <form method="post" class="mt-2" onsubmit="return confirm('Record this permanent classification and audit the decision?')">
                        <?php adminVisitFields($id, $status, 'review_classification'); ?>
                        <input type="hidden" name="appointment_service_id" value="<?= $sid ?>">
                        <input type="hidden" name="expected_classification" value="unknown">
                        <p class="small">Use verified booking evidence. Leave unresolved if uncertain.</p>
                        <label class="form-label" for="class-<?= $sid ?>">Booked service type</label>
                        <select id="class-<?= $sid ?>" class="form-select mb-2" name="classification" required>
                          <option value="">Choose</option><option value="1">Vaccination</option><option value="0">Other clinical service</option>
                        </select>
                        <label class="form-label" for="source-<?= $sid ?>">Evidence reference</label>
                        <input class="form-control mb-2" id="source-<?= $sid ?>" name="evidence" maxlength="500" required>
                        <label class="form-label" for="review-<?= $sid ?>">Decision reason</label>
                        <textarea class="form-control mb-2" id="review-<?= $sid ?>" name="reason" maxlength="1000" required></textarea>
                        <button class="btn btn-outline-primary btn-sm">Resolve permanently</button>
                      </form>
                    </details>
                  <?php else: ?>
                    <div class="small text-muted">Restricted reviewer access required.</div>
                  <?php endif; ?>
                <?php endif; ?>
                <?php foreach ($item['reservations'] as $r): ?>
                  <div class="small <?= $r['released_at'] ? 'text-muted' : 'fw-semibold' ?>">
                    <?= $r['released_at'] ? 'Released' : 'Reserved' ?> · <?= htmlspecialchars($r['reserved_vet'] ?? $r['resource_name']) ?>
                    · <?= date('H:i', strtotime($r['reserved_from'])) ?> – <?= date('H:i', strtotime($r['reserved_to'])) ?>
                  </div>
                <?php endforeach; ?>
                <?php if ($item['service_status'] === 'Cancelled' && !$item['requires_vet']): ?>
                  <div class="small text-muted">Reason for cancellation · <?= htmlspecialchars($item['cancellation_reason']) ?></div>
                <?php endif; ?>
                <?php if ($status === 'In progress' && isset(SERVICE_TRANSITIONS[$item['service_status']])): ?>
                  <?php if ($item['requires_vet']): ?>
                    <div class="small text-muted mt-1">Only the assigned veterinarian can update this service.</div>
                  <?php else: ?>
                    <?php $pending = $item['service_status'] === 'Pending'; ?>
                    <div class="d-flex flex-wrap align-items-start gap-2 mt-2 mb-2">
                      <form method="post">
                        <?php adminServiceFields($id, $item); ?>
                        <button class="btn btn-sm btn-primary" name="status" value="<?= $pending ? 'In progress' : 'Completed' ?>">
                          <?= $pending ? 'Start service' : 'Complete service' ?>
                        </button>
                      </form>
                      <details class="mw-100">
                        <summary class="small text-danger py-1">Cancel service</summary>
                        <form method="post" class="mt-1">
                          <?php adminServiceFields($id, $item); ?>
                          <label class="form-label small" for="reason-<?= (int) $item['id'] ?>">Reason for cancellation</label>
                          <textarea id="reason-<?= (int) $item['id'] ?>" name="cancellation_reason" required
                            class="form-control form-control-sm mb-2" rows="2"></textarea>
                          <button class="btn btn-sm btn-outline-danger" name="status" value="Cancelled">Confirm cancellation</button>
                        </form>
                      </details>
                    </div>
                  <?php endif; ?>
                <?php endif; ?>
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

      <?php if ($allCancelled): ?>
        <form method="post" class="border-top mt-3 pt-3">
          <?php adminVisitFields($id, $status, 'close_cancelled_visit'); ?>
          <p class="small text-muted mb-2">
            All services were cancelled. Closing this visit releases the remaining reservations without billing.
          </p>
          <label class="form-label small" for="closure-<?= (int) $id ?>">Reason for cancelling the appointment</label>
          <div class="d-flex flex-wrap align-items-end gap-2">
            <textarea id="closure-<?= (int) $id ?>" name="cancellation_reason" required
              class="form-control form-control-sm" rows="2"></textarea>
            <button class="btn btn-sm btn-outline-danger" name="status" value="Cancelled">Close visit as cancelled</button>
          </div>
        </form>
      <?php elseif ($status === 'In progress'): ?>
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
