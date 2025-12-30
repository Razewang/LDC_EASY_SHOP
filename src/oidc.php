<?php

declare(strict_types=1);

function oidc_start_login(string $returnTo = '/'): void
{
    $config = app_config();
    $oidc = $config['oidc'];

    if ($returnTo === '' || $returnTo[0] !== '/') {
        $returnTo = '/';
    }

    $state = random_base64url(16);
    $nonce = random_base64url(16);
    $verifier = random_base64url(32);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $_SESSION['oidc'] = [
        'state' => $state,
        'nonce' => $nonce,
        'verifier' => $verifier,
        'created_at' => time(),
    ];
    $_SESSION['return_to'] = $returnTo;

    $params = [
        'response_type' => 'code',
        'client_id' => (string)$oidc['client_id'],
        'redirect_uri' => (string)$oidc['redirect_uri'],
        'scope' => (string)($oidc['scope'] ?? 'openid'),
        'state' => $state,
        'nonce' => $nonce,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ];

    $url = (string)$oidc['authorization_endpoint'] . '?' . http_build_query($params);
    redirect($url);
}

function oidc_handle_callback(): void
{
    $config = app_config();
    $oidc = $config['oidc'];

    $session = $_SESSION['oidc'] ?? null;
    if (!is_array($session)) {
        http_response_code(400);
        echo '登录会话已失效，请重试';
        exit;
    }

    $createdAt = (int)($session['created_at'] ?? 0);
    if ($createdAt <= 0 || (time() - $createdAt) > 600) {
        unset($_SESSION['oidc']);
        http_response_code(400);
        echo '登录会话已过期，请重试';
        exit;
    }

    $code = (string)($_GET['code'] ?? '');
    $state = (string)($_GET['state'] ?? '');
    $error = (string)($_GET['error'] ?? '');

    if ($error !== '') {
        unset($_SESSION['oidc']);
        http_response_code(400);
        echo '登录失败：' . h($error);
        exit;
    }

    if ($code === '' || $state === '' || !hash_equals((string)$session['state'], $state)) {
        unset($_SESSION['oidc']);
        http_response_code(400);
        echo '登录校验失败，请重试';
        exit;
    }

    $tokenRes = http_post_form(
        (string)$oidc['token_endpoint'],
        [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => (string)$oidc['redirect_uri'],
            'code_verifier' => (string)$session['verifier'],
        ],
        [
            'Authorization: Basic ' . base64_encode((string)$oidc['client_id'] . ':' . (string)$oidc['client_secret']),
        ],
        15
    );

    if ((int)$tokenRes['code'] !== 200) {
        unset($_SESSION['oidc']);
        http_response_code(400);
        echo '换取 token 失败（HTTP ' . (int)$tokenRes['code'] . '）';
        exit;
    }

    $tokenJson = json_decode((string)$tokenRes['body'], true);
    if (!is_array($tokenJson)) {
        unset($_SESSION['oidc']);
        http_response_code(400);
        echo '换取 token 失败（响应解析错误）';
        exit;
    }

    $accessToken = (string)($tokenJson['access_token'] ?? '');
    $idToken = (string)($tokenJson['id_token'] ?? '');
    if ($accessToken === '' || $idToken === '') {
        unset($_SESSION['oidc']);
        http_response_code(400);
        echo '换取 token 失败（缺少 access_token 或 id_token）';
        exit;
    }

    $claims = oidc_verify_id_token($idToken, (string)$session['nonce']);

    $userinfo = oidc_fetch_userinfo($accessToken);
    if (!is_array($userinfo)) {
        $userinfo = [];
    }

    $sub = (string)($claims['sub'] ?? $userinfo['sub'] ?? '');
    if ($sub === '') {
        unset($_SESSION['oidc']);
        http_response_code(400);
        echo '登录失败（缺少 sub）';
        exit;
    }

    $db = db();
    $now = now_iso();

    $stmt = $db->prepare('SELECT id FROM users WHERE sub = :sub LIMIT 1');
    $stmt->execute([':sub' => $sub]);
    $row = $stmt->fetch();

    $data = [
        ':sub' => $sub,
        ':username' => (string)($userinfo['username'] ?? $claims['username'] ?? ''),
        ':login' => (string)($userinfo['login'] ?? $claims['login'] ?? ''),
        ':name' => (string)($userinfo['name'] ?? $claims['name'] ?? ''),
        ':email' => (string)($userinfo['email'] ?? $claims['email'] ?? ''),
        ':avatar_url' => (string)($userinfo['avatar_url'] ?? $claims['avatar_url'] ?? ''),
        ':last_login_at' => $now,
    ];

    if ($row && isset($row['id'])) {
        $stmt = $db->prepare(
            'UPDATE users SET username=:username, login=:login, name=:name, email=:email, avatar_url=:avatar_url, last_login_at=:last_login_at WHERE sub=:sub'
        );
        $stmt->execute($data);
        $userId = (int)$row['id'];
    } else {
        $stmt = $db->prepare(
            'INSERT INTO users (sub, username, login, name, email, avatar_url, created_at, last_login_at) VALUES (:sub,:username,:login,:name,:email,:avatar_url,:created_at,:last_login_at)'
        );
        $stmt->execute($data + [':created_at' => $now]);
        $userId = (int)$db->lastInsertId();
    }

    $_SESSION['user_id'] = $userId;
    $_SESSION['user_sub'] = $sub;
    $_SESSION['user_name'] = $data[':name'] !== '' ? $data[':name'] : ($data[':login'] !== '' ? $data[':login'] : $sub);

    unset($_SESSION['oidc']);
    $returnTo = (string)($_SESSION['return_to'] ?? '/');
    unset($_SESSION['return_to']);

    redirect($returnTo !== '' ? $returnTo : '/');
}

