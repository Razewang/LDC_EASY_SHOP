<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

$db = db();
$config = app_config();

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? $path : '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$adminBase = normalize_path((string)$config['admin']['entry_path']);
if ($adminBase !== '/' && str_starts_with($path, $adminBase)) {
    $rel = substr($path, strlen($adminBase));
    $rel = $rel === '' ? '/' : $rel;
    admin_router($db, $adminBase, $rel, $method);
    exit;
}

router($db, $path, $method);

function router(PDO $db, string $path, string $method): void
{
    if ($path === '/') {
        page_home($db);
        return;
    }

    if ($path === '/login') {
        oidc_start_login('/');
        return;
    }

    if ($path === '/oidc/callback') {
        try {
            oidc_handle_callback();
        } catch (Throwable $e) {
            http_response_code(400);
            echo '登录失败：' . h($e->getMessage());
        }
        return;
    }

    if ($path === '/logout') {
        session_destroy();
        redirect('/');
        return;
    }

    if ($path === '/buy' && $method === 'POST') {
        page_buy($db);
        return;
    }

    if ($path === '/order') {
        page_order($db);
        return;
    }

    if ($path === '/pay/return') {
        $orderNo = (string)($_GET['out_trade_no'] ?? $_GET['order_no'] ?? '');
        if ($orderNo !== '') {
            redirect('/order?order_no=' . urlencode($orderNo));
        }
        redirect('/');
        return;
    }

    if ($path === '/api/notify') {
        api_notify($db);
        return;
    }

    if ($path === '/api/query-order') {
        api_query_order($db);
        return;
    }

    if ($path === '/api/products') {
        api_products($db);
        return;
    }

    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "404 Not Found\n";
}

function current_user_id(): int
{
    return (int)($_SESSION['user_id'] ?? 0);
}

function require_user_login(string $returnTo): void
{
    if (current_user_id() > 0) {
        return;
    }
    oidc_start_login($returnTo);
}

function page_layout(string $title, string $contentHtml): void
{
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . h($title) . '</title>';
    echo '<link rel="stylesheet" href="/assets/style.css">';
    echo '</head><body><div class="container">';
    echo $contentHtml;
    echo '</div></body></html>';
}

function page_home(PDO $db): void
{
    $userId = current_user_id();
    $userName = (string)($_SESSION['user_name'] ?? '');

    $stmt = $db->query('SELECT * FROM products ORDER BY id DESC');
    $products = $stmt->fetchAll() ?: [];

    $html = '<div class="topbar"><div><h1 style="margin:0">CDK 发卡站</h1><div class="muted">OIDC 登录后购买并自动发货</div></div><div>';
    if ($userId > 0) {
        $html .= '<span class="badge">已登录：' . h($userName) . '</span> ';
        $html .= '<a class="btn" href="/logout">退出</a>';
    } else {
        $html .= '<a class="btn btn-primary" href="/login">使用 LinuxDO 登录</a>';
    }
    $html .= '</div></div>';

    $html .= '<div class="card"><div class="muted">Linux.do Credit 配置：通知地址 <code>/api/notify</code>，回调地址 <code>/pay/return</code>。</div></div>';

    $html .= '<div class="row">';
    foreach ($products as $p) {
        $stock = product_stock($db, $p);
        $availableText = '0';
        $hasStock = false;

        if ($stock['type'] === 'infinite') {
            $hasStock = ($stock['available'] === null);
            $availableText = $hasStock ? '∞（固定码）' : '0（未配置固定码）';
        } else {
            $available = (int)$stock['available'];
            $availableText = (string)$available;
            $hasStock = $available > 0;
        }

        $active = (int)($p['active'] ?? 0) === 1;
        $canBuy = $hasStock && $active && $userId > 0;

        $html .= '<div class="card">';
        $html .= '<div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start">';
        $html .= '<div><div style="font-weight:700;font-size:18px">' . h((string)$p['name']) . '</div>';
        if (trim((string)($p['description'] ?? '')) !== '') {
            $html .= '<div class="muted" style="margin-top:6px">' . nl2br(h((string)$p['description'])) . '</div>';
        }
        $html .= '</div>';
        $html .= '<div class="badge">库存：' . h($availableText) . '</div>';
        $html .= '</div>';

        $price = cents_to_money((int)$p['price_cents']);
        $html .= '<div style="margin-top:10px">价格：<span style="font-weight:700">LDC ' . h($price) . '</span></div>';

        if (!$active) {
            $html .= '<div class="muted" style="margin-top:10px">该商品已下架</div>';
        } elseif ($userId <= 0) {
            $html .= '<div class="muted" style="margin-top:10px">登录后可购买</div>';
        } elseif (!$hasStock) {
            $html .= '<div class="danger" style="margin-top:10px">库存不足</div>';
        }

        $html .= '<form method="post" action="/buy" style="margin-top:12px">';
        $html .= '<input type="hidden" name="product_id" value="' . (int)$p['id'] . '">';
        $html .= '<button class="btn btn-primary" type="submit" ' . ($canBuy ? '' : 'disabled') . '>购买</button>';
        $html .= '</form>';

        $html .= '</div>';
    }
    $html .= '</div>';

    page_layout('CDK 发卡站', $html);
}

