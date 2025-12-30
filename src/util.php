<?php

declare(strict_types=1);

function app_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => $isHttps,
        'samesite' => 'Lax',
    ]);

    session_name('CDKSESSID');
    session_start();
}

function base_url(): string
{
    $config = app_config();
    $base = $config['app']['base_url'] ?? '';
    $base = rtrim((string)$base, '/');
    return $base !== '' ? $base : '';
}

function redirect(string $pathOrUrl, int $status = 302): void
{
    if (str_starts_with($pathOrUrl, 'http://') || str_starts_with($pathOrUrl, 'https://')) {
        header('Location: ' . $pathOrUrl, true, $status);
        exit;
    }

    $path = $pathOrUrl === '' ? '/' : $pathOrUrl;
    if ($path[0] !== '/') {
        $path = '/' . $path;
    }
    header('Location: ' . $path, true, $status);
    exit;
}

function json_response(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function now_iso(): string
{
    return gmdate('c');
}

function random_base64url(int $bytes): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

function money_to_cents(string $money): int
{
    $money = trim($money);
    if ($money === '') {
        return 0;
    }

    if (!preg_match('/^\\d+(\\.\\d{1,2})?$/', $money)) {
        return 0;
    }

    if (strpos($money, '.') === false) {
        return ((int)$money) * 100;
    }

    [$intPart, $decPart] = explode('.', $money, 2);
    $decPart = str_pad($decPart, 2, '0');
    return ((int)$intPart) * 100 + (int)substr($decPart, 0, 2);
}

function cents_to_money(int $cents): string
{
    $neg = $cents < 0;
    $cents = abs($cents);
    $int = intdiv($cents, 100);
    $dec = $cents % 100;
    return ($neg ? '-' : '') . $int . '.' . str_pad((string)$dec, 2, '0', STR_PAD_LEFT);
}

function normalize_path(string $path): string
{
    $path = trim($path);
    if ($path === '') {
        return '/';
    }
    if ($path[0] !== '/') {
        $path = '/' . $path;
    }
    $path = rtrim($path, '/');
    if ($path === '') {
        $path = '/';
    }
    if (str_contains($path, '..')) {
        throw new RuntimeException('非法路径配置');
    }
    return $path;
}

function h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function flash_set(string $key, string $message): void
{
    if (!isset($_SESSION['_flash']) || !is_array($_SESSION['_flash'])) {
        $_SESSION['_flash'] = [];
    }
    $_SESSION['_flash'][$key] = $message;
}

function flash_pop(string $key): string
{
    if (!isset($_SESSION['_flash']) || !is_array($_SESSION['_flash'])) {
        return '';
    }
    $msg = (string)($_SESSION['_flash'][$key] ?? '');
    unset($_SESSION['_flash'][$key]);
    return $msg;
}
