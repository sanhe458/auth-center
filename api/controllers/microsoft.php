<?php
/**
 * Microsoft 官方 OAuth / OpenID Connect 登录
 * 流程：跳转 Microsoft 授权 → 回调拿 code → 换 id_token → 读取用户声明 → 登录/绑定
 */
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/redis.php';
require_once __DIR__ . '/../lib/helpers.php';

/** 允许的租户：common / organizations / consumers / 租户 GUID / 域名 */
function microsoftTenant(): string
{
    $tenant = trim((string)cfg('microsoft_tenant', 'common'));
    if ($tenant === '' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]*$/', $tenant)) {
        return 'common';
    }
    return $tenant;
}

/** base64url 解码 JWT 载荷 */
function microsoftDecodeJwtPayload(string $jwt): array
{
    $parts = explode('.', $jwt);
    if (count($parts) < 2) return [];
    $data = strtr($parts[1], '-_', '+/');
    $pad = strlen($data) % 4;
    if ($pad) $data .= str_repeat('=', 4 - $pad);
    $json = base64_decode($data, true);
    $claims = is_string($json) ? json_decode($json, true) : null;
    return is_array($claims) ? $claims : [];
}

/**
 * GET /api/oauth/microsoft 跳转 Microsoft 官方授权页
 */
function microsoftLogin(): void
{
    $clientId = trim((string)cfg('microsoft_client_id', ''));
    if ($clientId === '') {
        fail(45021, 'Microsoft 登录未配置', 500);
    }

    session_start();
    $state = randToken(16);
    $nonce = randToken(16);
    $_SESSION['microsoft_oauth_state'] = $state;
    $_SESSION['microsoft_oauth_nonce'] = $nonce;

    $params = http_build_query([
        'client_id'     => $clientId,
        'response_type' => 'code',
        'redirect_uri'  => APP_BASE . '/api/oauth/microsoft/callback',
        'response_mode' => 'query',
        'scope'         => 'openid profile email',
        'state'         => $state,
        'nonce'         => $nonce,
    ]);
    header('Location: https://login.microsoftonline.com/' . microsoftTenant() . '/oauth2/v2.0/authorize?' . $params);
    exit;
}

/**
 * GET /api/oauth/microsoft/callback Microsoft 回调
 */
