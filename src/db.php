<?php

declare(strict_types=1);

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = app_config();
    $path = (string)($config['database']['path'] ?? (__DIR__ . '/../data/app.db'));
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }

    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec('PRAGMA foreign_keys = ON;');
    $pdo->exec('PRAGMA journal_mode = WAL;');

    return $pdo;
}

function db_migrate(PDO $db): void
{
    $db->exec(
        "CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sub TEXT NOT NULL UNIQUE,
            username TEXT,
            login TEXT,
            name TEXT,
            email TEXT,
            avatar_url TEXT,
            created_at TEXT NOT NULL,
            last_login_at TEXT NOT NULL
        );"
    );

    $db->exec(
        "CREATE TABLE IF NOT EXISTS products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT,
            price_cents INTEGER NOT NULL,
            active INTEGER NOT NULL DEFAULT 1,
            delivery_mode TEXT NOT NULL,
            fixed_cdk TEXT,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );"
    );

    $db->exec(
        "CREATE TABLE IF NOT EXISTS product_cdks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_id INTEGER NOT NULL,
            cdk TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'available',
            assigned_order_id INTEGER,
            assigned_at TEXT,
            created_at TEXT NOT NULL,
            UNIQUE(product_id, cdk),
            FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE
        );"
    );

    $db->exec(
        "CREATE TABLE IF NOT EXISTS orders (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_no TEXT NOT NULL UNIQUE,
            user_id INTEGER NOT NULL,
            product_id INTEGER NOT NULL,
            amount_cents INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            trade_no TEXT,
            pay_time TEXT,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL,
            FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
            FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE RESTRICT
        );"
    );

    $db->exec(
        "CREATE TABLE IF NOT EXISTS deliveries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            cdk TEXT NOT NULL,
            created_at TEXT NOT NULL,
            FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE CASCADE
        );"
    );

    $db->exec("CREATE INDEX IF NOT EXISTS idx_orders_user_id ON orders(user_id);");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_orders_status ON orders(status);");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_product_cdks_product_id_status ON product_cdks(product_id, status);");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_deliveries_order_id ON deliveries(order_id);");
}

