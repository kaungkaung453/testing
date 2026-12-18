<?php
$pageTitle = 'Book Appointment';
require_once __DIR__ . '/../includes/auth_guard.php';
requireRole('customer');

$customerId = (int) $_SESSION['user_id'];
$error = '';
$success = '';

// Fetch logged-in customer's pets
$petsStmt = $pdo->prepare("
    SELECT pet_id, name, species, breed
    FROM pets
    WHERE owner_id = :owner_id
    ORDER BY name ASC
");
$petsStmt->execute(['owner_id' => $customerId]);
$pets = $petsStmt->fetchAll();

// Fetch active clinic services
$servicesStmt = $pdo->query("
    SELECT service_id, name, category, description, price
    FROM services
    WHERE is_active = 1
    ORDER BY category ASC, name ASC
");
$services = $servicesStmt->fetchAll();

$allowedSlots = ['08:30', '09:30', '10:30', '13:30', '14:30', '15:30', '16:30'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $petId = (int) ($_POST['pet_id'] ?? 0);
    $apptDate = trim($_POST['appt_date'] ?? '');
    $timeSlot = trim($_POST['time_slot'] ?? '');
    $selectedServiceIds = $_POST['service_ids'] ?? [];
    $customerNotes = trim($_POST['customer_notes'] ?? '');

    if (!is_array($selectedServiceIds)) {
        $selectedServiceIds = [];
    }
    $selectedServiceIds = array_values(array_unique(array_map('intval', $selectedServiceIds)));
    $selectedServiceIds = array_filter($selectedServiceIds, static fn($id) => $id > 0);

    // Verify pet belongs to this customer
    $validPet = false;
    foreach ($pets as $pet) {
        if ((int) $pet['pet_id'] === $petId) {
            $validPet = true;
            break;
        }
    }

    // Validate date
    $dateObj = DateTime::createFromFormat('Y-m-d', $apptDate);
    $validDate = $dateObj && $dateObj->format('Y-m-d') === $apptDate;
    $todayStr = (new DateTime('today'))->format('Y-m-d');

    if (!$validPet) {
        $error = 'Please select a valid pet from your registered list.';
    } elseif (!$validDate || $apptDate < $todayStr) {
        $error = 'Please select today or a future date.';
    } elseif (!in_array($timeSlot, $allowedSlots, true)) {
        $error = 'Please choose a valid time slot.';
    } elseif (empty($selectedServiceIds)) {
        $error = 'Please select at least one clinic service.';
    } else {
        // Fetch authoritative prices from DB for selected active services
        $placeholders = implode(',', array_fill(0, count($selectedServiceIds), '?'));
        $srvCheckStmt = $pdo->prepare("
            SELECT service_id, price
            FROM services
            WHERE is_active = 1 AND service_id IN ($placeholders)
        ");
        $srvCheckStmt->execute($selectedServiceIds);
        $validServices = $srvCheckStmt->fetchAll();

        if (count($validServices) !== count($selectedServiceIds)) {
            $error = 'One or more selected services are unavailable.';
        } else {
            try {
                $pdo->beginTransaction();

                $insertAppt = $pdo->prepare("
                    INSERT INTO appointments (customer_id, pet_id, vet_id, appt_date, time_slot, status, customer_notes)
                    VALUES (:customer_id, :pet_id, NULL, :appt_date, :time_slot, 'Pending', :customer_notes)
                ");
                $insertAppt->execute([
                    'customer_id'    => $customerId,
                    'pet_id'         => $petId,
                    'appt_date'      => $apptDate,
                    'time_slot'      => $timeSlot,
                    'customer_notes' => $customerNotes !== '' ? $customerNotes : null,
                ]);

                $apptId = (int) $pdo->lastInsertId();

                $insertSrv = $pdo->prepare("
                    INSERT INTO appointment_services (appt_id, service_id, unit_price)
                    VALUES (:appt_id, :service_id, :unit_price)
                ");

                foreach ($validServices as $srv) {
                    $insertSrv->execute([
                        'appt_id'    => $apptId,
                        'service_id' => (int) $srv['service_id'],
                        'unit_price' => $srv['price'],
                    ]);
                }

                $pdo->commit();
                $success = 'Appointment booked successfully! Its status is now Pending.';
                $_POST = [];
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Could not save appointment: ' . htmlspecialchars($e->getMessage());
            }
        }
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
  <h3 class="mb-0">Book an Appointment</h3>
  <a href="/vet-clinic/customer/appointments.php" class="btn btn-outline-secondary btn-sm">View My Appointments</a>
</div>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<?php if ($success !== ''): ?>
  <div class="alert alert-success">
    <?= htmlspecialchars($success) ?>
    <a href="/vet-clinic/customer/appointments.php" class="alert-link ms-2">See booking list</a>
  </div>
<?php endif; ?>

<?php if (empty($pets)): ?>
  <div class="alert alert-warning">
    You need to register at least one pet before booking an appointment.
    <a href="/vet-clinic/customer/pets.php" class="alert-link ms-1">Go to My Pets</a>
  </div>
<?php else: ?>
  <div class="card shadow-sm">
    <div class="card-body p-4">
      <form method="POST" action="">
        <div class="row g-3">
          <div class="col-md-4">
            <label class="form-label">Select Pet *</label>
            <select name="pet_id" class="form-select" required>
              <option value="">-- Choose a pet --</option>
              <?php foreach ($pets as $pet): ?>
                <?php $selected = ((int) ($_POST['pet_id'] ?? 0) === (int) $pet['pet_id']) ? 'selected' : ''; ?>
                <option value="<?= (int) $pet['pet_id'] ?>" <?= $selected ?>>
                  <?= htmlspecialchars($pet['name']) ?> (<?= htmlspecialchars($pet['species']) ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-md-4">
            <label class="form-label">Preferred Date *</label>
            <input
              type="date"
              name="appt_date"
              class="form-control"
              min="<?= htmlspecialchars((new DateTime('today'))->format('Y-m-d')) ?>"
              value="<?= htmlspecialchars($_POST['appt_date'] ?? '') ?>"
              required
            >
          </div>

          <div class="col-md-4">
            <label class="form-label">Time Slot *</label>
            <select name="time_slot" class="form-select" required>
              <option value="">-- Choose time --</option>
              <?php foreach ($allowedSlots as $slot): ?>
                <?php $selected = (($_POST['time_slot'] ?? '') === $slot) ? 'selected' : ''; ?>
                <option value="<?= htmlspecialchars($slot) ?>" <?= $selected ?>><?= htmlspecialchars($slot) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="col-12 mt-3">
            <label class="form-label fw-semibold">Select Services *</label>
            <div class="row g-2">
              <?php
              $checkedIds = array_map('intval', $_POST['service_ids'] ?? []);
              foreach ($services as $srv):
                $sid = (int) $srv['service_id'];
                $isChecked = in_array($sid, $checkedIds, true) ? 'checked' : '';
              ?>
                <div class="col-md-6">
                  <label class="border rounded p-3 d-flex justify-content-between align-items-start gap-2 h-100 bg-white">
                    <div class="form-check m-0">
                      <input
                        class="form-check-input"
                        type="checkbox"
                        name="service_ids[]"
                        value="<?= $sid ?>"
                        <?= $isChecked ?>
                      >
                      <span class="form-check-label fw-semibold"><?= htmlspecialchars($srv['name']) ?></span>
                      <div class="small text-muted"><?= htmlspecialchars($srv['category']) ?></div>
                      <?php if (!empty($srv['description'])): ?>
                        <div class="small text-secondary mt-1"><?= htmlspecialchars($srv['description']) ?></div>
                      <?php endif; ?>
                    </div>
                    <span class="badge bg-primary-subtle text-primary-emphasis fs-6">
                      $<?= number_format((float) $srv['price'], 2) ?>
                    </span>
                  </label>
                </div>
              <?php endforeach; ?>
            </div>
          </div>

          <div class="col-12 mt-3">
            <label class="form-label">Notes for Clinic / Veterinarian</label>
            <textarea
              name="customer_notes"
              rows="2"
              class="form-control"
              placeholder="Symptoms, vaccination history, or grooming requests..."
            ><?= htmlspecialchars($_POST['customer_notes'] ?? '') ?></textarea>
          </div>

          <div class="col-12 mt-4">
            <button type="submit" class="btn btn-primary px-4">Confirm Booking</button>
          </div>
        </div>
      </form>
    </div>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
