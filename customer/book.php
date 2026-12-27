<?php
$pageTitle = 'Book Appointment';
require_once __DIR__ . '/../includes/booking.php';
requireRole('customer');
header('Cache-Control: no-store');

$customerId = (int) $_SESSION['user_id'];
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$isPreview = $isPost && ($_POST['intent'] ?? '') === 'preview';
$jsonPreview = $isPreview && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
$confirmation = null;
if ($isPost) {
    verifyCsrf();
    if ($jsonPreview) {
        session_write_close(); // A preview must not hold up another request in this session.
    }
} else {
    $confirmation = $_SESSION['booking_confirmation'][$customerId] ?? null;
    unset($_SESSION['booking_confirmation'][$customerId]);
}

function bookingField(string $key): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || str_contains($value, "\0") || !preg_match('//u', $value)) {
        throw new BookingUnavailable('Invalid form data. Please check your entries.');
    }
    return $value;
}

// Only enumerate possible starts here. The shared planner decides whether each visit fits.
function availableStarts(PDO $pdo, int $customerId, int $petId, array $serviceIds,
    DateTimeImmutable $day, ?int $preference): array
{
    $hours = bookingQuery($pdo, 'SELECT opens_at, closes_at FROM clinic_settings
        WHERE weekday = ? AND is_open = 1', [$day->format('N')])->fetch();
    if (!$hours) {
        throw new BookingUnavailable('The clinic is closed on this date. Please choose another day.');
    }

    $open = new DateTimeImmutable($day->format('Y-m-d') . ' ' . $hours['opens_at']);
    $close = new DateTimeImmutable($day->format('Y-m-d') . ' ' . $hours['closes_at']);
    $start = (int) ceil(max($open->getTimestamp(), time() + 1) / 900) * 900;
    $slots = [];
    for (; $start < $close->getTimestamp(); $start += 900) {
        $slot = date('Y-m-d H:i', $start);
        try {
            $plan = planBooking($pdo, $customerId, $petId, $serviceIds, $slot, $preference);
        } catch (BookingUnavailable $e) {
            continue;
        }
        $time = substr($slot, 11);
        $slots[] = [
            'time' => $time,
            'label' => $time . ' – ' . substr($plan['end_at'], 11, 5)
                . ($plan['used_alternative'] ? ' (alternate vet)' : ''),
        ];
    }
    return $slots;
}

$pets = array_column(bookingQuery($pdo, 'SELECT pet_id, name, species FROM pets
    WHERE owner_id = ? AND is_active = 1 ORDER BY name, pet_id', [$customerId])->fetchAll(), null, 'pet_id');
$services = array_column($pdo->query('SELECT service_id, name, category, description, price,
    duration_minutes, requires_vet FROM services WHERE is_active = 1
    ORDER BY requires_vet DESC, service_id')->fetchAll(), null, 'service_id');
$vets = $pdo->query("SELECT user_id, full_name FROM users
    WHERE role = 'vet' AND status = 'active' ORDER BY full_name, user_id")->fetchAll(PDO::FETCH_KEY_PAIR);

$error = $apptDate = $customerNotes = '';
$petId = $preferredVetId = null;
$selected = $slots = [];
$clinical = false;
$slotHint = 'Choose a pet, date and at least one service to see available times.';

if ($isPost) {
    try {
        $intent = bookingField('intent');
        if (!in_array($intent, ['preview', 'book'], true)) {
            throw new BookingUnavailable('Please check the available times and try again.');
        }
        $apptDate = bookingField('appt_date');
        $customerNotes = bookingField('customer_notes');
        $pet = bookingField('pet_id');
        if (!isset($pets[$pet])) {
            throw new BookingUnavailable('Please select an active pet from your account.');
        }
        $petId = (int) $pet;

        $ids = $_POST['service_ids'] ?? [];
        if (!is_array($ids) || !array_is_list($ids) || !$ids || count($ids) > count($services)) {
            throw new BookingUnavailable('Please select one or more available services.');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !isset($services[$id]) || isset($selected[$id])) {
                throw new BookingUnavailable('Please check your selections. Each active service can be chosen once.');
            }
            $selected[$id] = $services[$id];
            $clinical = $clinical || $services[$id]['requires_vet'];
        }
        $preference = bookingField('preferred_vet_id');
        if ($clinical && $preference !== '') {
            if (!isset($vets[$preference])) {
                throw new BookingUnavailable('Please choose an active veterinarian or leave the preference blank.');
            }
            $preferredVetId = (int) $preference;
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $apptDate);
        if (!$day || $day->format('Y-m-d') !== $apptDate || $day < new DateTimeImmutable('today')) {
            throw new BookingUnavailable('Please select today or a future date.');
        }

        if ($isPreview) {
            $slots = availableStarts($pdo, $customerId, $petId, array_keys($selected), $day, $preferredVetId);
            $slotHint = $slots ? 'Times are local to the clinic. Availability is checked again when you book.'
                : 'No times are available for this visit. Please try another date.';
        } else {
            $time = bookingField('time_slot');
            if (!preg_match('/^\d{2}:\d{2}$/D', $time)) {
                throw new BookingUnavailable('Please select a start time.');
            }
            $result = createBooking($pdo, $petId, array_keys($selected), "$apptDate $time", $preferredVetId, $customerNotes);
            // Only carry display details from the committed visit across the redirect.
            $_SESSION['booking_confirmation'][$customerId] = [
                'id' => $result['appt_id'],
                'pet' => $pets[$petId]['name'],
                'start' => $result['start_at'],
                'end' => $result['end_at'],
                'services' => implode(', ', array_column($result['services'], 'service_name')),
                'total' => array_sum(array_column($result['services'], 'unit_price')),
                'vet' => $result['provisional_vet_id'] === null ? null
                    : ($vets[$result['provisional_vet_id']] ?? 'An available veterinarian'),
                'alternative' => $result['used_alternative'],
            ];
            header('Location: /vet-clinic/customer/book.php', true, 303);
            exit;
        }
    } catch (BookingUnavailable $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        logPawCareError('Booking request failed', $e);
        $error = 'We could not process your request. Please try again later.';
    }

    if ($jsonPreview) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['slots' => $slots, 'message' => $error ?: $slotHint]);
        exit;
    }
}

require_once __DIR__ . '/../includes/header.php';
?>

<div class="mb-4">
  <h3 class="mb-1">Book an Appointment</h3>
  <div class="text-muted">Choose your pet, services and a time for your visit.</div>
</div>

<?php if ($confirmation): ?>
  <div class="alert alert-success text-break" role="status">
    <h5 class="alert-heading">Appointment #<?= (int) $confirmation['id'] ?> requested · Pending</h5>
    <strong><?= htmlspecialchars($confirmation['pet']) ?></strong>
    on <?= date('D, j M Y', strtotime($confirmation['start'])) ?>,
    <?= substr($confirmation['start'], 11, 5) ?> – <?= substr($confirmation['end'], 11, 5) ?> (clinic time)
    <div><?= htmlspecialchars($confirmation['services']) ?> · Estimated $<?= number_format($confirmation['total'], 2) ?></div>
    <?php if ($confirmation['vet'] !== null): ?>
      <div class="mt-2">
        <?php if ($confirmation['alternative']): ?>
          Your preferred veterinarian was unavailable. We reserved an alternative.
        <?php endif; ?>
        <?= htmlspecialchars($confirmation['vet']) ?> is provisionally assigned until the clinic confirms your visit.
      </div>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($error !== ''): ?>
  <div class="alert alert-danger" role="alert">
    <?= htmlspecialchars($error) ?>
    <?php if (!$isPreview): ?>Check the latest times before submitting again.<?php endif; ?>
  </div>
<?php endif; ?>

<?php if (!$pets): ?>
  <div class="alert alert-warning">
    You need an active pet to book an appointment.
    <a href="/vet-clinic/customer/pets.php" class="alert-link ms-1">Go to My Pets</a>
  </div>
<?php elseif (!$services): ?>
  <div class="alert alert-info">No services are available to book right now.</div>
<?php else: ?>
  <form method="post" action="/vet-clinic/customer/book.php" id="booking-form">
    <?= csrfField() ?>
    <div class="row g-4">
      <div class="col-lg-8">
        <div class="card shadow-sm mb-4">
          <div class="card-header bg-white fw-semibold">Pet &amp; date</div>
          <div class="card-body">
            <div class="row g-3">
              <div class="col-sm-6">
                <label for="pet_id" class="form-label">Select pet *</label>
                <select id="pet_id" name="pet_id" class="form-select" required>
                  <option value="">Choose a pet</option>
                  <?php foreach ($pets as $id => $pet): ?>
                    <option value="<?= (int) $id ?>" <?= $id === $petId ? 'selected' : '' ?>>
                      <?= htmlspecialchars($pet['name']) ?> (<?= htmlspecialchars($pet['species']) ?>)
                    </option>
                  <?php endforeach; ?>
                </select>
              </div>
              <div class="col-sm-6">
                <label for="appt_date" class="form-label">Visit date *</label>
                <input type="date" id="appt_date" name="appt_date" class="form-control"
                  min="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($apptDate) ?>" required>
              </div>
            </div>
          </div>
        </div>

        <div class="card shadow-sm mb-4">
          <div class="card-header bg-white fw-semibold" id="services-title">Select services *</div>
          <div class="card-body">
            <div class="row g-3" role="group" aria-labelledby="services-title">
              <?php foreach ($services as $sid => $srv): ?>
                <div class="col-md-6">
                  <label class="pc-service">
                    <input class="form-check-input" type="checkbox" name="service_ids[]" value="<?= (int) $sid ?>"
                      data-name="<?= htmlspecialchars($srv['name']) ?>" data-price="<?= htmlspecialchars($srv['price']) ?>"
                      data-minutes="<?= (int) $srv['duration_minutes'] ?>" data-clinical="<?= (int) $srv['requires_vet'] ?>"
                      <?= isset($selected[$sid]) ? 'checked' : '' ?>>
                    <span class="flex-grow-1 text-break">
                      <span class="d-block fw-semibold"><?= htmlspecialchars($srv['name']) ?></span>
                      <span class="d-block small text-muted"><?= htmlspecialchars($srv['category']) ?> · <?= (int) $srv['duration_minutes'] ?> min</span>
                      <?php if (!empty($srv['description'])): ?>
                        <span class="d-block small text-muted mt-1"><?= htmlspecialchars($srv['description']) ?></span>
                      <?php endif; ?>
                    </span>
                    <span class="fw-semibold">$<?= number_format((float) $srv['price'], 2) ?></span>
                  </label>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="mt-3" id="vet-choice" <?= $clinical ? '' : 'hidden' ?>>
              <label for="preferred_vet_id" class="form-label">Preferred veterinarian (optional)</label>
              <select id="preferred_vet_id" name="preferred_vet_id" class="form-select" aria-describedby="vet-hint">
                <option value="">Any available veterinarian</option>
                <?php foreach ($vets as $id => $name): ?>
                  <option value="<?= (int) $id ?>" <?= $id === $preferredVetId ? 'selected' : '' ?>><?= htmlspecialchars($name) ?></option>
                <?php endforeach; ?>
              </select>
              <div id="vet-hint" class="form-text">One veterinarian handles all medical services. If your choice is unavailable, another may be reserved. Assignment is provisional until the clinic confirms.</div>
            </div>
          </div>
        </div>

        <div class="card shadow-sm">
          <div class="card-header bg-white fw-semibold">Time &amp; notes</div>
          <div class="card-body">
            <label for="time_slot" class="form-label">Available times *</label>
            <div class="d-flex flex-wrap gap-2">
              <select id="time_slot" name="time_slot" class="form-select w-auto flex-grow-1 mw-100"
                aria-describedby="slot-hint" required <?= $slots ? '' : 'disabled' ?>>
                <option value="">Choose a time</option>
                <?php foreach ($slots as $slot): ?>
                  <option value="<?= htmlspecialchars($slot['time']) ?>"><?= htmlspecialchars($slot['label']) ?></option>
                <?php endforeach; ?>
              </select>
              <button id="check-times" type="submit" name="intent" value="preview" formnovalidate
                class="btn btn-outline-secondary">Check times</button>
            </div>
            <div id="slot-hint" class="form-text" role="status"><?= htmlspecialchars($slotHint) ?></div>
            <label for="customer_notes" class="form-label mt-3">Notes for the clinic (optional)</label>
            <textarea id="customer_notes" name="customer_notes" rows="3" class="form-control"
              placeholder="Symptoms, vaccination history, or grooming requests..."><?= htmlspecialchars($customerNotes) ?></textarea>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="card shadow-sm pc-sticky">
          <div class="card-header bg-white fw-semibold">Appointment summary</div>
          <div class="card-body">
            <dl class="row small mb-3">
              <dt class="col-5 text-muted fw-normal">Pet</dt>
              <dd class="col-7 mb-1 fw-semibold text-break" id="sum-pet"><?= htmlspecialchars($pets[$petId]['name'] ?? 'Not chosen') ?></dd>
              <dt class="col-5 text-muted fw-normal">Date &amp; time</dt>
              <dd class="col-7 mb-1 fw-semibold" id="sum-time"><?= htmlspecialchars($apptDate ?: 'Not chosen') ?></dd>
              <dt class="col-5 text-muted fw-normal">Duration</dt>
              <dd class="col-7 mb-0 fw-semibold" id="sum-duration"><?= array_sum(array_column($selected, 'duration_minutes')) ?> min</dd>
            </dl>
            <div class="small text-muted mb-2">Selected services</div>
            <ul class="list-unstyled small mb-3 text-break" id="sum-services">
              <?php foreach ($selected as $srv): ?>
                <li><?= htmlspecialchars($srv['name']) ?></li>
              <?php endforeach; ?>
            </ul>
            <div class="d-flex justify-content-between gap-2 flex-wrap align-items-center border-top pt-3 mb-3">
              <span class="text-muted">Estimated total</span>
              <strong class="fs-5" id="sum-total">$<?= number_format(array_sum(array_column($selected, 'price')), 2) ?></strong>
            </div>
            <button type="submit" class="btn btn-primary w-100 py-2" id="book-visit" name="intent" value="book"
              <?= $slots ? '' : 'disabled' ?>>Request appointment</button>
            <p class="small text-muted mb-0 mt-2">Your request will be pending until the clinic confirms it.</p>
          </div>
        </div>
      </div>
    </div>
  </form>

  <script>
  (() => {
    const byId = id => document.getElementById(id);
    const form = byId('booking-form');
    const pet = byId('pet_id');
    const date = byId('appt_date');
    const time = byId('time_slot');
    const vet = byId('preferred_vet_id');
    const hint = byId('slot-hint');
    const submit = byId('book-visit');
    const checked = () => [...form.querySelectorAll('input[name="service_ids[]"]:checked')];
    let pending;
    let timer;

    function summary() {
      byId('sum-pet').textContent = pet.value ? pet.selectedOptions[0].text : 'Not chosen';
      const range = time.value ? time.selectedOptions[0].text : '';
      byId('sum-time').textContent = [date.value, range].filter(Boolean).join(' at ') || 'Not chosen';
      const list = byId('sum-services');
      list.replaceChildren();
      let minutes = 0;
      let cents = 0;
      for (const box of checked()) {
        minutes += Number(box.dataset.minutes);
        cents += Math.round(Number(box.dataset.price) * 100);
        const item = document.createElement('li');
        item.className = 'd-flex justify-content-between gap-2 mb-1';
        const name = document.createElement('span');
        name.textContent = box.dataset.name;
        const price = document.createElement('span');
        price.textContent = '$' + box.dataset.price;
        item.append(name, price);
        list.append(item);
      }
      if (!list.children.length) list.textContent = 'None yet';
      byId('sum-duration').textContent = minutes + ' min';
      byId('sum-total').textContent = '$' + (cents / 100).toFixed(2);
      submit.disabled = !time.value;
    }

    function refresh() {
      clearTimeout(timer);
      pending?.abort();
      const boxes = checked();
      const clinical = boxes.some(box => box.dataset.clinical === '1');
      byId('vet-choice').hidden = !clinical;
      vet.disabled = !clinical;
      if (!clinical) vet.value = '';

      time.replaceChildren(new Option('Choose a time', ''));
      time.disabled = true;
      summary();
      if (!pet.value || !date.value || !boxes.length) {
        hint.textContent = 'Choose a pet, date and at least one service to see available times.';
        return;
      }
      hint.textContent = 'Checking available times…';
      const data = new FormData();
      data.set('intent', 'preview');
      data.set('csrf_token', form.elements.csrf_token.value);
      data.set('pet_id', pet.value);
      data.set('appt_date', date.value);
      if (clinical) data.set('preferred_vet_id', vet.value);
      for (const box of boxes) data.append('service_ids[]', box.value);

      // An older response must never repopulate slots for a different selection.
      timer = setTimeout(async () => {
        pending = new AbortController();
        const {signal} = pending;
        try {
          const response = await fetch(form.action, {
            method: 'POST', body: data, headers: {Accept: 'application/json'}, signal
          });
          if (!response.ok || response.redirected) throw new Error();
          const preview = await response.json();
          if (signal.aborted) return;
          for (const slot of preview.slots) time.add(new Option(slot.label, slot.time));
          time.disabled = !preview.slots.length;
          hint.textContent = preview.message;
        } catch {
          if (!signal.aborted) hint.textContent = 'Could not check times. Try again or reload this page to sign in.';
        }
      }, 200);
    }

    form.addEventListener('change', event => {
      if (event.target === time) summary();
      else if (event.target.matches('select, input[type="date"], input[type="checkbox"]')) refresh();
    });
    byId('check-times').addEventListener('click', event => {
      event.preventDefault();
      refresh();
    });
    form.addEventListener('submit', event => {
      if (event.submitter === submit && time.value) {
        // Keep the submit button value in the POST while blocking repeat clicks.
        if (form.dataset.sending) event.preventDefault();
        form.dataset.sending = '1';
      }
    });
    window.addEventListener('pageshow', event => {
      if (event.persisted) {
        delete form.dataset.sending;
        refresh();
      }
    });
    refresh();
  })();
  </script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
