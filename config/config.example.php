<?php

return [
    'app' => [
        // 用于生成绝对 URL（例如 OIDC 回调后跳转）
        // 生产环境建议配置为 https://你的域名
        'base_url' => 'http://localhost',
    ],

    // LinuxDO Connect OIDC（用户登录）
    'oidc' => [
        // 机密客户端：后端换码 + 建立 session（不要把 secret 暴露到前端）
        'client_id' => 'YOUR_CLIENT_ID',
        'client_secret' => 'YOUR_CLIENT_SECRET',
        'redirect_uri' => 'http://localhost/oidc/callback',

        // 只可访问 .org：实际请求端点使用 .org
        'authorization_endpoint' => 'https://connect.linuxdo.org/oauth2/authorize',
        'token_endpoint' => 'https://connect.linuxdo.org/oauth2/token',
        'userinfo_endpoint' => 'https://connect.linuxdo.org/api/user',
        'jwks_uri' => 'https://connect.linuxdo.org/.well-known/jwks.json',

        // 按提供方发现文档声明校验 issuer（通常 SDK/实现会强校验）
        'expected_issuer' => 'https://connect.linux.do/',

        // 默认 scope
        'scope' => 'openid profile email',
    ],

    // Linux.do Credit 支付配置（下单支付）
    'epay' => [
        'pid' => 'YOUR_EPAY_PID',
        'key' => 'YOUR_EPAY_KEY',
        'gateway' => 'https://credit.linux.do/epay',
    ],

    // SQLite 数据库（轻量持久化）
    'database' => [
        'path' => __DIR__ . '/../data/app.db',
    ],

    // 管理员后台：账号密码 + 隐蔽入口（不使用 OIDC）
    'admin' => [
        // 访问后台的入口路径（建议随机一点）
        // 例如：/__admin_8f3a2c
        'entry_path' => '/__admin_change_me',
        'username' => 'admin',

        // password_hash：用 password_hash() 生成的 bcrypt 哈希
        // 生成示例：
        // php -r 'echo password_hash("YOUR_PASSWORD", PASSWORD_DEFAULT), PHP_EOL;'
        'password_hash' => '$2y$10$CHANGE_ME_CHANGE_ME_CHANGE_ME_CHANGE_ME_CHANGE_ME_CHANGE_ME',
    ],
];