function page_buy(PDO $db): void
{
    require_user_login('/'); // 购买入口仅从首页进入即可

    $productId = (int)($_POST['product_id'] ?? 0);
    if ($productId <= 0) {
        http_response_code(400);
        echo '参数错误';
        return;
    }

    $stmt = $db->prepare('SELECT * FROM products WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $productId]);
    $product = $stmt->fetch();
    if (!$product || (int)($product['active'] ?? 0) !== 1) {
        http_response_code(404);
        echo '商品不存在或已下架';
        return;
    }

    $stock = product_stock($db, $product);
    $hasStock = false;
    if ($stock['type'] === 'infinite') {
        $hasStock = ($stock['available'] === null);
    } else {
        $hasStock = ((int)$stock['available']) > 0;
    }
    if (!$hasStock) {
        http_response_code(400);
        echo '库存不足';
        return;
    }

    $userId = current_user_id();
    $now = now_iso();
    $orderNo = 'RW' . gmdate('YmdHis') . random_int(1000, 9999);
    $amountCents = (int)$product['price_cents'];

    $stmt = $db->prepare(
        'INSERT INTO orders (order_no, user_id, product_id, amount_cents, status, created_at, updated_at) VALUES (:no,:uid,:pid,:amt,:st,:t,:t)'
    );
    $stmt->execute([
        ':no' => $orderNo,
        ':uid' => $userId,
        ':pid' => (int)$product['id'],
        ':amt' => $amountCents,
        ':st' => 'pending',
        ':t' => $now,
    ]);

    $payUrl = epay_pay_url();
    $payParams = epay_pay_params($orderNo, (string)$product['name'], $amountCents);

    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>跳转支付</title></head><body>';
    echo '<p>正在跳转支付，请稍候…</p>';
    echo '<form id="f" method="post" action="' . h($payUrl) . '">';
    foreach ($payParams as $k => $v) {
        echo '<input type="hidden" name="' . h((string)$k) . '" value="' . h((string)$v) . '">';
    }
    echo '</form>';
    echo '<script>document.getElementById("f").submit();</script>';
    echo '</body></html>';
}

function page_order(PDO $db): void
{
    $orderNo = (string)($_GET['order_no'] ?? '');
    if ($orderNo === '') {
        redirect('/');
    }
    require_user_login('/order?order_no=' . urlencode($orderNo));

    $userId = current_user_id();
    $stmt = $db->prepare('SELECT o.*, p.name AS product_name FROM orders o JOIN products p ON p.id=o.product_id WHERE o.order_no=:no LIMIT 1');
    $stmt->execute([':no' => $orderNo]);
    $order = $stmt->fetch();
    if (!$order || (int)$order['user_id'] !== $userId) {
        http_response_code(404);
        echo '订单不存在';
        return;
    }

    if (isset($_GET['refresh']) && ($order['status'] ?? '') !== 'delivered') {
        $result = epay_query_order($orderNo);
        if (is_array($result) && (int)($result['code'] ?? 0) === 1 && (int)($result['status'] ?? 0) === 1) {
            try {
                $db->beginTransaction();
                $now = now_iso();
                $db->prepare('UPDATE orders SET status=:s, trade_no=:tn, pay_time=:pt, updated_at=:t WHERE id=:id')->execute([
                    ':s' => 'paid',
                    ':tn' => (string)($result['trade_no'] ?? ''),
                    ':pt' => (string)($result['endtime'] ?? $now),
                    ':t' => $now,
                    ':id' => (int)$order['id'],
                ]);
                try {
                    deliver_order($db, (int)$order['id']);
                } catch (Throwable $e) {
                }
                $db->commit();
            } catch (Throwable $e) {
                if ($db->inTransaction()) {
                    $db->rollBack();
                }
            }
        }
        redirect('/order?order_no=' . urlencode($orderNo));
    }

    $deliveries = order_deliveries($db, (int)$order['id']);
    $status = (string)$order['status'];
    $statusText = match ($status) {
        'pending' => '未支付',
        'paid' => '已支付（待发货）',
        'delivered' => '已发货',
        default => $status,
    };

    $html = '<div class="topbar"><div><h1 style="margin:0">订单详情</h1><div class="muted">订单号：' . h($orderNo) . '</div></div>';
    $html .= '<div><a class="btn" href="/">返回首页</a></div></div>';

    $html .= '<div class="card">';
    $html .= '<div>商品：<strong>' . h((string)$order['product_name']) . '</strong></div>';
    $html .= '<div>金额：<strong>LDC ' . h(cents_to_money((int)$order['amount_cents'])) . '</strong></div>';
    $html .= '<div>状态：<span class="badge">' . h($statusText) . '</span></div>';
    if (!empty($order['pay_time'])) {
        $html .= '<div class="muted">支付时间：' . h((string)$order['pay_time']) . '</div>';
    }
    $html .= '<div style="margin-top:12px"><a class="btn" href="/order?order_no=' . urlencode($orderNo) . '&refresh=1">刷新支付/发货状态</a></div>';
    $html .= '</div>';

    if ($deliveries) {
        $html .= '<div class="card"><h2 style="margin-top:0">你的 CDK</h2>';
        $html .= '<table class="table"><thead><tr><th>CDK</th><th>发货时间</th></tr></thead><tbody>';
        foreach ($deliveries as $d) {
            $html .= '<tr><td><code>' . h((string)$d['cdk']) . '</code></td><td class="muted">' . h((string)$d['created_at']) . '</td></tr>';
        }
        $html .= '</tbody></table></div>';
    } elseif ($status === 'paid') {
        $html .= '<div class="card"><div class="danger">订单已支付，但暂未发货（可能是库存不足或回调延迟）。请稍后点击“刷新”。</div></div>';
    } else {
        $html .= '<div class="card"><div class="muted">支付完成后将自动发货并在此页面展示。</div></div>';
    }

    page_layout('订单详情', $html);
}

function api_products(PDO $db): void
{
    $stmt = $db->query('SELECT * FROM products WHERE active = 1 ORDER BY id DESC');
    $products = [];
    foreach (($stmt->fetchAll() ?: []) as $p) {
        $stock = product_stock($db, $p);
        $products[] = [
            'id' => (int)$p['id'],
            'name' => (string)$p['name'],
            'description' => (string)($p['description'] ?? ''),
            'price' => cents_to_money((int)$p['price_cents']),
            'delivery_mode' => (string)$p['delivery_mode'],
            'stock' => $stock,
        ];
    }
    json_response(['code' => 200, 'data' => $products]);
}

function api_query_order(PDO $db): void
{
    require_user_login('/'); // 简化：必须登录
    $orderNo = (string)($_GET['order_no'] ?? '');
    if ($orderNo === '') {
        json_response(['code' => 400, 'message' => '订单号不能为空'], 400);
    }

    $stmt = $db->prepare('SELECT * FROM orders WHERE order_no=:no LIMIT 1');
    $stmt->execute([':no' => $orderNo]);
    $order = $stmt->fetch();
    if (!$order || (int)$order['user_id'] !== current_user_id()) {
        json_response(['code' => 404, 'message' => '订单不存在'], 404);
    }

    $deliveries = order_deliveries($db, (int)$order['id']);
    json_response([
        'code' => 200,
        'data' => [
            'order_no' => (string)$order['order_no'],
            'status' => (string)$order['status'],
            'amount' => cents_to_money((int)$order['amount_cents']),
            'deliveries' => $deliveries,
        ],
    ]);
}

function api_notify(PDO $db): void
{
    $params = $_GET;
    $receiveSign = (string)($params['sign'] ?? '');
    if ($receiveSign === '') {
        echo 'fail';
        return;
    }

    $secret = (string)app_config()['epay']['key'];
    $signParams = $params;
    unset($signParams['sign'], $signParams['sign_type']);
    if (!epay_verify_sign($signParams, $secret, $receiveSign)) {
        echo 'fail';
        return;
    }

    $orderNo = (string)($params['out_trade_no'] ?? '');
    if ($orderNo === '' || !preg_match('/^[A-Za-z0-9]+$/', $orderNo)) {
        echo 'fail';
        return;
    }

    $tradeStatus = (string)($params['trade_status'] ?? '');
    if ($tradeStatus !== 'TRADE_SUCCESS') {
        echo 'fail';
        return;
    }

    $stmt = $db->prepare('SELECT * FROM orders WHERE order_no=:no LIMIT 1');
    $stmt->execute([':no' => $orderNo]);
    $order = $stmt->fetch();
    if (!$order) {
        echo 'fail';
        return;
    }

    $moneyCents = money_to_cents((string)($params['money'] ?? ''));
    if ($moneyCents <= 0 || $moneyCents !== (int)$order['amount_cents']) {
        echo 'fail';
        return;
    }

    try {
        $db->beginTransaction();

        $stmt = $db->prepare('SELECT status FROM orders WHERE id=:id LIMIT 1');
        $stmt->execute([':id' => (int)$order['id']]);
        $cur = $stmt->fetch();
        $status = (string)($cur['status'] ?? '');
        if ($status === 'delivered') {
            $db->commit();
            echo 'success';
            return;
        }

        $now = now_iso();
        $db->prepare('UPDATE orders SET status=:s, trade_no=:tn, pay_time=:pt, updated_at=:t WHERE id=:id')->execute([
            ':s' => 'paid',
            ':tn' => (string)($params['trade_no'] ?? ''),
            ':pt' => $now,
            ':t' => $now,
            ':id' => (int)$order['id'],
        ]);

        try {
            deliver_order($db, (int)$order['id']);
        } catch (Throwable $e) {
        }

        $db->commit();
        echo 'success';
        return;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        echo 'fail';
        return;
    }
}

function admin_router(PDO $db, string $adminBase, string $rel, string $method): void
{
    $rel = $rel === '' ? '/' : $rel;
    if ($rel === '/login') {
        if ($method === 'POST') {
            $u = (string)($_POST['username'] ?? '');
            $p = (string)($_POST['password'] ?? '');
            if (admin_login_attempt($u, $p)) {
                $_SESSION['admin_logged_in'] = true;
                redirect($adminBase . '/');
            }
            admin_page_layout('管理员登录', admin_login_form('账号或密码错误'));
            return;
        }
        admin_page_layout('管理员登录', admin_login_form(''));
        return;
    }

    if ($rel === '/logout') {
        admin_logout();
        redirect($adminBase . '/login');
        return;
    }

    admin_require_login($adminBase);

    if ($rel === '/' || $rel === '') {
        $body = '<div class="topbar"><div><h1 style="margin:0">后台管理</h1><div class="muted">入口：' . h($adminBase) . '</div></div>';
        $body .= '<div><a class="btn" href="' . h($adminBase) . '/logout">退出</a></div></div>';
        $body .= '<div class="card"><div class="row">';
        $body .= '<div><a class="btn btn-primary" href="' . h($adminBase) . '/products">商品管理</a></div>';
        $body .= '<div><a class="btn btn-primary" href="' . h($adminBase) . '/inventory">库存管理</a></div>';
        $body .= '<div><a class="btn btn-primary" href="' . h($adminBase) . '/orders">订单列表</a></div>';
        $body .= '</div></div>';
        admin_page_layout('后台管理', $body);
        return;
    }

    if ($rel === '/products') {
        admin_page_products($db, $adminBase, $method);
        return;
    }

    if ($rel === '/inventory') {
        admin_page_inventory($db, $adminBase, $method);
        return;
    }

    if ($rel === '/orders') {
        admin_page_orders($db, $adminBase);
        return;
    }

    http_response_code(404);
    echo '404';
}

function admin_page_layout(string $title, string $contentHtml): void
{
    page_layout($title, '<div class="card"><a class="btn" href="/">返回前台</a></div>' . $contentHtml);
}

function admin_login_form(string $error): string
{
    $html = '<div class="card"><h1 style="margin-top:0">管理员登录</h1>';
    if ($error !== '') {
        $html .= '<div class="danger" style="margin-bottom:10px">' . h($error) . '</div>';
    }
    $html .= '<form method="post"><div style="margin-bottom:10px"><label>账号</label><input name="username" autocomplete="username"></div>';
    $html .= '<div style="margin-bottom:10px"><label>密码</label><input name="password" type="password" autocomplete="current-password"></div>';
    $html .= '<button class="btn btn-primary" type="submit">登录</button></form></div>';
    return $html;
}

function admin_page_products(PDO $db, string $adminBase, string $method): void
{
    $flashOk = flash_pop('admin_ok');
    $flashErr = flash_pop('admin_err');
    $error = '';

    if ($method === 'POST') {
        $action = (string)($_POST['action'] ?? 'create');
        $name = trim((string)($_POST['name'] ?? ''));
        $desc = trim((string)($_POST['description'] ?? ''));
        $price = trim((string)($_POST['price'] ?? ''));
        $active = isset($_POST['active']) ? 1 : 0;
        $mode = (string)($_POST['delivery_mode'] ?? 'pool_unique');
        $fixed = trim((string)($_POST['fixed_cdk'] ?? ''));
        $id = (int)($_POST['id'] ?? 0);

        if ($action === 'toggle') {
            if ($id <= 0) {
                flash_set('admin_err', '参数错误');
                redirect($adminBase . '/products');
            }
            $stmt = $db->prepare('SELECT active FROM products WHERE id=:id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            if (!$row) {
                flash_set('admin_err', '商品不存在');
                redirect($adminBase . '/products');
            }
            $newActive = ((int)$row['active'] === 1) ? 0 : 1;
            $now = now_iso();
            $db->prepare('UPDATE products SET active=:a, updated_at=:t WHERE id=:id')->execute([
                ':a' => $newActive,
                ':t' => $now,
                ':id' => $id,
            ]);
            flash_set('admin_ok', $newActive ? '已上架' : '已下架');
            redirect($adminBase . '/products');
        }

        $priceCents = money_to_cents($price);
        if ($name === '' || $priceCents <= 0) {
            $error = '名称或价格不合法';
        } elseif (!in_array($mode, ['pool_unique', 'fixed_repeat'], true)) {
            $error = '发货模式不合法';
        } elseif ($action === 'update') {
            if ($id <= 0) {
                $error = '参数错误';
            } else {
                $now = now_iso();
                $stmt = $db->prepare(
                    'UPDATE products SET name=:n, description=:d, price_cents=:p, active=:a, delivery_mode=:m, fixed_cdk=:f, updated_at=:t WHERE id=:id'
                );
                $stmt->execute([
                    ':n' => $name,
                    ':d' => $desc,
                    ':p' => $priceCents,
                    ':a' => $active,
                    ':m' => $mode,
                    ':f' => $mode === 'fixed_repeat' ? $fixed : null,
                    ':t' => $now,
                    ':id' => $id,
                ]);
                flash_set('admin_ok', '商品已更新');
                redirect($adminBase . '/products');
            }
        } else {
            $now = now_iso();
            $stmt = $db->prepare(
                'INSERT INTO products (name, description, price_cents, active, delivery_mode, fixed_cdk, created_at, updated_at)
                 VALUES (:n,:d,:p,:a,:m,:f,:t,:t)'
            );
            $stmt->execute([
                ':n' => $name,
                ':d' => $desc,
                ':p' => $priceCents,
                ':a' => $active,
                ':m' => $mode,
                ':f' => $mode === 'fixed_repeat' ? $fixed : null,
                ':t' => $now,
            ]);
            flash_set('admin_ok', '商品已创建');
            redirect($adminBase . '/products');
        }
    }

    $editId = (int)($_GET['edit_id'] ?? 0);
    $editing = null;
    if ($editId > 0) {
        $stmt = $db->prepare('SELECT * FROM products WHERE id=:id LIMIT 1');
        $stmt->execute([':id' => $editId]);
        $editing = $stmt->fetch();
    }

    $products = $db->query('SELECT * FROM products ORDER BY id DESC')->fetchAll() ?: [];

    $body = '<div class="topbar"><div><h1 style="margin:0">商品管理</h1><div class="muted">创建/上下架商品</div></div>';
    $body .= '<div><a class="btn" href="' . h($adminBase) . '/">返回后台</a></div></div>';

    if ($flashOk !== '') {
        $body .= '<div class="card"><div class="success">' . h($flashOk) . '</div></div>';
    }
    if ($flashErr !== '') {
        $body .= '<div class="card"><div class="danger">' . h($flashErr) . '</div></div>';
    }
    if ($error !== '') {
        $body .= '<div class="card"><div class="danger">' . h($error) . '</div></div>';
    }

    if ($editing) {
        $body .= '<div class="card"><h2 style="margin-top:0">编辑商品 #' . (int)$editing['id'] . '</h2>';
        $body .= '<form method="post">';
        $body .= '<input type="hidden" name="action" value="update">';
        $body .= '<input type="hidden" name="id" value="' . (int)$editing['id'] . '">';
        $body .= '<div class="row"><div><label>名称</label><input name="name" required value="' . h((string)$editing['name']) . '"></div>';
        $body .= '<div><label>价格（LDC）</label><input name="price" required value="' . h(cents_to_money((int)$editing['price_cents'])) . '"></div></div>';
        $body .= '<div style="margin-top:10px"><label>描述</label><textarea name="description">' . h((string)($editing['description'] ?? '')) . '</textarea></div>';
        $body .= '<div class="row" style="margin-top:10px"><div><label>发货模式</label><select name="delivery_mode">';
        $body .= '<option value="pool_unique" ' . (((string)$editing['delivery_mode'] === 'pool_unique') ? 'selected' : '') . '>库存池（顺序发货，不重复）</option>';
        $body .= '<option value="fixed_repeat" ' . (((string)$editing['delivery_mode'] === 'fixed_repeat') ? 'selected' : '') . '>固定码（重复发货）</option>';
        $body .= '</select></div>';
        $body .= '<div><label>固定码（仅固定码模式）</label><input name="fixed_cdk" value="' . h((string)($editing['fixed_cdk'] ?? '')) . '"></div></div>';
        $body .= '<div style="margin-top:10px"><label><input type="checkbox" name="active" ' . (((int)$editing['active'] === 1) ? 'checked' : '') . '> 上架</label></div>';
        $body .= '<button class="btn btn-primary" type="submit" style="margin-top:12px">保存</button> ';
        $body .= '<a class="btn" href="' . h($adminBase) . '/products">取消</a>';
        $body .= '</form></div>';
    }

    $body .= '<div class="card"><h2 style="margin-top:0">新增商品</h2>';
    $body .= '<form method="post">';
    $body .= '<input type="hidden" name="action" value="create">';
    $body .= '<div class="row"><div><label>名称</label><input name="name" required></div>';
    $body .= '<div><label>价格（LDC）</label><input name="price" placeholder="10.00" required></div></div>';
    $body .= '<div style="margin-top:10px"><label>描述</label><textarea name="description" placeholder="可选"></textarea></div>';
    $body .= '<div class="row" style="margin-top:10px"><div><label>发货模式</label><select name="delivery_mode"><option value="pool_unique">库存池（顺序发货，不重复）</option><option value="fixed_repeat">固定码（重复发货）</option></select></div>';
    $body .= '<div><label>固定码（仅固定码模式）</label><input name="fixed_cdk" placeholder="可留空，留空则前台显示无库存"></div></div>';
    $body .= '<div style="margin-top:10px"><label><input type="checkbox" name="active" checked> 上架</label></div>';
    $body .= '<button class="btn btn-primary" type="submit" style="margin-top:12px">创建</button>';
    $body .= '</form></div>';

    $body .= '<div class="card"><h2 style="margin-top:0">商品列表</h2>';
    $body .= '<table class="table"><thead><tr><th>ID</th><th>名称</th><th>价格</th><th>状态</th><th>模式</th><th>库存提示</th><th>操作</th></tr></thead><tbody>';
    foreach ($products as $p) {
        $stock = product_stock($db, $p);
        $stockText = $stock['type'] === 'infinite' ? (($stock['available'] === null) ? '∞' : '0') : (string)(int)$stock['available'];
        $body .= '<tr>';
        $body .= '<td>' . (int)$p['id'] . '</td>';
        $body .= '<td>' . h((string)$p['name']) . '</td>';
        $body .= '<td>LDC ' . h(cents_to_money((int)$p['price_cents'])) . '</td>';
        $body .= '<td>' . ((int)$p['active'] === 1 ? '<span class="badge">上架</span>' : '<span class="badge">下架</span>') . '</td>';
        $body .= '<td>' . h((string)$p['delivery_mode']) . '</td>';
        $body .= '<td>' . h($stockText) . '</td>';
        $body .= '<td>';
        $body .= '<a class="btn" href="' . h($adminBase) . '/products?edit_id=' . (int)$p['id'] . '">编辑</a> ';
        $body .= '<form method="post" action="' . h($adminBase) . '/products" style="display:inline">';
        $body .= '<input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="' . (int)$p['id'] . '">';
        $body .= '<button class="btn" type="submit">' . ((int)$p['active'] === 1 ? '下架' : '上架') . '</button>';
        $body .= '</form>';
        $body .= '</td>';
        $body .= '</tr>';
    }
    $body .= '</tbody></table></div>';

    admin_page_layout('商品管理', $body);
}

function admin_page_inventory(PDO $db, string $adminBase, string $method): void
{
    $flashOk = flash_pop('admin_ok');
    $flashErr = flash_pop('admin_err');

    $products = $db->query('SELECT * FROM products ORDER BY id DESC')->fetchAll() ?: [];
    $productId = (int)($_GET['product_id'] ?? 0);
    if ($productId <= 0 && $products) {
        $productId = (int)$products[0]['id'];
    }

    $selected = null;
    foreach ($products as $p) {
        if ((int)$p['id'] === $productId) {
            $selected = $p;
            break;
        }
    }

    if ($method === 'POST') {
        $productId = (int)($_POST['product_id'] ?? 0);
        $stmt = $db->prepare('SELECT * FROM products WHERE id=:id LIMIT 1');
        $stmt->execute([':id' => $productId]);
        $selected = $stmt->fetch();
        if (!$selected) {
            flash_set('admin_err', '商品不存在');
            redirect($adminBase . '/inventory');
        }

        if ((string)$selected['delivery_mode'] === 'pool_unique') {
            $raw = (string)($_POST['cdks'] ?? '');
            $lines = preg_split('/\\R/u', $raw) ?: [];
            $cdks = [];
            foreach ($lines as $line) {
                $cdk = trim((string)$line);
                if ($cdk !== '') {
                    $cdks[] = $cdk;
                }
            }
            if ($cdks) {
                $now = now_iso();
                $inserted = 0;
                $duplicates = 0;
                $stmt = $db->prepare('INSERT INTO product_cdks (product_id, cdk, status, created_at) VALUES (:pid,:cdk,:st,:t)');
                foreach ($cdks as $cdk) {
                    try {
                        $stmt->execute([':pid' => $productId, ':cdk' => $cdk, ':st' => 'available', ':t' => $now]);
                        $inserted++;
                    } catch (Throwable $e) {
                        $duplicates++;
                    }
                }
                flash_set('admin_ok', "导入完成：新增 {$inserted}，重复/跳过 {$duplicates}");
            } else {
                flash_set('admin_err', '未检测到 CDK');
            }
        } else {
            flash_set('admin_err', '该商品不是库存池模式，无法导入库存');
        }
        redirect($adminBase . '/inventory?product_id=' . urlencode((string)$productId));
    }

    $body = '<div class="topbar"><div><h1 style="margin:0">库存管理</h1><div class="muted">库存池模式支持导入与数量提示</div></div>';
    $body .= '<div><a class="btn" href="' . h($adminBase) . '/">返回后台</a></div></div>';

    if ($flashOk !== '') {
        $body .= '<div class="card"><div class="success">' . h($flashOk) . '</div></div>';
    }
    if ($flashErr !== '') {
        $body .= '<div class="card"><div class="danger">' . h($flashErr) . '</div></div>';
    }

    if (!$products) {
        admin_page_layout('库存管理', $body . '<div class="card">暂无商品</div>');
        return;
    }

    $body .= '<div class="card"><form method="get" action="' . h($adminBase) . '/inventory">';
    $body .= '<label>选择商品</label><select name="product_id">';
    foreach ($products as $p) {
        $sel = ((int)$p['id'] === $productId) ? 'selected' : '';
        $body .= '<option value="' . (int)$p['id'] . '" ' . $sel . '>' . h((string)$p['name']) . '</option>';
    }
    $body .= '</select><button class="btn" type="submit" style="margin-top:10px">切换</button></form></div>';

    $stock = product_stock($db, $selected ?: []);
    $body .= '<div class="card">';
    $body .= '<div>当前商品：<strong>' . h((string)($selected['name'] ?? '')) . '</strong></div>';
    $body .= '<div class="muted">模式：' . h((string)($selected['delivery_mode'] ?? '')) . '</div>';
    if ($stock['type'] === 'count') {
        $stmt = $db->prepare("SELECT COUNT(1) AS c FROM product_cdks WHERE product_id=:pid AND status='assigned'");
        $stmt->execute([':pid' => $productId]);
        $assigned = $stmt->fetch();
        $body .= '<div>可用库存：<strong>' . (int)$stock['available'] . '</strong>，已发：<strong>' . (int)($assigned['c'] ?? 0) . '</strong></div>';
    } elseif ($stock['type'] === 'infinite') {
        $body .= '<div>库存提示：<strong>' . (($stock['available'] === null) ? '∞（固定码）' : '0（未配置固定码）') . '</strong></div>';
    }
    $body .= '</div>';

    if ($selected && (string)$selected['delivery_mode'] === 'pool_unique') {
        $body .= '<div class="card"><h2 style="margin-top:0">导入 CDK</h2>';
        $body .= '<form method="post">';
        $body .= '<input type="hidden" name="product_id" value="' . (int)$productId . '">';
        $body .= '<label>一行一个 CDK</label><textarea name="cdks" placeholder="CODE-AAA\\nCODE-BBB"></textarea>';
        $body .= '<button class="btn btn-primary" type="submit" style="margin-top:12px">导入</button>';
        $body .= '</form></div>';
    } else {
        $body .= '<div class="card"><div class="muted">固定码模式请到“商品管理”中直接修改固定码。</div></div>';
    }

    admin_page_layout('库存管理', $body);
}

function admin_page_orders(PDO $db, string $adminBase): void
{
    $orders = $db->query(
        'SELECT o.order_no, o.status, o.amount_cents, o.created_at, o.pay_time, u.sub AS user_sub, p.name AS product_name
         FROM orders o
         JOIN users u ON u.id=o.user_id
         JOIN products p ON p.id=o.product_id
         ORDER BY o.id DESC
         LIMIT 100'
    )->fetchAll() ?: [];

    $body = '<div class="topbar"><div><h1 style="margin:0">订单列表</h1><div class="muted">最近 100 条</div></div>';
    $body .= '<div><a class="btn" href="' . h($adminBase) . '/">返回后台</a></div></div>';

    $body .= '<div class="card"><table class="table"><thead><tr><th>订单号</th><th>商品</th><th>金额</th><th>状态</th><th>用户</th><th>创建</th><th>支付</th></tr></thead><tbody>';
    foreach ($orders as $o) {
        $body .= '<tr>';
        $body .= '<td><code>' . h((string)$o['order_no']) . '</code></td>';
        $body .= '<td>' . h((string)$o['product_name']) . '</td>';
        $body .= '<td>LDC ' . h(cents_to_money((int)$o['amount_cents'])) . '</td>';
        $body .= '<td>' . h((string)$o['status']) . '</td>';
        $body .= '<td class="muted">' . h((string)$o['user_sub']) . '</td>';
        $body .= '<td class="muted">' . h((string)$o['created_at']) . '</td>';
        $body .= '<td class="muted">' . h((string)($o['pay_time'] ?? '')) . '</td>';
        $body .= '</tr>';
    }
    $body .= '</tbody></table></div>';

    admin_page_layout('订单列表', $body);
}
