<?php

declare(strict_types=1);

function order_deliveries(PDO $db, int $orderId): array
{
    $stmt = $db->prepare('SELECT cdk, created_at FROM deliveries WHERE order_id = :id ORDER BY id ASC');
    $stmt->execute([':id' => $orderId]);
    return $stmt->fetchAll() ?: [];
}

function deliver_order(PDO $db, int $orderId): array
{
    $existing = order_deliveries($db, $orderId);
    if ($existing) {
        return $existing;
    }

    $stmt = $db->prepare(
        'SELECT o.id, o.status, p.id AS product_id, p.delivery_mode, p.fixed_cdk
         FROM orders o
         JOIN products p ON p.id = o.product_id
         WHERE o.id = :id LIMIT 1'
    );
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('订单不存在');
    }
    if (($order['status'] ?? '') === 'delivered') {
        return order_deliveries($db, $orderId);
    }
    if (($order['status'] ?? '') !== 'paid') {
        throw new RuntimeException('订单未支付，不能发货');
    }

    $now = now_iso();

    if (($order['delivery_mode'] ?? '') === 'fixed_repeat') {
        $cdk = trim((string)($order['fixed_cdk'] ?? ''));
        if ($cdk === '') {
            throw new RuntimeException('固定码为空，无法发货');
        }
        $stmt = $db->prepare('INSERT INTO deliveries (order_id, cdk, created_at) VALUES (:oid,:cdk,:t)');
        $stmt->execute([':oid' => $orderId, ':cdk' => $cdk, ':t' => $now]);
        $db->prepare('UPDATE orders SET status=:s, updated_at=:t WHERE id=:id')->execute([
            ':s' => 'delivered',
            ':t' => $now,
            ':id' => $orderId,
        ]);
        return order_deliveries($db, $orderId);
    }

    if (($order['delivery_mode'] ?? '') !== 'pool_unique') {
        throw new RuntimeException('未知发货模式');
    }

    $productId = (int)$order['product_id'];

    $stmt = $db->prepare("SELECT id, cdk FROM product_cdks WHERE product_id = :pid AND status = 'available' ORDER BY id ASC LIMIT 1");
    $stmt->execute([':pid' => $productId]);
    $row = $stmt->fetch();
    if (!$row) {
        throw new RuntimeException('库存不足');
    }

    $cdkId = (int)$row['id'];
    $cdk = (string)$row['cdk'];

    $stmt = $db->prepare("UPDATE product_cdks SET status='assigned', assigned_order_id=:oid, assigned_at=:t WHERE id=:id AND status='available'");
    $stmt->execute([':oid' => $orderId, ':t' => $now, ':id' => $cdkId]);
    if ($stmt->rowCount() !== 1) {
        throw new RuntimeException('库存占用失败，请重试');
    }

    $stmt = $db->prepare('INSERT INTO deliveries (order_id, cdk, created_at) VALUES (:oid,:cdk,:t)');
    $stmt->execute([':oid' => $orderId, ':cdk' => $cdk, ':t' => $now]);

    $db->prepare('UPDATE orders SET status=:s, updated_at=:t WHERE id=:id')->execute([
        ':s' => 'delivered',
        ':t' => $now,
        ':id' => $orderId,
    ]);

    return order_deliveries($db, $orderId);
}

function product_stock(PDO $db, array $product): array
{
    $mode = (string)($product['delivery_mode'] ?? '');
    if ($mode === 'fixed_repeat') {
        $cdk = trim((string)($product['fixed_cdk'] ?? ''));
        return [
            'type' => 'infinite',
            'available' => $cdk === '' ? 0 : null,
        ];
    }

    if ($mode !== 'pool_unique') {
        return ['type' => 'unknown', 'available' => 0];
    }

    $stmt = $db->prepare("SELECT COUNT(1) AS c FROM product_cdks WHERE product_id = :pid AND status = 'available'");
    $stmt->execute([':pid' => (int)$product['id']]);
    $row = $stmt->fetch();
    return ['type' => 'count', 'available' => (int)($row['c'] ?? 0)];
}

