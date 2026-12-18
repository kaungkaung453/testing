<?php
require_once __DIR__ . '/../config/db.php';

if (!empty($_SESSION['user_id'])) {
    $role = $_SESSION['role'] ?? 'customer';
    if ($role === 'admin') {
        header('Location: /vet-clinic/admin/appointments.php');
        exit;
    } elseif ($role === 'vet') {
        header('Location: /vet-clinic/vet/appointments.php');
        exit;
    } else {
        header('Location: /vet-clinic/customer/pets.php');
        exit;
    }
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        $error = 'Please enter both email and password.';
    } else {
        $stmt = $pdo->prepare("SELECT user_id, full_name, email, password_hash, role, status FROM users WHERE email = :email LIMIT 1");
        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $error = 'Invalid email or password.';
        } elseif ($user['status'] !== 'active') {
            $error = 'Your account is inactive. Please contact the clinic manager.';
        } else {
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int) $user['user_id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role'] = $user['role'];

            if ($user['role'] === 'admin') {
                header('Location: /vet-clinic/admin/appointments.php');
                exit;
            } elseif ($user['role'] === 'vet') {
                header('Location: /vet-clinic/vet/appointments.php');
                exit;
            } else {
                header('Location: /vet-clinic/customer/pets.php');
                exit;
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Login - Veterinary Clinic & Pet Care</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container py-5">
  <div class="row justify-content-center">
    <div class="col-md-5">
      <div class="card shadow-sm">
        <div class="card-body p-4">
          <h4 class="mb-3 text-center">Clinic Portal Login</h4>

          <?php if ($error !== ''): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
          <?php endif; ?>

          <form method="POST" action="">
            <div class="mb-3">
              <label class="form-label">Email Address</label>
              <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required>
            </div>
            <div class="mb-3">
              <label class="form-label">Password</label>
              <input type="password" name="password" class="form-control" required>
            </div>
            <button type="submit" class="btn btn-primary w-100">Sign In</button>
          </form>

          <hr>
          <p class="mb-0 text-center small">
            New pet owner? <a href="/vet-clinic/public/register.php">Create an account</a>
          </p>
        </div>
      </div>
    </div>
  </div>
</div>
</body>
</html>
