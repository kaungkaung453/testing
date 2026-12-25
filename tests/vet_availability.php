<?php
// Test page for isVetFree(). Import the database again first, then sign in as
// the administrator and open /vet-clinic/tests/vet_availability.php
$pageTitle = 'Test: vet availability';
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/availability.php';
requireRole('admin');

// Dr. Minh Tran is user 2. In the demo data he is booked on 24 December, 13:00 to 13:30.
$tests = [
    // description, start, end, expected answer
    ['Same time as the booking',            '2026-12-24 13:00:00', '2026-12-24 13:30:00', false],
    ['Overlaps the end of the booking',     '2026-12-24 13:15:00', '2026-12-24 13:45:00', false],
    ['Overlaps the start of the booking',   '2026-12-24 12:45:00', '2026-12-24 13:15:00', false],
    ['Long visit around the booking',       '2026-12-24 12:00:00', '2026-12-24 14:00:00', false],
    ['Starts when the booking ends',        '2026-12-24 13:30:00', '2026-12-24 14:00:00', true],
    ['Ends when the booking starts',        '2026-12-24 12:30:00', '2026-12-24 13:00:00', true],
    ['Old booking was already released',    '2026-12-21 09:00:00', '2026-12-21 09:30:00', true],
    ['Ends after working hours',            '2026-12-28 16:45:00', '2026-12-28 17:15:00', false],
    ['Sunday, when the clinic is closed',   '2027-01-03 09:00:00', '2027-01-03 09:30:00', false],
    ['First day of the new hours',          '2026-12-28 08:00:00', '2026-12-28 08:30:00', true],
    ['Last working day of the new hours',   '2027-03-06 16:30:00', '2027-03-06 17:00:00', true],
];

require_once __DIR__ . '/../includes/header.php';
?>

<h3 class="mb-4">Test: is Dr. Minh Tran free?</h3>

<table class="table bg-white">
  <thead>
    <tr><th>Case</th><th>Start</th><th>End</th><th>Expected</th><th>Answer</th><th>Result</th></tr>
  </thead>
  <tbody>
    <?php foreach ($tests as [$description, $start, $end, $expected]): ?>
      <?php $answer = isVetFree($pdo, 2, $start, $end); ?>
      <tr>
        <td><?= $description ?></td>
        <td><?= $start ?></td>
        <td><?= $end ?></td>
        <td><?= $expected ? 'Free' : 'Not free' ?></td>
        <td><?= $answer ? 'Free' : 'Not free' ?></td>
        <td class="<?= $answer === $expected ? 'text-success' : 'text-danger' ?>">
          <?= $answer === $expected ? 'Pass' : 'Fail' ?>
        </td>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
