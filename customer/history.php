<?php
$pageTitle = 'Medical History';
require_once __DIR__ . '/../includes/auth_guard.php';
requireRole('customer');

$customerId = (int) $_SESSION['user_id'];
$selectedPetId = (int) ($_GET['pet_id'] ?? 0);

// Fetch customer's pets for filter dropdown
$petsStmt = $pdo->prepare("
    SELECT pet_id, name, species
    FROM pets
    WHERE owner_id = :owner_id
    ORDER BY name ASC
");
$petsStmt->execute(['owner_id' => $customerId]);
$pets = $petsStmt->fetchAll();

$query = "
    SELECT
        mr.record_id,
        mr.appt_id,
        mr.exam_date,
        mr.weight_kg,
        mr.symptoms,
        mr.diagnosis,
        mr.treatment,
        mr.vaccine_name,
        mr.next_vaccination_date,
        p.name AS pet_name,
        p.species AS pet_species,
        v.full_name AS vet_name
    FROM medical_records mr
    INNER JOIN pets p ON mr.pet_id = p.pet_id
    INNER JOIN users v ON mr.vet_id = v.user_id
    WHERE p.owner_id = :owner_id
";
$params = ['owner_id' => $customerId];

if ($selectedPetId > 0) {
    $query .= " AND p.pet_id = :pet_id";
    $params['pet_id'] = $selectedPetId;
}

$query .= " ORDER BY mr.exam_date DESC, mr.record_id DESC";

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$records = $stmt->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
  <h3 class="mb-0">Pet Medical History</h3>

  <?php if (!empty($pets)): ?>
    <form method="GET" action="" class="d-flex align-items-center gap-2">
      <select name="pet_id" class="form-select form-select-sm" style="width: 180px;" onchange="this.form.submit()">
        <option value="0">All My Pets</option>
        <?php foreach ($pets as $pet): ?>
          <?php $pid = (int) $pet['pet_id']; ?>
          <option value="<?= $pid ?>" <?= ($selectedPetId === $pid) ? 'selected' : '' ?>>
            <?= htmlspecialchars($pet['name']) ?> (<?= htmlspecialchars($pet['species']) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </form>
  <?php endif; ?>
</div>

<?php if (empty($records)): ?>
  <div class="card shadow-sm">
    <div class="card-body p-4 text-center text-muted">
      No medical records found yet. Once a veterinarian completes an examination for your pet, the record will appear here.
    </div>
  </div>
<?php else: ?>
  <div class="row g-3">
    <?php foreach ($records as $rec): ?>
      <div class="col-12">
        <div class="card shadow-sm">
          <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
              <strong><?= htmlspecialchars($rec['pet_name']) ?></strong>
              <span class="text-muted small">(<?= htmlspecialchars($rec['pet_species']) ?>)</span>
              &middot; Exam Date: <span class="fw-semibold"><?= htmlspecialchars($rec['exam_date']) ?></span>
              &middot; <span class="text-muted small">Dr. <?= htmlspecialchars($rec['vet_name']) ?></span>
            </div>
            <span class="badge bg-light text-dark border">Appt #<?= (int) $rec['appt_id'] ?></span>
          </div>
          <div class="card-body">
            <div class="row g-3">
              <div class="col-md-4">
                <div class="small text-muted">Diagnosis</div>
                <div class="fw-semibold"><?= nl2br(htmlspecialchars($rec['diagnosis'])) ?></div>
              </div>
              <div class="col-md-4">
                <div class="small text-muted">Treatment / Prescription</div>
                <div><?= nl2br(htmlspecialchars($rec['treatment'])) ?></div>
              </div>
              <div class="col-md-4">
                <div class="small text-muted">Symptoms &amp; Weight</div>
                <div><?= !empty($rec['symptoms']) ? nl2br(htmlspecialchars($rec['symptoms'])) : '<span class="text-muted">—</span>' ?></div>
                <?php if ($rec['weight_kg'] !== null): ?>
                  <div class="small text-muted mt-1">Weight recorded: <strong><?= htmlspecialchars($rec['weight_kg']) ?> kg</strong></div>
                <?php endif; ?>
              </div>

              <?php if (!empty($rec['vaccine_name']) || !empty($rec['next_vaccination_date'])): ?>
                <div class="col-12">
                  <div class="p-2 px-3 bg-info-subtle text-info-emphasis rounded small d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                      <strong>Vaccine:</strong> <?= htmlspecialchars($rec['vaccine_name'] ?? 'Not specified') ?>
                    </div>
                    <?php if (!empty($rec['next_vaccination_date'])): ?>
                      <div>
                        <strong>Next Vaccination Due:</strong> <?= htmlspecialchars($rec['next_vaccination_date']) ?>
                      </div>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
