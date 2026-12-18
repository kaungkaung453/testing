<?php
$pageTitle = 'My Pets';
require_once __DIR__ . '/../includes/auth_guard.php';
requireRole('customer');

$ownerId = (int) $_SESSION['user_id'];
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'create';

    if ($action === 'delete') {
        $petId = (int) ($_POST['pet_id'] ?? 0);
        if ($petId > 0) {
            $delStmt = $pdo->prepare("DELETE FROM pets WHERE pet_id = :pet_id AND owner_id = :owner_id");
            $delStmt->execute([
                'pet_id'   => $petId,
                'owner_id' => $ownerId,
            ]);
            if ($delStmt->rowCount() > 0) {
                $success = 'Pet profile removed.';
            } else {
                $error = 'Unable to remove pet profile.';
            }
        }
    } else {
        $name = trim($_POST['name'] ?? '');
        $species = trim($_POST['species'] ?? '');
        $breed = trim($_POST['breed'] ?? '');
        $gender = $_POST['gender'] ?? 'Unknown';
        $dob = trim($_POST['dob'] ?? '');
        $weightRaw = trim($_POST['weight_kg'] ?? '');
        $notes = trim($_POST['notes'] ?? '');

        $allowedGenders = ['Male', 'Female', 'Unknown'];
        if (!in_array($gender, $allowedGenders, true)) {
            $gender = 'Unknown';
        }

        $weightKg = null;
        if ($weightRaw !== '') {
            if (!is_numeric($weightRaw) || (float) $weightRaw < 0) {
                $error = 'Weight must be a valid positive number.';
            } else {
                $weightKg = number_format((float) $weightRaw, 2, '.', '');
            }
        }

        $dobValue = null;
        if ($dob !== '') {
            $d = DateTime::createFromFormat('Y-m-d', $dob);
            if (!$d || $d->format('Y-m-d') !== $dob) {
                $error = 'Date of birth must be a valid date.';
            } else {
                $dobValue = $dob;
            }
        }

        if ($error === '' && ($name === '' || $species === '')) {
            $error = 'Pet name and species are required.';
        }

        if ($error === '') {
            $insStmt = $pdo->prepare("
                INSERT INTO pets (owner_id, name, species, breed, gender, dob, weight_kg, notes)
                VALUES (:owner_id, :name, :species, :breed, :gender, :dob, :weight_kg, :notes)
            ");
            $insStmt->execute([
                'owner_id'  => $ownerId,
                'name'      => $name,
                'species'   => $species,
                'breed'     => $breed !== '' ? $breed : null,
                'gender'    => $gender,
                'dob'       => $dobValue,
                'weight_kg' => $weightKg,
                'notes'     => $notes !== '' ? $notes : null,
            ]);
            $success = 'Pet profile registered successfully.';
        }
    }
}

$listStmt = $pdo->prepare("
    SELECT pet_id, name, species, breed, gender, dob, weight_kg, notes, created_at
    FROM pets
    WHERE owner_id = :owner_id
    ORDER BY created_at DESC, pet_id DESC
");
$listStmt->execute(['owner_id' => $ownerId]);
$pets = $listStmt->fetchAll();

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <h3 class="mb-0">My Pets</h3>
</div>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-lg-4">
    <div class="card shadow-sm">
      <div class="card-header bg-white fw-semibold">Register a New Pet</div>
      <div class="card-body">
        <form method="POST" action="">
          <input type="hidden" name="action" value="create">

          <div class="mb-3">
            <label class="form-label">Pet Name *</label>
            <input type="text" name="name" class="form-control" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Species *</label>
            <input type="text" name="species" class="form-control" placeholder="e.g., Dog, Cat, Rabbit" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Breed</label>
            <input type="text" name="breed" class="form-control" placeholder="e.g., Golden Retriever">
          </div>

          <div class="mb-3">
            <label class="form-label">Gender</label>
            <select name="gender" class="form-select">
              <option value="Unknown">Unknown</option>
              <option value="Male">Male</option>
              <option value="Female">Female</option>
            </select>
          </div>

          <div class="row">
            <div class="col-md-6 mb-3">
              <label class="form-label">Date of Birth</label>
              <input type="date" name="dob" class="form-control">
            </div>
            <div class="col-md-6 mb-3">
              <label class="form-label">Weight (kg)</label>
              <input type="number" step="0.01" min="0" name="weight_kg" class="form-control" placeholder="e.g., 12.5">
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label">Notes</label>
            <textarea name="notes" rows="2" class="form-control" placeholder="Allergies, temperament, etc."></textarea>
          </div>

          <button type="submit" class="btn btn-primary w-100">Save Pet Profile</button>
        </form>
      </div>
    </div>
  </div>

  <div class="col-lg-8">
    <div class="card shadow-sm">
      <div class="card-header bg-white fw-semibold">Registered Pets (<?= count($pets) ?>)</div>
      <div class="card-body p-0">
        <?php if (empty($pets)): ?>
          <div class="p-4 text-center text-muted">No pets registered yet. Use the form on the left to add your first pet.</div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
              <thead class="table-light">
                <tr>
                  <th>Name</th>
                  <th>Species / Breed</th>
                  <th>Gender</th>
                  <th>DOB</th>
                  <th>Weight</th>
                  <th class="text-end">Action</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($pets as $pet): ?>
                  <tr>
                    <td class="fw-semibold">
                      <?= htmlspecialchars($pet['name']) ?>
                      <?php if (!empty($pet['notes'])): ?>
                        <div class="small text-muted fw-normal"><?= htmlspecialchars($pet['notes']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td>
                      <?= htmlspecialchars($pet['species']) ?>
                      <?php if (!empty($pet['breed'])): ?>
                        <span class="text-muted"> &middot; <?= htmlspecialchars($pet['breed']) ?></span>
                      <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($pet['gender']) ?></td>
                    <td><?= htmlspecialchars($pet['dob'] ?? '—') ?></td>
                    <td><?= $pet['weight_kg'] !== null ? htmlspecialchars($pet['weight_kg']) . ' kg' : '—' ?></td>
                    <td class="text-end">
                      <form method="POST" action="" class="d-inline" onsubmit="return confirm('Remove this pet profile?');">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="pet_id" value="<?= (int) $pet['pet_id'] ?>">
                        <button type="submit" class="btn btn-outline-danger btn-sm">Delete</button>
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
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
