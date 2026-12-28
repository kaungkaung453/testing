<?php
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/csrf.php';

// Accept POST requests only.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('405 Method Not Allowed.');
}

// Verify CSRF token before destroying the session.
verifyCsrf();

// Clear all session variables.
$_SESSION = [];

// Delete the session cookie.
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(session_name(), '', [
        'expires'  => time() - 42000,
        'path'     => $params['path'],
        'domain'   => $params['domain'],
        'secure'   => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax'
    ]);
}

// Destroy the server-side session.
session_destroy();

// Redirect using the POST-Redirect-GET pattern.
header('Location: /vet-clinic/public/login.php', true, 303);
exit;
