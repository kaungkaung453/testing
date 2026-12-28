<?php
$pageTitle = 'Medical History';
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/clinical_documentation.php';
requireRole('customer');
header('Cache-Control: no-store');
if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    exit('This page is read-only.');
}

$customerId = (int) $_SESSION['user_id'];
$filter = $_GET['pet_id'] ?? '0';
if (!is_string($filter) || !preg_match('/^(0|[1-9][0-9]{0,9})$/D', $filter) || $filter > 4294967295) {
    http_response_code(400);
    exit('Invalid pet filter.');
}
$selectedPetId = (int) $filter;
$pets = bookingQuery($pdo, 'SELECT pet_id, name, species, is_active FROM pets
    WHERE owner_id = ? ORDER BY is_active DESC, name, pet_id', [$customerId])->fetchAll();

// Archived patients retain their history. Do not select internal clinical notes,
// appointment notes, drafts or amendment data for the owner view.
$sql = 'SELECT m.appt_id, m.record_id, m.exam_date, m.diagnosis, m.treatment, m.weight_kg,
               p.name AS pet_name, p.species, p.breed, p.is_active, v.full_name AS vet_name
        FROM medical_records m
        JOIN appointments a ON a.appt_id = m.appt_id
        JOIN pets p ON p.pet_id = a.pet_id AND p.owner_id = a.customer_id
        JOIN users v ON v.user_id = m.vet_id
        WHERE a.customer_id = ? AND m.finalised_at IS NOT NULL';
$params = [$customerId];
if ($selectedPetId) {
    $sql .= ' AND p.pet_id = ?';
    $params[] = $selectedPetId;
}
$rows = bookingQuery($pdo, $sql . ' ORDER BY m.exam_date DESC, m.record_id DESC', $params);
$records = withClinicalDocuments($pdo, array_column($rows->fetchAll(), null, 'appt_id'));
$today = date('Y-m-d');
$upcoming = [];
foreach ($records as $record) {
    foreach ($record['vaccinations'] ?? [] as $dose) {
        if ($dose['next_due_date'] !== null && $dose['next_due_date'] >= $today) {
            $upcoming[] = $dose + ['pet' => $record['pet_name'], 'appt_id' => $record['appt_id']];
        }
    }
}
usort($upcoming, fn($a, $b) => $a['next_due_date'] <=> $b['next_due_date']);
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row align-items-center g-3 mb-4">
  <div class="col-md">
    <h3 class="mb-1">Pet Medical History</h3>
    <div class="text-muted small">Finalized examinations and care instructions</div>
  </div>
  <?php if ($pets): ?>
    <form method="get" class="col-md-6 col-lg-5 col-xl-4 d-flex gap-2">
      <label class="visually-hidden" for="pet-filter">Filter by pet</label>
      <select id="pet-filter" name="pet_id" class="form-select" style="min-width: 0">
        <option value="0">All my pets</option>
        <?php foreach ($pets as $pet): ?>
          <option value="<?= (int) $pet['pet_id'] ?>" <?= $selectedPetId === $pet['pet_id'] ? 'selected' : '' ?>>
            <?= htmlspecialchars($pet['name'] . ' (' . $pet['species'] . ')') ?><?= $pet['is_active'] ? '' : ' · Archived' ?>
          </option>
        <?php endforeach; ?>
      </select>
      <button class="btn btn-outline-primary" type="submit">Filter</button>
    </form>
  <?php endif; ?>
</div>

<?php if (!$records): ?>
  <div class="card shadow-sm p-4 text-center text-muted">
    <h4 class="h5">No finalized records yet</h4>
    <p class="mb-0">Examinations appear here once your veterinarian finalizes them.</p>
    <?php if ($selectedPetId): ?><a class="mt-2" href="history.php">Show all my pets</a><?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($upcoming): ?>
  <section class="card shadow-sm mb-4 text-break">
    <h4 class="card-header h6">Upcoming vaccination dates</h4>
    <ul class="list-group list-group-flush">
      <?php foreach ($upcoming as $due): ?>
        <li class="list-group-item d-flex flex-wrap align-items-center gap-2 py-3">
          <strong><?= htmlspecialchars($due['next_due_date']) ?></strong>
          <span class="me-auto"><?= htmlspecialchars($due['pet'] . ' · ' . $due['vaccine_name']) ?></span>
          <a href="#exam-<?= (int) $due['appt_id'] ?>">View exam</a>
        </li>
      <?php endforeach; ?>
    </ul>
  </section>
<?php endif; ?>

<?php foreach ($records as $record): ?>
  <article class="card shadow-sm mb-3 text-break" id="exam-<?= (int) $record['appt_id'] ?>">
    <div class="card-header d-flex flex-wrap align-items-center gap-2">
      <div class="me-auto">
        <h4 class="h5 mb-1"><?= htmlspecialchars($record['pet_name']) ?>
          <?php if (!$record['is_active']): ?><span class="badge bg-secondary">Archived</span><?php endif; ?>
        </h4>
        <div class="small text-muted">
          <?= htmlspecialchars(implode(' · ', array_filter([$record['species'], $record['breed']]))) ?>
          <?php if ($record['weight_kg'] !== null): ?> · <?= htmlspecialchars($record['weight_kg']) ?> kg at exam<?php endif; ?>
        </div>
      </div>
      <div>
        <strong>Exam <?= htmlspecialchars($record['exam_date']) ?></strong>
        <div class="small text-muted"><?= htmlspecialchars($record['vet_name']) ?></div>
      </div>
    </div>
    <div class="card-body">
      <div class="row g-3">
        <?php foreach (['diagnosis' => 'Diagnosis', 'treatment' => 'Treatment'] as $field => $title): ?>
          <section class="col-md-6">
            <h5 class="h6"><?= $title ?></h5>
            <?= nl2br(htmlspecialchars($record[$field])) ?>
          </section>
        <?php endforeach; ?>
      </div>
      <?php if (!empty($record['prescriptions'])): ?>
        <h5 class="h6 border-top pt-3 mt-3">Prescriptions</h5>
        <?php foreach ($record['prescriptions'] as $rx): ?>
          <div class="mt-2">
            <strong><?= htmlspecialchars($rx['medication_name']) ?></strong>
            <div><?= htmlspecialchars(implode(' · ', [$rx['dosage'], $rx['frequency'], $rx['duration']])) ?></div>
            <?php if ($rx['instructions'] !== null): ?>
              <div class="small text-muted"><?= nl2br(htmlspecialchars($rx['instructions'])) ?></div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
      <?php if (!empty($record['vaccinations'])): ?>
        <h5 class="h6 border-top pt-3 mt-3">Vaccinations</h5>
        <?php foreach ($record['vaccinations'] as $dose): ?>
          <div class="mt-2 d-flex flex-wrap gap-2">
            <strong><?= htmlspecialchars($dose['vaccine_name']) ?></strong>
            <span>Given <?= htmlspecialchars($dose['administered_at']) ?></span>
            <?php if ($dose['next_due_date'] !== null): ?>
              <span>Next due <?= htmlspecialchars($dose['next_due_date']) ?></span>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </article>
<?php endforeach; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
