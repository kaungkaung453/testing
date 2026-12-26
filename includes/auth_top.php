<?php
// Top part of the sign in and register pages: menu, welcome text and the start of the form card.
// Set $authTab to 'login' or 'register' before including this file.
$isLoginTab = $authTab === 'login';
?>
<nav class="pc-navbar">
  <div class="container d-flex flex-wrap justify-content-between align-items-center gap-2">
    <a class="pc-brand" href="/vet-clinic/public/login.php">
      <?php require __DIR__ . '/paw.php'; ?>
      <span>
        PawCare Clinic
        <small class="d-none d-sm-block text-muted fw-normal" style="font-size: .75rem; letter-spacing: 0;">Pet Care &amp; Veterinary Services</small>
      </span>
    </a>
    <div class="d-flex gap-2">
      <a class="btn btn-outline-primary" href="/vet-clinic/public/login.php">Login</a>
      <a class="btn btn-primary" href="/vet-clinic/public/register.php">Register</a>
    </div>
  </div>
</nav>

<main class="container py-4 py-lg-5">
  <div class="row gx-lg-5 gy-5 align-items-center justify-content-between">
    <div class="col-lg-5 order-2 order-lg-1">
      <h1 class="h2 mb-3">Compassionate Care for Your Best Friend</h1>
      <p class="mb-4">Access your pet's health records, book appointments with trusted veterinarians and view medical history, all in one place.</p>

      <?php
      $features = [
          ['bi-clock', 'Online Appointment Booking', 'Pick the services and the time you want.'],
          ['bi-clipboard2-plus', 'Digital Medical & Vaccine Records', 'See each visit and the next vaccination date.'],
          ['bi-file-earmark-text', 'Clear Invoicing', 'Know the price of every service.'],
      ];
      foreach ($features as [$icon, $title, $text]):
      ?>
        <div class="d-flex gap-3 mb-3">
          <span class="pc-feature-icon"><i class="bi <?= $icon ?>" aria-hidden="true"></i></span>
          <div>
            <h2 class="h6 mb-0"><?= htmlspecialchars($title) ?></h2>
            <div class="small text-muted"><?= htmlspecialchars($text) ?></div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="col-lg-6 col-xl-5 order-1 order-lg-2">
      <div class="card shadow-sm">
        <div class="card-body p-4">
          <h2 class="h4 text-center mb-1"><?= $isLoginTab ? 'Welcome Back' : 'Create Your Account' ?></h2>
          <p class="text-center text-muted small mb-4"><?= $isLoginTab ? 'Sign in to access your account' : 'Register to manage your pets and book appointments' ?></p>

          <div class="pc-tabs mb-4">
            <a href="/vet-clinic/public/login.php" <?= $isLoginTab ? 'class="active" aria-current="page"' : '' ?>>Login</a>
            <a href="/vet-clinic/public/register.php" <?= $isLoginTab ? '' : 'class="active" aria-current="page"' ?>>Create Account</a>
          </div>
