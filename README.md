# CDK 发卡站（OIDC 登录 + Linux.do Credit 支付）

## 功能

- LinuxDO Connect OIDC 登录（用户）
- 商品购买（Linux.do Credit 支付）
- 支付回调后自动发货（CDK）
- SQLite 轻量存储（用户/商品/库存/订单/发货记录）
- 网页后台：商品上架与库存导入/管理（管理员账号密码 + 隐蔽入口）

## 部署（Docker，自部署）

1. 复制配置文件并填写：

```bash
cp config/config.example.php config/config.php
```

2. 生成管理员密码哈希并写入 `config/config.php`：

```bash
php -r 'echo password_hash("YOUR_PASSWORD", PASSWORD_DEFAULT), PHP_EOL;'
```

3. 启动：

```bash
docker compose up -d --build
```

3. 访问：

- 首页：`http://localhost/`
- 用户登录：`http://localhost/login`
- 管理后台入口：`{admin.entry_path}/login`（见 `config/config.php` 的 `admin.entry_path`）

## 重要说明

- 本项目只使用 `connect.linuxdo.org` 作为实际请求域名，但会按 OIDC 规范校验 `issuer` 为 `https://connect.linux.do/`（与提供方发现文档一致）。
- 请将 Linux.do Credit 控制台中的：
  - **通知地址** 指向：`https://你的域名/api/notify`
  - **回调地址** 指向：`https://你的域名/pay/return`
