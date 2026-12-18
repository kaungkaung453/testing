<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$pageTitle = $pageTitle ?? 'Veterinary Clinic & Pet Care';
$role = $_SESSION['role'] ?? '';
$fullName = $_SESSION['full_name'] ?? 'Guest';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($pageTitle) ?> - VetClinic</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light d-flex flex-column min-vh-100">
<nav class="navbar navbar-expand-lg navbar-dark bg-dark">
  <div class="container">
    <a class="navbar-brand fw-semibold" href="/vet-clinic/public/login.php">VetClinic</a>
    <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav">
      <span class="navbar-toggler-icon"></span>
    </button>

    <div class="collapse navbar-collapse" id="mainNav">
      <ul class="navbar-nav me-auto mb-2 mb-lg-0">
        <?php if ($role === 'customer'): ?>
          <li class="nav-item"><a class="nav-link" href="/vet-clinic/customer/history.php">Medical History</a></li>
          <li class="nav-item"><a class="nav-link" href="/vet-clinic/customer/pets.php">My Pets</a></li>
        <?php elseif ($role === 'vet'): ?>
          <li class="nav-item"><a class="nav-link" href="/vet-clinic/vet/appointments.php">Appointments</a></li>
        <?php elseif ($role === 'admin'): ?>
                      <li class="nav-item"><a class="nav-link" href="/vet-clinic/admin/invoices.php">Invoices</a></li>
          <li class="nav-item"><a class="nav-link" href="/vet-clinic/admin/appointments.php">Appointments</a></li>
          <li class="nav-item"><a class="nav-link" href="/vet-clinic/admin/services.php">Services</a></li>
          <li class="nav-item"><a class="nav-link" href="/vet-clinic/admin/reports.php">Reports</a></li>
        <?php endif; ?>
      </ul>

      <?php if (!empty($_SESSION['user_id'])): ?>
        <div class="d-flex align-items-center gap-3 text-light small">
          <span><?= htmlspecialchars($fullName) ?> (<?= htmlspecialchars(strtoupper($role)) ?>)</span>
          <a href="/vet-clinic/public/logout.php" class="btn btn-outline-light btn-sm">Logout</a>
        </div>
      <?php endif; ?>
    </div>
  </div>
</nav>

<main class="container py-4 flex-grow-1">
