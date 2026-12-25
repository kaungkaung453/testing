
<?php

require_once __DIR__ . '/../config/db.php';

// Destroy an invalid or unauthorized session
function invalidateSession(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    session_destroy();

    header('Location: /vet-clinic/public/login.php');
    exit;
}

// Verify authentication and account status
function requireLogin(): void
{
    global $pdo;

    if (empty($_SESSION['user_id'])) {
        invalidateSession();
    }

    $stmt = $pdo->prepare(
        'SELECT user_id, role, status
         FROM users
         WHERE user_id = ?
         LIMIT 1'
    );

    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch();

    if (!$user || strtolower($user['status']) !== 'active') {
        invalidateSession();
    }

    $allowedRoles = ['customer', 'vet', 'admin'];

    if (!in_array($user['role'], $allowedRoles, true)) {
        invalidateSession();
    }

    // Reject sessions if the account role has changed
    if (($_SESSION['role'] ?? '') !== $user['role']) {
        invalidateSession();
    }
}

// Enforce role-based access control
function requireRole(string $role): void
{
    requireLogin();

    if ($_SESSION['role'] !== $role) {
        http_response_code(403);

        echo '<h3>403 Access Denied</h3>';
        echo '<p>You do not have permission to view this page.</p>';

        exit;
    }
}
