<?php
require_once __DIR__ . '/../config/db.php';

function requireLogin(): void {
    if (empty($_SESSION['user_id'])) {
        header('Location: /vet-clinic/public/login.php');
        exit;
    }
}

function requireRole(string $role): void {
    requireLogin();
    if (($_SESSION['role'] ?? '') !== $role) {
        http_response_code(403);
        echo '<h3>403 Access Denied</h3><p>You do not have permission to view this page.</p>';
        exit;
    }
}
