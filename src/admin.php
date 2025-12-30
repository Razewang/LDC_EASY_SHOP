<?php

declare(strict_types=1);

function admin_is_logged_in(): bool
{
    return !empty($_SESSION['admin_logged_in']);
}

function admin_require_login(string $adminBasePath): void
{
    if (!admin_is_logged_in()) {
        redirect($adminBasePath . '/login');
    }
}

function admin_login_attempt(string $username, string $password): bool
{
    $config = app_config();
    $admin = $config['admin'];

    if (!hash_equals((string)$admin['username'], $username)) {
        return false;
    }
    $hash = (string)$admin['password_hash'];
    return password_verify($password, $hash);
}

function admin_logout(): void
{
    unset($_SESSION['admin_logged_in']);
}

