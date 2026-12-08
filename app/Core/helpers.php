<?php

function requireLogin(): void
{
    if (!isset($_SESSION['admin_id'])) {
        header('Location: /login');
        exit;
    }
}

function checkCsrf(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) {
        http_response_code(403);
        exit('Form expired. Go back and refresh the page.');
    }
}

function e(?string $text): string
{
    return htmlspecialchars($text ?? '');
}