<?php
$pageTitle = 'My Pets';
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/csrf.php';
requireRole('customer');

$ownerId = (int) $_SESSION['user_id'];
$error = '';
$success = '';

// Values shown in the form. Empty means "register a new pet".
$emptyForm = [
    'pet_id'    => 0,
    'name'      => '',
    'species'   => '',
    'breed'     => '',
    'gender'    => 'Unknown',
    'dob'       => '',
    'weight_kg' => '',
    'notes'     => '',
];
$form = $emptyForm;

// Find one active pet, but only if it belongs to this customer
function findOwnPet(PDO $pdo, int $petId, int $ownerId): ?array
{
    $stmt = $pdo->prepare("
        SELECT pet_id, name, species, breed, gender, dob, weight_kg, notes
        FROM pets
        WHERE pet_id = :pet_id AND owner_id = :owner_id AND is_active = 1
    ");
    $stmt->execute(['pet_id' => $petId, 'owner_id' => $ownerId]);

    return $stmt->fetch() ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = $_POST['action'] ?? '';
    $petId = (int) ($_POST['pet_id'] ?? 0);

    if ($action === 'delete') {
        // Hide the pet instead of deleting it, because old appointments still use it
        $delStmt = $pdo->prepare("
            UPDATE pets
            SET is_active = 0
            WHERE pet_id = :pet_id AND owner_id = :owner_id AND is_active = 1
        ");
        $delStmt->execute(['pet_id' => $petId, 'owner_id' => $ownerId]);

        if ($delStmt->rowCount() > 0) {
            $success = 'Pet profile removed.';
        } else {
            $error = 'Unable to remove pet profile.';
        }
    } elseif ($action === 'update' && findOwnPet($pdo, $petId, $ownerId) === null) {
        $error = 'Pet not found.';
    } elseif ($action === 'create' || $action === 'update') {
        // Keep what the customer typed, so the form is still filled in after an error
        $form = [
            'pet_id'    => $action === 'update' ? $petId : 0,
            'name'      => trim($_POST['name'] ?? ''),
            'species'   => trim($_POST['species'] ?? ''),
            'breed'     => trim($_POST['breed'] ?? ''),
            'gender'    => $_POST['gender'] ?? 'Unknown',
            'dob'       => trim($_POST['dob'] ?? ''),
            'weight_kg' => trim($_POST['weight_kg'] ?? ''),
            'notes'     => trim($_POST['notes'] ?? ''),
        ];

        if (!in_array($form['gender'], ['Male', 'Female', 'Unknown'], true)) {
            $form['gender'] = 'Unknown';
        }

        // The limits below match the columns of the pets table
        if ($form['name'] === '' || $form['species'] === '') {
            $error = 'Pet name and species are required.';
        } elseif (
            mb_strlen($form['name']) > 80 ||
            mb_strlen($form['species']) > 50 ||
            mb_strlen($form['breed']) > 80
        ) {
            $error = 'Name and breed can have up to 80 characters, and species up to 50.';
        }

        $weightKg = null;
        if ($error === '' && $form['weight_kg'] !== '') {
            $weightKg = is_numeric($form['weight_kg']) ? round((float) $form['weight_kg'], 2) : 0;

            if ($weightKg <= 0 || $weightKg > 99999.99) {
                $error = 'Weight must be a number above 0.';
            }
        }

        if ($error === '' && $form['dob'] !== '') {
            $date = DateTime::createFromFormat('Y-m-d', $form['dob']);

            if (!$date || $date->format('Y-m-d') !== $form['dob']) {
                $error = 'Date of birth must be a valid date.';
            }
        }

        if ($error === '') {
            $values = [
                'owner_id'  => $ownerId,
                'name'      => $form['name'],
                'species'   => $form['species'],
                'breed'     => $form['breed'] !== '' ? $form['breed'] : null,
                'gender'    => $form['gender'],
                'dob'       => $form['dob'] !== '' ? $form['dob'] : null,
                'weight_kg' => $weightKg,
                'notes'     => $form['notes'] !== '' ? $form['notes'] : null,
            ];

            if ($action === 'update') {
                $values['pet_id'] = $petId;
                $saveStmt = $pdo->prepare("
                    UPDATE pets
                    SET name = :name, species = :species, breed = :breed, gender = :gender,
                        dob = :dob, weight_kg = :weight_kg, notes = :notes
                    WHERE pet_id = :pet_id AND owner_id = :owner_id
                ");
                $success = 'Pet profile updated.';
            } else {
                $saveStmt = $pdo->prepare("
                    INSERT INTO pets (owner_id, name, species, breed, gender, dob, weight_kg, notes)
                    VALUES (:owner_id, :name, :species, :breed, :gender, :dob, :weight_kg, :notes)
                ");
                $success = 'Pet profile registered successfully.';
            }

            $saveStmt->execute($values);
            $form = $emptyForm;
        }
    }
} elseif (isset($_GET['edit'])) {
    // The Edit button opens this page with ?edit=<pet id>
    $pet = findOwnPet($pdo, (int) $_GET['edit'], $ownerId);

    if ($pet === null) {
        $error = 'Pet not found.';
    } else {
        $form = $pet;
    }
}

$isEditing = (int) $form['pet_id'] > 0;

$listStmt = $pdo->prepare("
    SELECT pet_id, name, species, breed, gender, dob, weight_kg, notes
    FROM pets
    WHERE owner_id = :owner_id AND is_active = 1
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
      <div class="card-header bg-white fw-semibold"><?= $isEditing ? 'Edit Pet' : 'Register a New Pet' ?></div>
      <div class="card-body">
        <form method="POST" action="/vet-clinic/customer/pets.php">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="<?= $isEditing ? 'update' : 'create' ?>">
          <input type="hidden" name="pet_id" value="<?= (int) $form['pet_id'] ?>">

          <div class="mb-3">
            <label class="form-label">Pet Name *</label>
            <input type="text" name="name" class="form-control" maxlength="80" value="<?= htmlspecialchars($form['name'] ?? '') ?>" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Species *</label>
            <input type="text" name="species" class="form-control" maxlength="50" value="<?= htmlspecialchars($form['species'] ?? '') ?>" placeholder="e.g., Dog, Cat, Rabbit" required>
          </div>

          <div class="mb-3">
            <label class="form-label">Breed</label>
            <input type="text" name="breed" class="form-control" maxlength="80" value="<?= htmlspecialchars($form['breed'] ?? '') ?>" placeholder="e.g., Golden Retriever">
          </div>

          <div class="mb-3">
            <label class="form-label">Gender</label>
            <select name="gender" class="form-select">
              <?php foreach (['Unknown', 'Male', 'Female'] as $gender): ?>
                <option value="<?= $gender ?>" <?= $form['gender'] === $gender ? 'selected' : '' ?>><?= $gender ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="row">
            <div class="col-md-6 mb-3">
              <label class="form-label">Date of Birth</label>
              <input type="date" name="dob" class="form-control" value="<?= htmlspecialchars($form['dob'] ?? '') ?>">
            </div>
            <div class="col-md-6 mb-3">
              <label class="form-label">Weight (kg)</label>
              <input type="number" step="0.01" min="0.01" name="weight_kg" class="form-control" value="<?= htmlspecialchars($form['weight_kg'] ?? '') ?>" placeholder="e.g., 12.5">
            </div>
          </div>

          <div class="mb-3">
            <label class="form-label">Notes</label>
            <textarea name="notes" rows="2" class="form-control" placeholder="Allergies, temperament, etc."><?= htmlspecialchars($form['notes'] ?? '') ?></textarea>
          </div>

          <button type="submit" class="btn btn-primary w-100"><?= $isEditing ? 'Save Changes' : 'Save Pet Profile' ?></button>
          <?php if ($isEditing): ?>
            <a href="/vet-clinic/customer/pets.php" class="btn btn-link w-100 mt-1">Cancel</a>
          <?php endif; ?>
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
                    <td class="text-end text-nowrap">
                      <a href="/vet-clinic/customer/pets.php?edit=<?= (int) $pet['pet_id'] ?>" class="btn btn-outline-primary btn-sm">Edit</a>
                      <form method="POST" action="/vet-clinic/customer/pets.php" class="d-inline" onsubmit="return confirm('Remove this pet profile?');">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="pet_id" value="<?= (int) $pet['pet_id'] ?>">
                        <button type="submit" class="btn btn-outline-danger btn-sm">Remove</button>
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
