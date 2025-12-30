<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/http.php';
require_once __DIR__ . '/util.php';
require_once __DIR__ . '/epay.php';
require_once __DIR__ . '/oidc.php';
require_once __DIR__ . '/delivery.php';
require_once __DIR__ . '/admin.php';

app_session_start();

// 每次请求自动确保数据库结构存在
db_migrate(db());