function oidc_fetch_userinfo(string $accessToken): ?array
{
    $config = app_config();
    $oidc = $config['oidc'];
    $res = http_get((string)$oidc['userinfo_endpoint'], ['Authorization: Bearer ' . $accessToken], 15);
    if ((int)$res['code'] !== 200) {
        return null;
    }
    $json = json_decode((string)$res['body'], true);
    return is_array($json) ? $json : null;
}

function oidc_verify_id_token(string $jwt, string $expectedNonce): array
{
    $config = app_config();
    $oidc = $config['oidc'];

    [$header, $payload, $signature, $signingInput] = oidc_parse_jwt($jwt);

    if (($header['alg'] ?? '') !== 'RS256') {
        throw new RuntimeException('不支持的 id_token 算法');
    }

    $kid = (string)($header['kid'] ?? '');
    if ($kid === '') {
        throw new RuntimeException('id_token 缺少 kid');
    }

    $jwks = oidc_get_jwks();
    $jwk = null;
    foreach ($jwks['keys'] ?? [] as $k) {
        if (is_array($k) && (string)($k['kid'] ?? '') === $kid) {
            $jwk = $k;
            break;
        }
    }
    if (!is_array($jwk)) {
        throw new RuntimeException('未找到匹配的 JWKS key');
    }

    $pem = oidc_jwk_to_pem($jwk);
    $ok = openssl_verify($signingInput, $signature, $pem, OPENSSL_ALGO_SHA256);
    if ($ok !== 1) {
        throw new RuntimeException('id_token 验签失败');
    }

    $now = time();
    $iss = (string)($payload['iss'] ?? '');
    if ($iss !== (string)$oidc['expected_issuer']) {
        throw new RuntimeException('id_token iss 不匹配');
    }

    $aud = $payload['aud'] ?? null;
    $clientId = (string)$oidc['client_id'];
    $audOk = false;
    if (is_string($aud)) {
        $audOk = hash_equals($aud, $clientId);
    } elseif (is_array($aud)) {
        foreach ($aud as $a) {
            if (is_string($a) && hash_equals($a, $clientId)) {
                $audOk = true;
                break;
            }
        }
    }
    if (!$audOk) {
        throw new RuntimeException('id_token aud 不匹配');
    }

    $exp = (int)($payload['exp'] ?? 0);
    if ($exp <= 0 || $exp < ($now - 30)) {
        throw new RuntimeException('id_token 已过期');
    }

    $nonce = (string)($payload['nonce'] ?? '');
    if ($expectedNonce !== '' && !hash_equals($expectedNonce, $nonce)) {
        throw new RuntimeException('id_token nonce 不匹配');
    }

    return $payload;
}

function oidc_get_jwks(): array
{
    $config = app_config();
    $oidc = $config['oidc'];
    $dir = __DIR__ . '/../data/oidc';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $cacheFile = $dir . '/jwks.json';
    $maxAge = 6 * 3600;

    if (is_file($cacheFile)) {
        $raw = file_get_contents($cacheFile);
        $cached = json_decode((string)$raw, true);
        if (is_array($cached) && isset($cached['_fetched_at'], $cached['keys'])) {
            $age = time() - (int)$cached['_fetched_at'];
            if ($age >= 0 && $age < $maxAge) {
                unset($cached['_fetched_at']);
                return $cached;
            }
        }
    }

    $res = http_get((string)$oidc['jwks_uri'], [], 15);
    if ((int)$res['code'] !== 200) {
        throw new RuntimeException('拉取 JWKS 失败');
    }
    $jwks = json_decode((string)$res['body'], true);
    if (!is_array($jwks) || !isset($jwks['keys']) || !is_array($jwks['keys'])) {
        throw new RuntimeException('JWKS 解析失败');
    }

    $toSave = $jwks;
    $toSave['_fetched_at'] = time();
    file_put_contents($cacheFile, json_encode($toSave, JSON_UNESCAPED_UNICODE));

    return $jwks;
}

