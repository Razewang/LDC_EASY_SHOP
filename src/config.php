<?php

declare(strict_types=1);

function app_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $path = __DIR__ . '/../config/config.php';
    if (!is_file($path)) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo "配置文件不存在：{$path}\n";
        exit;
    }

    /** @var array $loaded */
    $loaded = require $path;
    $config = $loaded;
    return $config;
}

