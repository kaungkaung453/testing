<?php
$pageTitle = 'Clinic Reports';
require_once __DIR__ . '/../includes/auth_guard.php';
requireRole('admin');

// 1. Summary KPIs
$kpiUsers = $pdo->query("SELECT role, COUNT(*) AS total FROM users GROUP BY role")->fetchAll();
$roleCounts = ['customer' => 0, 'vet' => 0, 'admin' => 0];
foreach ($kpiUsers as $row) {
    $roleCounts[$row['role']] = (int) $row['total'];
}

$totalPets = (int) $pdo->query("SELECT COUNT(*) FROM pets")->fetchColumn();

$revenueRow = $pdo->query("
    SELECT
        COALESCE(SUM(CASE WHEN payment_status = 'Paid' THEN total_amount ELSE 0 END), 0) AS paid_total,
        COALESCE(SUM(CASE WHEN payment_status = 'Unpaid' THEN total_amount ELSE 0 END), 0) AS unpaid_total,
        COUNT(*) AS invoice_count
    FROM invoices
")->fetch();

// 2. Appointments by status
$apptStatusRows = $pdo->query("
    SELECT status, COUNT(*) AS total
    FROM appointments
    GROUP BY status
    ORDER BY FIELD(status, 'Pending', 'Confirmed', 'Completed', 'Cancelled')
")->fetchAll();

// 3. Top booked services
$topServices = $pdo->query("
    SELECT
        s.name,
        s.category,
        COUNT(aps.service_id) AS bookings,
        COALESCE(SUM(aps.unit_price), 0) AS gross_value
    FROM appointment_services aps
    INNER JOIN services s ON aps.service_id = s.service_id
    GROUP BY s.service_id, s.name, s.category
    ORDER BY bookings DESC, gross_value DESC
    LIMIT 10
")->fetchAll();

// 4. Upcoming vaccinations (next 60 days)
$upcomingVax = $pdo->query("
    SELECT
        p.name AS pet_name,
        p.species,
        c.full_name AS owner_name,
        mr.vaccine_name,
        mr.next_vaccination_date
    FROM medical_records mr
    INNER JOIN pets p ON mr.pet_id = p.pet_id
    INNER JOIN users c ON p.owner_id = c.user_id
    WHERE mr.next_vaccination_date IS NOT NULL
      AND mr.next_vaccination_date >= CURDATE()
    ORDER BY mr.next_vaccination_date ASC
    LIMIT 10
")->fetchAll();

$badgeMap = [
    'Pending'   => 'warning text-dark',
    'Confirmed' => 'info text-dark',
    'Completed' => 'success',
    'Cancelled' => 'secondary',
];

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <h3 class="mb-0">Clinic Reports &amp; Summary</h3>
  <button onclick="window.print()" class="btn btn-outline-secondary btn-sm d-print-none">Print Report</button>
</div>

<div class="row g-3 mb-4">
  <div class="col-md-3">
    <div class="card shadow-sm h-100">
      <div class="card-body">
        <div class="text-muted small">Paid Revenue</div>
        <div class="fs-4 fw-bold text-success">$<?= number_format((float) $revenueRow['paid_total'], 2) ?></div>
        <div class="small text-muted">From <?= (int) $revenueRow['invoice_count'] ?> total invoice(s)</div>
      </div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="card shadow-sm h-100">
      <div class="card-body">
        <div class="text-muted small">Unpaid Balance</div>
        <div class="fs-4 fw-bold text-warning">$<?= number_format((float) $revenueRow['unpaid_total'], 2) ?></div>
        <div class="small text-muted">Pending settlement</div>
      </div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="card shadow-sm h-100">
      <div class="card-body">
        <div class="text-muted small">Registered Pets</div>
        <div class="fs-4 fw-bold"><?= $totalPets ?></div>
        <div class="small text-muted">Owned by <?= $roleCounts['customer'] ?> customer(s)</div>
      </div>
    </div>
  </div>
  <div class="col-md-3">
    <div class="card shadow-sm h-100">
      <div class="card-body">
        <div class="text-muted small">Active Vets</div>
        <div class="fs-4 fw-bold"><?= $roleCounts['vet'] ?></div>
        <div class="small text-muted"><?= $roleCounts['admin'] ?> admin(s)</div>
      </div>
    </div>
  </div>
</div>

<div class="row g-4">
  <div class="col-lg-5">
    <div class="card shadow-sm mb-4">
      <div class="card-header bg-white fw-semibold">Appointments by Status</div>
      <div class="card-body p-0">
        <?php if (empty($apptStatusRows)): ?>
          <div class="p-3 text-muted small">No appointments recorded yet.</div>
        <?php else: ?>
          <table class="table mb-0 align-middle">
            <thead class="table-light">
              <tr>
                <th>Status</th>
                <th class="text-end">Count</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($apptStatusRows as $row): ?>
                <?php $cls = $badgeMap[$row['status']] ?? 'secondary'; ?>
                <tr>
                  <td><span class="badge bg-<?= $cls ?>"><?= htmlspecialchars($row['status']) ?></span></td>
                  <td class="text-end fw-semibold"><?= (int) $row['total'] ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    </div>

    <div class="card shadow-sm">
      <div class="card-header bg-white fw-semibold">Upcoming Vaccinations</div>
      <div class="card-body p-0">
        <?php if (empty($upcomingVax)): ?>
          <div class="p-3 text-muted small">No upcoming vaccinations scheduled.</div>
        <?php else: ?>
          <table class="table mb-0 align-middle small">
            <thead class="table-light">
              <tr>
                <th>Pet / Owner</th>
                <th>Vaccine</th>
                <th class="text-end">Due Date</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($upcomingVax as $vx): ?>
                <tr>
                  <td>
                    <div class="fw-semibold"><?= htmlspecialchars($vx['pet_name']) ?> (<?= htmlspecialchars($vx['species']) ?>)</div>
                    <div class="text-muted"><?= htmlspecialchars($vx['owner_name']) ?></div>
                  </td>
                  <td><?= htmlspecialchars($vx['vaccine_name'] ?? '—') ?></td>
                  <td class="text-end fw-semibold"><?= htmlspecialchars($vx['next_vaccination_date']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-7">
    <div class="card shadow-sm">
      <div class="card-header bg-white fw-semibold">Top Booked Services</div>
      <div class="card-body p-0">
        <?php if (empty($topServices)): ?>
          <div class="p-3 text-muted small">No service bookings recorded yet.</div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover mb-0 align-middle">
              <thead class="table-light">
                <tr>
                  <th>Service</th>
                  <th>Category</th>
                  <th class="text-center">Bookings</th>
                  <th class="text-end">Gross Value</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($topServices as $ts): ?>
                  <tr>
                    <td class="fw-semibold"><?= htmlspecialchars($ts['name']) ?></td>
                    <td class="text-muted"><?= htmlspecialchars($ts['category']) ?></td>
                    <td class="text-center"><?= (int) $ts['bookings'] ?></td>
                    <td class="text-end fw-semibold">$<?= number_format((float) $ts['gross_value'], 2) ?></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
