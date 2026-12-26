<?php
$pageTitle = 'Book Appointment';
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/csrf.php';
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
    verifyCsrf();
    foreach ($_POST as $field => $value) {
        if ($field === 'service_ids') {
            continue;
        }
        if (!is_string($value) || str_contains($value, "\0")) {
            http_response_code(400);
            exit('Invalid form data. Please check your entries and try again.');
        }
    }
    $rawId = $_POST['pet_id'] ?? '';
    if (!(preg_match('/^[1-9][0-9]{0,9}$/D', $rawId) && $rawId <= 4294967295)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }
    $selectedServiceIds = $_POST['service_ids'] ?? [];
    if (!is_array($selectedServiceIds) || !array_is_list($selectedServiceIds)) {
        http_response_code(400);
        exit('Invalid form data. Please check your entries and try again.');
    }
    foreach ($selectedServiceIds as $serviceId) {
        if (!is_string($serviceId) || !(preg_match('/^[1-9][0-9]{0,9}$/D', $serviceId) && $serviceId <= 4294967295)) {
            http_response_code(400);
            exit('Invalid form data. Please check your entries and try again.');
        }
    }

    $petId = (int) $rawId;
    $apptDate = trim($_POST['appt_date'] ?? '');
    $timeSlot = trim($_POST['time_slot'] ?? '');
    $customerNotes = trim($_POST['customer_notes'] ?? '');

    $selectedServiceIds = array_values(array_unique(array_map('intval', $selectedServiceIds)));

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
                $petId = 0;
                $apptDate = $timeSlot = $customerNotes = '';
                $selectedServiceIds = [];
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                logPawCareError('Booking failed', $e);
                $error = 'Could not save the appointment. Please try again later.';
            }
        }
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
  <div>
    <h3 class="mb-1">Book an Appointment</h3>
    <div class="text-muted">Choose your pet, a time and the services you need.</div>
  </div>
  <a href="/vet-clinic/customer/appointments.php" class="btn btn-outline-secondary"><i class="bi bi-calendar-check me-1" aria-hidden="true"></i>View My Appointments</a>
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
  <form method="POST" action="" id="booking-form">
    <?= csrfField() ?>
    <div class="row g-4">
      <div class="col-lg-8">
        <div class="card shadow-sm mb-4">
          <div class="card-header bg-white fw-semibold">Pet, Date &amp; Time</div>
          <div class="card-body">
            <div class="row g-3">
              <div class="col-md-4">
                <label for="pet_id" class="form-label">Select Pet *</label>
                <select id="pet_id" name="pet_id" class="form-select" required>
                  <option value="">-- Choose a pet --</option>
                  <?php foreach ($pets as $pet): ?>
                    <?php $selected = (($petId ?? 0) === (int) $pet['pet_id']) ? 'selected' : ''; ?>
                    <option value="<?= (int) $pet['pet_id'] ?>" <?= $selected ?>>
                      <?= htmlspecialchars($pet['name']) ?> (<?= htmlspecialchars($pet['species']) ?>)
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>

              <div class="col-md-4">
                <label for="appt_date" class="form-label">Preferred Date *</label>
                <input
                  type="date"
                  id="appt_date"
                  name="appt_date"
                  class="form-control"
                  min="<?= htmlspecialchars((new DateTime('today'))->format('Y-m-d')) ?>"
                  value="<?= htmlspecialchars($apptDate ?? '') ?>"
                  required
                >
              </div>

              <div class="col-md-4">
                <label for="time_slot" class="form-label">Time Slot *</label>
                <select id="time_slot" name="time_slot" class="form-select" required>
                  <option value="">-- Choose time --</option>
                  <?php foreach ($allowedSlots as $slot): ?>
                    <?php $selected = (($timeSlot ?? '') === $slot) ? 'selected' : ''; ?>
                    <option value="<?= htmlspecialchars($slot) ?>" <?= $selected ?>><?= htmlspecialchars($slot) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
          </div>
        </div>

        <div class="card shadow-sm mb-4">
          <div class="card-header bg-white fw-semibold" id="services-title">Select Services *</div>
          <div class="card-body">
            <div class="row g-3" role="group" aria-labelledby="services-title">
              <?php
              $checkedIds = $selectedServiceIds ?? [];
              foreach ($services as $srv):
                $sid = (int) $srv['service_id'];
                $isChecked = in_array($sid, $checkedIds, true) ? 'checked' : '';
              ?>
                <div class="col-md-6">
                  <label class="pc-service">
                    <input
                      class="form-check-input"
                      type="checkbox"
                      name="service_ids[]"
                      value="<?= $sid ?>"
                      data-name="<?= htmlspecialchars($srv['name']) ?>"
                      data-price="<?= htmlspecialchars($srv['price']) ?>"
                      <?= $isChecked ?>
                    >
                    <span class="flex-grow-1">
                      <span class="d-block fw-semibold"><?= htmlspecialchars($srv['name']) ?></span>
                      <span class="d-block small text-muted"><?= htmlspecialchars($srv['category']) ?></span>
                      <?php if (!empty($srv['description'])): ?>
                        <span class="d-block small text-muted mt-1"><?= htmlspecialchars($srv['description']) ?></span>
                      <?php endif; ?>
                    </span>
                    <span class="fw-semibold">$<?= number_format((float) $srv['price'], 2) ?></span>
                  </label>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

        <div class="card shadow-sm">
          <div class="card-body">
            <label for="customer_notes" class="form-label">Notes for Clinic / Veterinarian</label>
            <textarea
              id="customer_notes"
              name="customer_notes"
              rows="3"
              class="form-control"
              placeholder="Symptoms, vaccination history, or grooming requests..."
            ><?= htmlspecialchars($customerNotes ?? '') ?></textarea>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="card shadow-sm pc-sticky">
          <div class="card-header bg-white fw-semibold">New Appointment Summary</div>
          <div class="card-body">
            <dl class="row small mb-3">
              <dt class="col-5 text-muted fw-normal">Pet</dt>
              <dd class="col-7 mb-1 fw-semibold" id="sum-pet">Not chosen</dd>
              <dt class="col-5 text-muted fw-normal">Date &amp; time</dt>
              <dd class="col-7 mb-0 fw-semibold" id="sum-time">Not chosen</dd>
            </dl>
            <div class="small text-muted mb-2">Selected services</div>
            <ul class="list-unstyled small mb-3" id="sum-services"></ul>
            <div class="d-flex justify-content-between align-items-center border-top pt-3 mb-3">
              <span class="text-muted">Total estimated</span>
              <strong class="fs-5" id="sum-total">$0.00</strong>
            </div>
            <button type="submit" class="btn btn-primary w-100 py-2">Confirm Booking</button>
          </div>
        </div>
      </div>
    </div>
  </form>

  <script>
  // Keeps the summary the same as the form. The real prices are read again by PHP when saving.
  const form = document.getElementById('booking-form');

  function updateSummary() {
    const pet = form.pet_id;
    document.getElementById('sum-pet').textContent =
      pet.value ? pet.options[pet.selectedIndex].text.trim() : 'Not chosen';

    const time = [form.appt_date.value, form.time_slot.value].filter(Boolean).join(' at ');
    document.getElementById('sum-time').textContent = time || 'Not chosen';

    const list = document.getElementById('sum-services');
    list.replaceChildren();
    let total = 0;

    form.querySelectorAll('input[type="checkbox"]:checked').forEach((box) => {
      const price = Number(box.dataset.price);
      total += price;

      const row = document.createElement('li');
      row.className = 'd-flex justify-content-between gap-2 mb-1';
      const name = document.createElement('span');
      name.textContent = box.dataset.name;
      const cost = document.createElement('span');
      cost.textContent = '$' + price.toFixed(2);
      row.append(name, cost);
      list.append(row);
    });

    if (!list.children.length) {
      list.textContent = 'None yet';
    }
    document.getElementById('sum-total').textContent = '$' + total.toFixed(2);
  }

  form.addEventListener('change', updateSummary);
  updateSummary();
  </script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
