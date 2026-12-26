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
    foreach ($_POST as $field => $value) {
        if (!is_string($value) || str_contains($value, "\0")) {
            http_response_code(400);
            exit('Invalid form data. Please check your entries and try again.');
        }
    }
    $action = $_POST['action'] ?? '';
    if (!in_array($action, ['create', 'update', 'delete'], true)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }
    $rawId = $_POST['pet_id'] ?? '0';
    if ($action === 'create' ? $rawId !== '0' : !(preg_match('/^[1-9][0-9]{0,9}$/D', $rawId) && $rawId <= 4294967295)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }


    $petId = (int) $rawId;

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
    $editId = $_GET['edit'];
    $pet = is_string($editId) && preg_match('/^[1-9][0-9]{0,9}$/D', $editId) && $editId <= 4294967295
        ? findOwnPet($pdo, (int) $editId, $ownerId)
        : null;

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

// Age in words, worked out from the date of birth
function petAge(?string $dob): string
{
    if (empty($dob)) {
        return 'Age not set';
    }

    $birthday = new DateTime($dob);
    $today = new DateTime('today');

    if ($birthday > $today) {
        return 'Age not set';
    }

    $age = $birthday->diff($today);

    if ($age->y > 0) {
        return $age->y . ($age->y === 1 ? ' year' : ' years');
    }

    return $age->m . ($age->m === 1 ? ' month' : ' months');
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
  <div>
    <h3 class="mb-1">My Pets</h3>
    <div class="text-muted">Hello <?= htmlspecialchars($fullName) ?>. Manage your pets, bookings and medical care.</div>
  </div>
  <div class="d-flex flex-wrap gap-2">
    <a href="/vet-clinic/customer/pets.php#pet-form" class="btn btn-primary"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Register New Pet</a>
    <a href="/vet-clinic/customer/book.php" class="btn btn-outline-secondary"><i class="bi bi-calendar-plus me-1" aria-hidden="true"></i>Book Appointment</a>
  </div>
</div>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if ($success !== ''): ?>
  <div class="alert alert-success"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>

<div class="row g-4">
  <div class="col-lg-8">
    <div class="card shadow-sm">
      <div class="card-header bg-white fw-semibold">Registered Pets (<?= count($pets) ?>)</div>
      <div class="card-body">
        <?php if (empty($pets)): ?>
          <div class="p-4 text-center text-muted">No pets registered yet. <a href="#pet-form">Add your first pet</a> with the form on this page.</div>
        <?php else: ?>
          <div class="row g-3">
            <?php foreach ($pets as $pet): ?>
              <?php
              $petId = (int) $pet['pet_id'];
              $facts = [petAge($pet['dob']), $pet['gender'] === 'Unknown' ? 'Gender unknown' : $pet['gender']];
              if ($pet['weight_kg'] !== null) {
                  $facts[] = (float) $pet['weight_kg'] . ' kg';
              }
              ?>
              <div class="col-sm-6 col-xl-4">
                <div class="pc-pet <?= $petId === (int) $form['pet_id'] ? 'is-editing' : '' ?>">
                  <span class="pc-avatar pc-avatar-lg mb-2"><?php require __DIR__ . '/../includes/paw.php'; ?></span>
                  <h4 class="h6 mb-1"><?= htmlspecialchars($pet['name']) ?></h4>
                  <div class="small text-muted mb-2"><?= htmlspecialchars(implode(' · ', $facts)) ?></div>
                  <div class="mb-3">
                    <span class="pc-tag"><?= htmlspecialchars($pet['species']) ?><?= !empty($pet['breed']) ? ' / ' . htmlspecialchars($pet['breed']) : '' ?></span>
                    <?php if (!empty($pet['notes'])): ?>
                      <div class="small text-muted mt-2"><?= htmlspecialchars($pet['notes']) ?></div>
                    <?php endif; ?>
                  </div>
                  <div class="pc-pet-actions">
                    <a href="/vet-clinic/customer/history.php?pet_id=<?= $petId ?>">History</a>
                    <a href="/vet-clinic/customer/pets.php?edit=<?= $petId ?>#pet-form">Edit</a>
                    <form method="POST" action="/vet-clinic/customer/pets.php" class="ms-auto" onsubmit="return confirm('Remove this pet profile?');">
                      <?= csrfField() ?>
                      <input type="hidden" name="action" value="delete">
                      <input type="hidden" name="pet_id" value="<?= $petId ?>">
                      <button type="submit" class="pc-link-danger">Remove</button>
                    </form>
                  </div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="col-lg-4">
    <div class="card shadow-sm" id="pet-form">
      <div class="card-header bg-white fw-semibold"><?= $isEditing ? 'Edit Pet' : 'Register a New Pet' ?></div>
      <div class="card-body">
        <form method="POST" action="/vet-clinic/customer/pets.php">
          <?= csrfField() ?>
          <input type="hidden" name="action" value="<?= $isEditing ? 'update' : 'create' ?>">
          <input type="hidden" name="pet_id" value="<?= (int) $form['pet_id'] ?>">

          <div class="mb-3">
            <label for="name" class="form-label">Pet Name *</label>
            <input type="text" id="name" name="name" class="form-control" maxlength="80" value="<?= htmlspecialchars($form['name'] ?? '') ?>" required>
          </div>

          <div class="mb-3">
            <label for="species" class="form-label">Species *</label>
            <input type="text" id="species" name="species" class="form-control" maxlength="50" value="<?= htmlspecialchars($form['species'] ?? '') ?>" placeholder="e.g., Dog, Cat, Rabbit" required>
          </div>

          <div class="mb-3">
            <label for="breed" class="form-label">Breed</label>
            <input type="text" id="breed" name="breed" class="form-control" maxlength="80" value="<?= htmlspecialchars($form['breed'] ?? '') ?>" placeholder="e.g., Golden Retriever">
          </div>

          <div class="mb-3">
            <label for="gender" class="form-label">Gender</label>
            <select id="gender" name="gender" class="form-select">
              <?php foreach (['Unknown', 'Male', 'Female'] as $gender): ?>
                <option value="<?= $gender ?>" <?= $form['gender'] === $gender ? 'selected' : '' ?>><?= $gender ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="row">
            <div class="col-md-6 mb-3">
              <label for="dob" class="form-label">Date of Birth</label>
              <input type="date" id="dob" name="dob" class="form-control" value="<?= htmlspecialchars($form['dob'] ?? '') ?>">
            </div>
            <div class="col-md-6 mb-3">
              <label for="weight_kg" class="form-label">Weight (kg)</label>
              <input type="number" step="0.01" min="0.01" id="weight_kg" name="weight_kg" class="form-control" value="<?= htmlspecialchars($form['weight_kg'] ?? '') ?>" placeholder="e.g., 12.5">
            </div>
          </div>

          <div class="mb-3">
            <label for="notes" class="form-label">Notes</label>
            <textarea id="notes" name="notes" rows="2" class="form-control" placeholder="Allergies, temperament, etc."><?= htmlspecialchars($form['notes'] ?? '') ?></textarea>
          </div>

          <button type="submit" class="btn btn-primary w-100"><?= $isEditing ? 'Save Changes' : 'Save Pet Profile' ?></button>
          <?php if ($isEditing): ?>
            <a href="/vet-clinic/customer/pets.php" class="btn btn-link w-100 mt-1">Cancel</a>
          <?php endif; ?>
        </form>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
