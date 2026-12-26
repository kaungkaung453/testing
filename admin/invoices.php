<?php
$pageTitle = 'Manage Invoices';
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/csrf.php';
requireRole('admin');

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
    if (!in_array($action, ['generate', 'mark_paid'], true)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }
    $rawId = $_POST[$action === 'generate' ? 'appt_id' : 'invoice_id'] ?? '';
    if (!(preg_match('/^[1-9][0-9]{0,9}$/D', $rawId) && $rawId <= 4294967295)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }


    if ($action === 'generate') {
        $apptId = (int) $rawId;
        if ($apptId <= 0) {
            $error = 'Invalid appointment selected.';
        } else {
            // Check if invoice already exists for this appointment
            $existsStmt = $pdo->prepare("SELECT invoice_id FROM invoices WHERE appt_id = :appt_id LIMIT 1");
            $existsStmt->execute(['appt_id' => $apptId]);
            if ($existsStmt->fetch()) {
                $error = 'An invoice already exists for appointment #' . $apptId . '.';
            } else {
                // Verify appointment is Completed
                $apptStmt = $pdo->prepare("
                    SELECT appt_id, customer_id, status
                    FROM appointments
                    WHERE appt_id = :appt_id
                    LIMIT 1
                ");
                $apptStmt->execute(['appt_id' => $apptId]);
                $appt = $apptStmt->fetch();

                if (!$appt || $appt['status'] !== 'Completed') {
                    $error = 'Invoices can only be generated for Completed appointments.';
                } else {
                    // Fetch services snapshot from appointment_services
                    $srvStmt = $pdo->prepare("
                        SELECT aps.service_id, s.name, aps.unit_price
                        FROM appointment_services aps
                        INNER JOIN services s ON aps.service_id = s.service_id
                        WHERE aps.appt_id = :appt_id
                    ");
                    $srvStmt->execute(['appt_id' => $apptId]);
                    $items = $srvStmt->fetchAll();

                    $totalAmount = 0.0;
                    foreach ($items as $item) {
                        $totalAmount += (float) $item['unit_price'];
                    }

                    try {
                        $pdo->beginTransaction();

                        $insInv = $pdo->prepare("
                            INSERT INTO invoices (appt_id, total_amount, payment_status)
                            VALUES (:appt_id, :total_amount, 'Unpaid')
                        ");
                        $insInv->execute([
                            'appt_id'      => $apptId,
                            'total_amount' => number_format($totalAmount, 2, '.', ''),
                        ]);
                        $invoiceId = (int) $pdo->lastInsertId();

                        $insItem = $pdo->prepare("
                            INSERT INTO invoice_items (invoice_id, description, quantity, unit_price, line_total)
                            VALUES (:invoice_id, :description, 1, :unit_price, :line_total)
                        ");
                        foreach ($items as $item) {
                            $price = number_format((float) $item['unit_price'], 2, '.', '');
                            $insItem->execute([
                                'invoice_id'  => $invoiceId,
                                'description' => $item['name'],
                                'unit_price'  => $price,
                                'line_total'  => $price,
                            ]);
                        }

                        $pdo->commit();
                        $success = 'Invoice #' . $invoiceId . ' generated for Appointment #' . $apptId . '.';
                    } catch (Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        logPawCareError('Invoice generation failed', $e);
                        $error = 'Could not generate the invoice. Please try again later.';
                    }
                }
            }
        }
    } elseif ($action === 'mark_paid') {
        $invoiceId = (int) $rawId;
        if ($invoiceId > 0) {
            $upd = $pdo->prepare("
                UPDATE invoices
                SET payment_status = 'Paid'
                WHERE invoice_id = :invoice_id
            ");
            $upd->execute(['invoice_id' => $invoiceId]);
            $success = 'Invoice #' . $invoiceId . ' marked as Paid.';
        }
    }
}

// Completed appointments that do NOT have an invoice yet
$readyStmt = $pdo->query("
    SELECT
        a.appt_id,
        a.appt_date,
        a.time_slot,
        c.full_name AS customer_name,
        p.name AS pet_name
    FROM appointments a
    INNER JOIN users c ON a.customer_id = c.user_id
    INNER JOIN pets p ON a.pet_id = p.pet_id
    LEFT JOIN invoices i ON a.appt_id = i.appt_id
    WHERE a.status = 'Completed' AND i.invoice_id IS NULL
    ORDER BY a.appt_date DESC, a.appt_id DESC
");
$readyAppointments = $readyStmt->fetchAll();

// Existing invoices
$invStmt = $pdo->query("
    SELECT
        i.invoice_id,
        i.appt_id,
        i.total_amount,
        i.payment_status,
        i.issued_at,
        a.appt_date,
        c.full_name AS customer_name,
        p.name AS pet_name
    FROM invoices i
    INNER JOIN appointments a ON i.appt_id = a.appt_id
    INNER JOIN users c ON a.customer_id = c.user_id
    INNER JOIN pets p ON a.pet_id = p.pet_id
    ORDER BY i.issued_at DESC, i.invoice_id DESC
");
$invoices = $invStmt->fetchAll();

// Fetch line items grouped by invoice_id
$itemsByInvoice = [];
if (!empty($invoices)) {
    $invIds = array_map(static fn($row) => (int) $row['invoice_id'], $invoices);
    $placeholders = implode(',', array_fill(0, count($invIds), '?'));
    $itemStmt = $pdo->prepare("
        SELECT invoice_id, description, unit_price, line_total
        FROM invoice_items
        WHERE invoice_id IN ($placeholders)
        ORDER BY item_id ASC
    ");
    $itemStmt->execute($invIds);
    foreach ($itemStmt->fetchAll() as $row) {
        $itemsByInvoice[(int) $row['invoice_id']][] = $row;
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <h3 class="mb-0">Clinic Invoices</h3>
</div>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>

<div class="card shadow-sm mb-4">
  <div class="card-header bg-white fw-semibold">Ready to Invoice (Completed Appointments)</div>
  <div class="card-body p-0">
    <?php if (empty($readyAppointments)): ?>
      <div class="p-3 text-muted small">All completed appointments have been invoiced.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th>Appt #</th>
              <th>Date &amp; Time</th>
              <th>Owner</th>
              <th>Pet</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($readyAppointments as $ra): ?>
              <tr>
                <td>#<?= (int) $ra['appt_id'] ?></td>
                <td><?= htmlspecialchars($ra['appt_date']) ?> &middot; <?= htmlspecialchars($ra['time_slot']) ?></td>
                <td><?= htmlspecialchars($ra['customer_name']) ?></td>
                <td><?= htmlspecialchars($ra['pet_name']) ?></td>
                <td class="text-end">
                  <form method="POST" action="" class="d-inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="generate">
                    <input type="hidden" name="appt_id" value="<?= (int) $ra['appt_id'] ?>">
                    <button type="submit" class="btn btn-primary btn-sm">Generate Invoice</button>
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

<div class="card shadow-sm">
  <div class="card-header bg-white fw-semibold">Issued Invoices (<?= count($invoices) ?>)</div>
  <div class="card-body p-0">
    <?php if (empty($invoices)): ?>
      <div class="p-4 text-center text-muted">No invoices issued yet.</div>
    <?php else: ?>
      <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
          <thead class="table-light">
            <tr>
              <th>Invoice #</th>
              <th>Appt / Date</th>
              <th>Owner &amp; Pet</th>
              <th>Line Items</th>
              <th>Total</th>
              <th>Status</th>
              <th class="text-end">Action</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($invoices as $inv): ?>
              <?php
              $iid = (int) $inv['invoice_id'];
              $lines = $itemsByInvoice[$iid] ?? [];
              $isPaid = ($inv['payment_status'] === 'Paid');
              ?>
              <tr>
                <td class="fw-semibold">#<?= $iid ?></td>
                <td>
                  <div>Appt #<?= (int) $inv['appt_id'] ?></div>
                  <div class="small text-muted"><?= htmlspecialchars($inv['appt_date']) ?></div>
                </td>
                <td>
                  <div><?= htmlspecialchars($inv['customer_name']) ?></div>
                  <div class="small text-muted">Pet: <?= htmlspecialchars($inv['pet_name']) ?></div>
                </td>
                <td>
                  <?php if (empty($lines)): ?>
                    <span class="text-muted small">—</span>
                  <?php else: ?>
                    <ul class="list-unstyled mb-0 small">
                      <?php foreach ($lines as $l): ?>
                        <li><?= htmlspecialchars($l['description']) ?> ($<?= number_format((float) $l['line_total'], 2) ?>)</li>
                      <?php endforeach; ?>
                    </ul>
                  <?php endif; ?>
                </td>
                <td class="fw-semibold">$<?= number_format((float) $inv['total_amount'], 2) ?></td>
                <td>
                  <span class="badge bg-<?= $isPaid ? 'success' : 'warning text-dark' ?>">
                    <?= htmlspecialchars($inv['payment_status']) ?>
                  </span>
                </td>
                <td class="text-end">
                  <?php if (!$isPaid): ?>
                    <form method="POST" action="" class="d-inline">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="mark_paid">
                      <input type="hidden" name="invoice_id" value="<?= $iid ?>">
                      <button type="submit" class="btn btn-outline-success btn-sm">Mark Paid</button>
                    </form>
                  <?php else: ?>
                    <span class="text-muted small">Settled</span>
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
