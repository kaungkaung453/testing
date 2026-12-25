
<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth_guard.php';
require_once __DIR__ . '/../includes/csrf.php';

// Authenticated users do not need to register.
if (!empty($_SESSION['user_id'])) {
    header('Location: /vet-clinic/public/login.php');
    exit;
}

$errors = [];
$fullName = '';
$email = '';
$phone = '';

function registrationInput(string $field): string
{
    $value = $_POST[$field] ?? '';
    return is_string($value) ? $value : '';
}

function escapeHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    verifyCsrf();

    $fullName = trim(registrationInput('full_name'));
    $email = strtolower(trim(registrationInput('email')));
    $phone = trim(registrationInput('phone'));
    $password = registrationInput('password');
    $confirmPassword = registrationInput('confirm_password');

    // Full name validation
    if (
        !mb_check_encoding($fullName, 'UTF-8') ||
        mb_strlen($fullName, 'UTF-8') < 2 ||
        mb_strlen($fullName, 'UTF-8') > 100
    ) {
        $errors[] = 'Full name must contain 2 to 100 characters.';
    }

    // Email validation
    if (
        strlen($email) > 120 ||
        !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {
        $errors[] = 'Please enter a valid email address.';
    }

    // Optional phone number validation
    if ($phone !== '') {
        $digits = preg_replace('/\D/', '', $phone);

        if (
            strlen($phone) > 25 ||
            !preg_match('/^\+?[0-9 ()-]+$/D', $phone) ||
            strlen($digits) < 7 ||
            strlen($digits) > 15
        ) {
            $errors[] = 'Please enter a valid phone number.';
        }
    }

    // Password validation
    if (
        !mb_check_encoding($password, 'UTF-8') ||
        mb_strlen($password, 'UTF-8') < 8
    ) {
        $errors[] = 'Password must contain at least 8 characters.';
    }

    if (strlen($password) > 72 || strpos($password, "\0") !== false) {
        $errors[] = 'Password contains unsupported characters or exceeds 72 bytes.';
    }

    if ($password !== $confirmPassword) {
        $errors[] = 'Passwords do not match.';
    }

    // Register only when validation succeeds.
    if (empty($errors)) {
        try {
            $passwordHash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );

            $stmt = $pdo->prepare("
                INSERT INTO users (
                    full_name,
                    email,
                    password_hash,
                    phone,
                    role,
                    status
                ) VALUES (
                    :full_name,
                    :email,
                    :password_hash,
                    :phone,
                    'customer',
                    'active'
                )
            ");

            $stmt->execute([
                ':full_name' => $fullName,
                ':email' => $email,
                ':password_hash' => $passwordHash,
                ':phone' => $phone === '' ? null : $phone
            ]);

            header(
                'Location: /vet-clinic/public/login.php?registered=1',
                true,
                303
            );
            exit;

        } catch (PDOException $e) {

            // MariaDB/MySQL duplicate unique key.
            if (
                $e->getCode() === '23000' &&
                (int) ($e->errorInfo[1] ?? 0) === 1062
            ) {
                $errors[] = 'Unable to register with this email address.';
            } else {
                error_log(
                    'Registration error: ' . $e->getMessage()
                );

                $errors[] = 'Registration failed. Please try again later.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1">

    <title>Register - PawCare Clinic</title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
          rel="stylesheet">
</head>

<body class="bg-light">

<div class="container py-5">
    <div class="row justify-content-center">
        <div class="col-md-7 col-lg-5">

            <div class="card shadow-sm border-0">
                <div class="card-body p-4">

                    <div class="text-center mb-4">
                        <h2 class="fw-bold">PawCare Clinic</h2>
                        <h5>Create Customer Account</h5>
                        <p class="text-muted">
                            Register to manage your pets
                            and book appointments.
                        </p>
                    </div>

                    <?php if (!empty($errors)): ?>
                        <div class="alert alert-danger">
                            <ul class="mb-0">
                                <?php foreach ($errors as $error): ?>
                                    <li><?= escapeHtml($error) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <form method="POST">

                        <?= csrfField() ?>

                        <div class="mb-3">
                            <label for="full_name" class="form-label">
                                Full Name
                            </label>

                            <input type="text"
                                   id="full_name"
                                   name="full_name"
                                   class="form-control"
                                   maxlength="100"
                                   minlength="2"
                                   autocomplete="name"
                                   value="<?= escapeHtml($fullName) ?>"
                                   required>
                        </div>

                        <div class="mb-3">
                            <label for="email" class="form-label">
                                Email Address
                            </label>

                            <input type="email"
                                   id="email"
                                   name="email"
                                   class="form-control"
                                   maxlength="120"
                                   autocomplete="email"
                                   value="<?= escapeHtml($email) ?>"
                                   required>
                        </div>

                        <div class="mb-3">
                            <label for="phone" class="form-label">
                                Phone Number (Optional)
                            </label>

                            <input type="tel"
                                   id="phone"
                                   name="phone"
                                   class="form-control"
                                   maxlength="25"
                                   autocomplete="tel"
                                   value="<?= escapeHtml($phone) ?>">
                        </div>

                        <div class="mb-3">
                            <label for="password" class="form-label">
                                Password
                            </label>

                            <input type="password"
                                   id="password"
                                   name="password"
                                   class="form-control"
                                   minlength="8"
                                   maxlength="72"
                                   autocomplete="new-password"
                                   required>

                            <div class="form-text">
                                Minimum 8 characters.
                                Maximum 72 bytes.
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="confirm_password"
                                   class="form-label">
                                Confirm Password
                            </label>

                            <input type="password"
                                   id="confirm_password"
                                   name="confirm_password"
                                   class="form-control"
                                   minlength="8"
                                   maxlength="72"
                                   autocomplete="new-password"
                                   required>
                        </div>

                        <button type="submit"
                                class="btn btn-primary w-100">
                            Create Account
                        </button>

                    </form>

                    <div class="text-center mt-3">
                        Already have an account?
                        <a href="login.php">Sign In</a>
                    </div>

                </div>
            </div>

        </div>
    </div>
</div>

</body>
</html>
