<?php

declare(strict_types=1);

function epay_create_sign(array $params, string $secret): string
{
    $params = array_filter($params, static function ($value) {
        return $value !== '' && $value !== null;
    });
    unset($params['sign'], $params['sign_type']);
    ksort($params);

    $pairs = [];
    foreach ($params as $k => $v) {
        $pairs[] = $k . '=' . $v;
    }
    $string = implode('&', $pairs) . $secret;
    return md5($string);
}

function epay_verify_sign(array $params, string $secret, string $sign): bool
{
    return epay_create_sign($params, $secret) === $sign;
}

function epay_pay_params(string $orderNo, string $name, int $amountCents): array
{
    $config = app_config();
    $epay = $config['epay'];

    $params = [
        'pid' => (string)$epay['pid'],
        'type' => 'epay',
        'out_trade_no' => $orderNo,
        'name' => $name,
        'money' => cents_to_money($amountCents),
    ];

    $params['sign'] = epay_create_sign($params, (string)$epay['key']);
    $params['sign_type'] = 'MD5';

    return $params;
}

function epay_pay_url(): string
{
    $config = app_config();
    $gateway = rtrim((string)$config['epay']['gateway'], '/');
    return $gateway . '/pay/submit.php';
}

function epay_query_order(string $orderNo): ?array
{
    $config = app_config();
    $gateway = rtrim((string)$config['epay']['gateway'], '/');
    $url = $gateway . '/api.php?' . http_build_query([
        'act' => 'order',
        'pid' => (string)$config['epay']['pid'],
        'key' => (string)$config['epay']['key'],
        'out_trade_no' => $orderNo,
    ]);

    $res = http_get($url, [], 15);
    if ((int)$res['code'] !== 200) {
        return null;
    }
    $json = json_decode((string)$res['body'], true);
    if (!is_array($json)) {
        return null;
    }
    return $json;
}

