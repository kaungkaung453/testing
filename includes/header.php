<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/csrf.php';

$pageTitle = $pageTitle ?? 'Pet Care & Veterinary Services';
$role = $_SESSION['role'] ?? '';
$fullName = $_SESSION['full_name'] ?? 'Guest';

$portalNames = ['vet' => 'Vet Portal', 'admin' => 'Admin Portal'];

// Menu for each role: address => [label, icon]
$menus = [
    'customer' => [
        '/vet-clinic/customer/pets.php'         => ['My Pets', 'bi-heart-pulse'],
        '/vet-clinic/customer/book.php'         => ['Book Appointment', 'bi-calendar-plus'],
        '/vet-clinic/customer/appointments.php' => ['Appointments', 'bi-calendar-check'],
        '/vet-clinic/customer/history.php'      => ['Medical History', 'bi-clipboard2-pulse'],
    ],
    'vet' => [
        '/vet-clinic/vet/appointments.php' => ['Assigned Appointments', 'bi-calendar-check'],
    ],
    'admin' => [
        '/vet-clinic/admin/appointments.php' => ['Appointments', 'bi-calendar-check'],
        '/vet-clinic/admin/services.php'     => ['Services', 'bi-bandaid'],
        '/vet-clinic/admin/invoices.php'     => ['Invoices', 'bi-receipt'],
        '/vet-clinic/admin/reports.php'      => ['Clinic Reports', 'bi-graph-up'],
    ],
];
$menu = $menus[$role] ?? [];
$currentPath = $_SERVER['SCRIPT_NAME'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($pageTitle) ?> - PawCare Clinic</title>
  <?php require __DIR__ . '/theme.php'; ?>
</head>
<body class="d-flex flex-column min-vh-100">
<nav class="navbar navbar-expand-lg pc-navbar">
  <div class="container">
    <a class="pc-brand" href="/vet-clinic/public/login.php">
      <?php require __DIR__ . '/paw.php'; ?>
      PawCare Clinic
      <?php if (isset($portalNames[$role])): ?>
        <span class="pc-portal"><?= $portalNames[$role] ?></span>
      <?php endif; ?>
    </a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav" aria-controls="mainNav" aria-expanded="false" aria-label="Open menu">
      <span class="navbar-toggler-icon"></span>
    </button>

    <div class="collapse navbar-collapse" id="mainNav">
      <ul class="navbar-nav mx-auto">
        <?php foreach ($menu as $path => [$label, $icon]): ?>
          <?php $isCurrent = $path === $currentPath; ?>
          <li class="nav-item">
            <a class="nav-link <?= $isCurrent ? 'active' : '' ?>" <?= $isCurrent ? 'aria-current="page"' : '' ?> href="<?= $path ?>">
              <i class="bi <?= $icon ?> me-1" aria-hidden="true"></i><?= $label ?>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>

      <?php if (!empty($_SESSION['user_id'])): ?>
        <div class="dropdown py-2">
          <button class="btn btn-outline-secondary dropdown-toggle d-inline-flex align-items-center gap-2" type="button" data-bs-toggle="dropdown" aria-expanded="false">
            <span class="pc-avatar" aria-hidden="true"><?= htmlspecialchars(mb_strtoupper(mb_substr($fullName, 0, 1))) ?></span>
            <?= htmlspecialchars($fullName) ?>
          </button>
          <ul class="dropdown-menu dropdown-menu-end">
            <li>
  <form method="POST" action="/vet-clinic/public/logout.php" class="m-0">
    <?= csrfField() ?>
    <button type="submit" class="dropdown-item">
      <i class="bi bi-box-arrow-right me-2" aria-hidden="true"></i>Logout
    </button>
  </form>
</li>
          </ul>
        </div>
      <?php endif; ?>
    </div>
  </div>
</nav>

<main class="container py-4 flex-grow-1">