function oidc_parse_jwt(string $jwt): array
{
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        throw new RuntimeException('非法 JWT');
    }
    [$h64, $p64, $s64] = $parts;
    $header = json_decode(oidc_b64url_decode($h64), true);
    $payload = json_decode(oidc_b64url_decode($p64), true);
    $sig = oidc_b64url_decode($s64);
    if (!is_array($header) || !is_array($payload)) {
        throw new RuntimeException('JWT 解析失败');
    }
    $signingInput = $h64 . '.' . $p64;
    return [$header, $payload, $sig, $signingInput];
}

function oidc_b64url_decode(string $s): string
{
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) {
        $s .= str_repeat('=', 4 - $pad);
    }
    $out = base64_decode($s, true);
    if ($out === false) {
        throw new RuntimeException('base64url 解码失败');
    }
    return $out;
}

function oidc_jwk_to_pem(array $jwk): string
{
    if (($jwk['kty'] ?? '') !== 'RSA') {
        throw new RuntimeException('不支持的 JWK kty');
    }
    $n = (string)($jwk['n'] ?? '');
    $e = (string)($jwk['e'] ?? '');
    if ($n === '' || $e === '') {
        throw new RuntimeException('JWK 缺少 n/e');
    }

    $modulus = oidc_b64url_decode($n);
    $exponent = oidc_b64url_decode($e);

    $rsaPublicKey = oidc_asn1_sequence(
        oidc_asn1_integer($modulus) .
        oidc_asn1_integer($exponent)
    );

    $algoId = oidc_asn1_sequence(
        oidc_asn1_object_identifier('1.2.840.113549.1.1.1') .
        oidc_asn1_null()
    );

    $spki = oidc_asn1_sequence(
        $algoId .
        oidc_asn1_bit_string($rsaPublicKey)
    );

    $pem = "-----BEGIN PUBLIC KEY-----\n";
    $pem .= chunk_split(base64_encode($spki), 64, "\n");
    $pem .= "-----END PUBLIC KEY-----\n";
    return $pem;
}

function oidc_asn1_length(int $len): string
{
    if ($len < 0x80) {
        return chr($len);
    }
    $bytes = '';
    while ($len > 0) {
        $bytes = chr($len & 0xff) . $bytes;
        $len >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function oidc_asn1_integer(string $bytes): string
{
    if ($bytes === '') {
        $bytes = "\x00";
    }
    if ((ord($bytes[0]) & 0x80) !== 0) {
        $bytes = "\x00" . $bytes;
    }
    return "\x02" . oidc_asn1_length(strlen($bytes)) . $bytes;
}

function oidc_asn1_sequence(string $bytes): string
{
    return "\x30" . oidc_asn1_length(strlen($bytes)) . $bytes;
}

function oidc_asn1_null(): string
{
    return "\x05\x00";
}

function oidc_asn1_bit_string(string $bytes): string
{
    $bytes = "\x00" . $bytes;
    return "\x03" . oidc_asn1_length(strlen($bytes)) . $bytes;
}

function oidc_asn1_object_identifier(string $oid): string
{
    $parts = array_map('intval', explode('.', $oid));
    if (count($parts) < 2) {
        throw new RuntimeException('OID 非法');
    }
    $first = (40 * $parts[0]) + $parts[1];
    $encoded = chr($first);
    for ($i = 2; $i < count($parts); $i++) {
        $encoded .= oidc_asn1_base128($parts[$i]);
    }
    return "\x06" . oidc_asn1_length(strlen($encoded)) . $encoded;
}

function oidc_asn1_base128(int $value): string
{
    if ($value === 0) {
        return "\x00";
    }
    $bytes = '';
    while ($value > 0) {
        $bytes = chr($value & 0x7f) . $bytes;
        $value >>= 7;
    }
    $len = strlen($bytes);
    for ($i = 0; $i < $len - 1; $i++) {
        $bytes[$i] = chr(ord($bytes[$i]) | 0x80);
    }
    return $bytes;
}