function microsoftCallback(): void
{
    session_start();

    // ① state 防 CSRF
    $state = (string)($_GET['state'] ?? '');
    $expectedState = (string)($_SESSION['microsoft_oauth_state'] ?? '');
    if ($state === '' || $expectedState === '' || !hash_equals($expectedState, $state)) {
        fail(45022, 'state 校验失败，请重新尝试', 400);
    }
    unset($_SESSION['microsoft_oauth_state']);

    // ② 用户取消授权
    if (isset($_GET['error'])) {
        header('Location: ' . APP_BASE . '/login.php?error=microsoft_denied');
        exit;
    }

    $code = (string)($_GET['code'] ?? '');
    if ($code === '') {
        header('Location: ' . APP_BASE . '/login.php?error=microsoft_no_code');
        exit;
    }

    // ③ 官方 token 端点用授权码换 id_token
    $ch = curl_init('https://login.microsoftonline.com/' . microsoftTenant() . '/oauth2/v2.0/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'User-Agent: AuthCenter'],
        CURLOPT_POSTFIELDS     => http_build_query([
            'client_id'     => trim((string)cfg('microsoft_client_id', '')),
            'client_secret' => (string)cfg('microsoft_client_secret', ''),
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => APP_BASE . '/api/oauth/microsoft/callback',
            'scope'         => 'openid profile email',
        ]),
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);
    $tok = json_decode((string)$resp, true);
    if (empty($tok['id_token'])) {
        error_log('[microsoft-cb] token exchange failed: '
            . (string)($tok['error'] ?? 'no_id_token') . ' '
            . substr((string)($tok['error_description'] ?? ''), 0, 300));
        header('Location: ' . APP_BASE . '/login.php?error=microsoft_token_failed');
        exit;
    }

    // ④ 读取并校验 id_token 声明
    $claims = microsoftDecodeJwtPayload((string)$tok['id_token']);
    $expectedNonce = (string)($_SESSION['microsoft_oauth_nonce'] ?? '');
    unset($_SESSION['microsoft_oauth_nonce']);
    if (!$claims || ($expectedNonce !== '' && !hash_equals($expectedNonce, (string)($claims['nonce'] ?? '')))) {
        header('Location: ' . APP_BASE . '/login.php?error=microsoft_user_failed');
        exit;
    }

    $msId = (string)($claims['oid'] ?? $claims['sub'] ?? '');
    if ($msId === '') {
        header('Location: ' . APP_BASE . '/login.php?error=microsoft_user_failed');
        exit;
    }
    $name = trim((string)($claims['name'] ?? ''));
    if ($name === '') $name = trim((string)($claims['preferred_username'] ?? ''));
    if ($name === '') $name = 'microsoft_' . substr($msId, -4);
    $name = mb_substr($name, 0, 60);
    $email = trim((string)($claims['email'] ?? ($claims['preferred_username'] ?? '')));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
    $avatar = null;

    $db = db();

    // ⑤ 已登录用户 → 直接绑定到当前账号
    if (!empty($_SESSION['user_id'])) {
        $st = $db->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
        $st->execute([(int)$_SESSION['user_id']]);
        if ($st->fetch()) {
            $st = $db->prepare('SELECT user_id FROM social_bindings WHERE provider = ? AND social_uid = ? AND user_id != ? LIMIT 1');
            $st->execute(['microsoft', $msId, (int)$_SESSION['user_id']]);
            if ($st->fetch()) {
                header('Location: ' . APP_BASE . '/user/bindings.php?error=social_used');
                exit;
            }
            $db->prepare('INSERT INTO social_bindings (user_id, provider, social_uid, nickname, avatar) VALUES (?,?,?,?,?)
                          ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), nickname = VALUES(nickname)')
                ->execute([(int)$_SESSION['user_id'], 'microsoft', $msId, $name, $avatar]);
            header('Location: ' . APP_BASE . '/user/bindings.php?msg=bound');
            exit;
        }
    }

    // ⑥ 按 Microsoft 绑定找已有账号
    $st = $db->prepare('SELECT b.user_id, u.status, u.nickname AS uname FROM social_bindings b JOIN users u ON u.id = b.user_id WHERE b.provider = ? AND b.social_uid = ? LIMIT 1');
    $st->execute(['microsoft', $msId]);
    $bind = $st->fetch();
    if ($bind) {
        if ((int)$bind['status'] !== 1) {
            header('Location: ' . APP_BASE . '/login.php?error=account_disabled');
            exit;
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$bind['user_id'];
        $_SESSION['nickname'] = $bind['uname'];
        header('Location: ' . APP_BASE . '/user/index.php');
        exit;
    }

    // ⑦ 同邮箱本地账号自动绑定
    if ($email !== '') {
        $st = $db->prepare('SELECT id, status, nickname FROM users WHERE email = ? LIMIT 1');
        $st->execute([$email]);
        $local = $st->fetch();
        if ($local) {
            $db->prepare('INSERT INTO social_bindings (user_id, provider, social_uid, nickname, avatar) VALUES (?,?,?,?,?)
                          ON DUPLICATE KEY UPDATE nickname = VALUES(nickname)')
                ->execute([(int)$local['id'], 'microsoft', $msId, $name, $avatar]);
            if ((int)$local['status'] !== 1) {
                header('Location: ' . APP_BASE . '/login.php?error=account_disabled');
                exit;
            }
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$local['id'];
            $_SESSION['nickname'] = $local['nickname'];
            header('Location: ' . APP_BASE . '/user/index.php');
            exit;
        }
    }

    // ⑧ 新账号 → 通用绑定页选择绑定已有账号或注册
    $_SESSION['social_pending'] = [
        'provider'   => 'microsoft',
        'social_uid' => $msId,
        'nickname'   => $name,
        'avatar'     => $avatar,
    ];
    header('Location: ' . APP_BASE . '/social-bind.php');
    exit;
}
