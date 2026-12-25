
<?php

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/csrf.php';

// Login security settings
const MAX_LOGIN_ATTEMPTS = 5;
const LOGIN_LOCKOUT_SECONDS = 300;

// Redirect users according to their verified role
function redirectByRole(string $role): void
{
    $routes = [
        'admin'    => '/vet-clinic/admin/appointments.php',
        'vet'      => '/vet-clinic/vet/appointments.php',
        'customer' => '/vet-clinic/customer/pets.php',
    ];

    if (!isset($routes[$role])) {
        invalidateSession();
    }

    header('Location: ' . $routes[$role]);
    exit;
}

// Verify existing authenticated sessions
if (!empty($_SESSION['user_id'])) {
    requireLogin();
    redirectByRole($_SESSION['role']);
}

// Initialize login variables
$error = '';
$email = '';
$now = time();

// Initialize login attempt tracking
if (!isset($_SESSION['login_attempts'])) {
    $_SESSION['login_attempts'] = 0;
}

if (!isset($_SESSION['login_locked_until'])) {
    $_SESSION['login_locked_until'] = 0;
}

// Reset expired lockout
if (
    $_SESSION['login_locked_until'] > 0 &&
    $now >= $_SESSION['login_locked_until']
) {
    $_SESSION['login_attempts'] = 0;
    $_SESSION['login_locked_until'] = 0;
}

// Process login submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verifyCsrf();

    $email = isset($_POST['email']) && is_string($_POST['email'])
        ? strtolower(trim($_POST['email']))
        : '';

    $password = isset($_POST['password']) && is_string($_POST['password'])
        ? $_POST['password']
        : '';

    if ($now < $_SESSION['login_locked_until']) {

        $remaining = (int) ceil(
            ($_SESSION['login_locked_until'] - $now) / 60
        );

        $error = "Too many login attempts. Please try again in $remaining minute(s).";

    } elseif (
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($email) > 254 ||
        $password === '' ||
        strlen($password) > 4096
    ) {

        $error = 'Please enter a valid email address and password.';

    } else {

        $stmt = $pdo->prepare(
            'SELECT user_id, full_name, email,
                    password_hash, role, status
             FROM users
             WHERE email = :email
             LIMIT 1'
        );

        $stmt->execute(['email' => $email]);
        $user = $stmt->fetch();

        // Dummy hash reduces account enumeration through timing
        $dummyHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

        $passwordValid = password_verify(
            $password,
            $user ? $user['password_hash'] : $dummyHash
        );

        $allowedRoles = ['customer', 'vet', 'admin'];

        if (
            !$user ||
            !$passwordValid ||
            $user['status'] !== 'active' ||
            !in_array($user['role'], $allowedRoles, true)
        ) {

            $_SESSION['login_attempts']++;

            if ($_SESSION['login_attempts'] >= MAX_LOGIN_ATTEMPTS) {

                $_SESSION['login_locked_until'] =
                    $now + LOGIN_LOCKOUT_SECONDS;

                $error = 'Too many login attempts. Please try again in 5 minutes.';

            } else {

                $error = 'Invalid email or password.';

            }

        } else {

            // Prevent session fixation
            session_regenerate_id(true);

            // Remove previous session information
            $_SESSION = [];

            // Establish authenticated session
            $_SESSION['user_id'] = (int) $user['user_id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role'] = $user['role'];
            $_SESSION['login_time'] = time();

            // Generate a fresh security token
            csrfToken();

            redirectByRole($user['role']);
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Login - PawCare Clinic</title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet">
</head>

<body class="bg-light">

<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-5">

            <div class="card shadow-sm">
                <div class="card-body p-4">

                    <h4 class="mb-3 text-center">
                        Clinic Portal Login
                    </h4>

                    <?php if ($error !== ''): ?>

                        <div class="alert alert-danger" role="alert">
                            <?= htmlspecialchars(
                                $error,
                                ENT_QUOTES,
                                'UTF-8'
                            ) ?>
                        </div>

                    <?php endif; ?>

                    <form method="POST" action="">

                        <?= csrfField() ?>

                        <div class="mb-3">

                            <label for="email" class="form-label">
                                Email Address
                            </label>

                            <input
                                type="email"
                                id="email"
                                name="email"
                                class="form-control"
                                value="<?= htmlspecialchars(
                                    $email,
                                    ENT_QUOTES,
                                    'UTF-8'
                                ) ?>"
                                maxlength="254"
                                autocomplete="username"
                                required>

                        </div>

                        <div class="mb-3">

                            <label for="password" class="form-label">
                                Password
                            </label>

                            <input
                                type="password"
                                id="password"
                                name="password"
                                class="form-control"
                                autocomplete="current-password"
                                required>

                        </div>

                        <button
                            type="submit"
                            class="btn btn-primary w-100">

                            Sign In

                        </button>

                    </form>

                    <hr>

                    <p class="mb-0 text-center small">

                        New pet owner?

                        <a href="/vet-clinic/public/register.php">
                            Create an account
                        </a>

                    </p>

                </div>
            </div>

        </div>
    </div>
</div>

</body>
</html>
