<?php
/**
 * 短信验证码接口
 * POST /api/sms/send   { mobile, scene: login|bind }
 * POST /api/sms/login  { mobile, code }
 * POST /api/sms/bind   { mobile, code } 需登录
 */
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/sms.php';

/** POST /api/sms/send */
function smsSend(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $mobile = (string)param('mobile', param('phone', ''));
    $scene  = (string)param('scene', param('purpose', 'login'));
    if (!in_array($scene, ['login', 'bind'], true)) {
        fail(46001, '不支持的验证码用途', 400);
    }
    $userId = (int)($_SESSION['user_id'] ?? 0);
    try {
        $r = smsSendCode($mobile, $scene, $userId);
    } catch (RuntimeException $e) {
        fail(46002, $e->getMessage(), 400);
    }
    ok(['sent' => true, 'cooldown' => $r['cooldown'], 'expires_in' => $r['expires_in']]);
}

/** POST /api/sms/login */
function smsLogin(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $mobile = smsNormalizePhone((string)param('mobile', param('phone', '')));
    $code   = trim((string)param('code', ''));
    if (!smsValidPhone($mobile)) fail(46003, '请输入正确的手机号', 400);
    if (!rateLimit('sms_login_ip:' . clientIp(), 30, 600)) {
        fail(46004, '验证尝试过于频繁，请稍后再试', 429);
    }
    if (!smsVerifyCode($mobile, 'login', $code)) {
        fail(46005, '验证码错误或已过期', 400);
    }
    $st = db()->prepare('SELECT * FROM users WHERE phone = ? LIMIT 1');
    $st->execute([$mobile]);
    $user = $st->fetch();
    if (!$user) fail(46006, '该手机号未绑定账号', 400);
    if ((int)$user['status'] !== 1) fail(41006, '账号已被禁用', 403);

    session_regenerate_id(true);
    $_SESSION['user_id']  = (int)$user['id'];
    $_SESSION['nickname'] = $user['nickname'];
    ok([
        'id'       => $user['uid'],
        'nickname' => $user['nickname'],
        'avatar'   => $user['avatar'],
        'phone'    => $user['phone'],
    ]);
}

/** POST /api/sms/bind */
function smsBind(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) fail(41007, '未登录', 401);
    $st = db()->prepare('SELECT phone FROM users WHERE id = ? LIMIT 1');
    $st->execute([$userId]);
    if (trim((string)$st->fetchColumn()) !== '') {
        fail(46009, '已绑定手机号，不能重复绑定', 400);
    }
    $mobile = smsNormalizePhone((string)param('mobile', param('phone', '')));
    $code   = trim((string)param('code', ''));
    if (!smsValidPhone($mobile)) fail(46003, '请输入正确的手机号', 400);
    if (!smsVerifyCode($mobile, 'bind', $code)) {
        fail(46005, '验证码错误或已过期', 400);
    }

    $st = db()->prepare('SELECT id FROM users WHERE phone = ? AND id != ? LIMIT 1');
    $st->execute([$mobile, $userId]);
    if ($st->fetch()) fail(46008, '该手机号已绑定其他账号', 409);

    try {
        db()->prepare('UPDATE users SET phone = ?, phone_verified_at = NOW() WHERE id = ?')
            ->execute([$mobile, $userId]);
    } catch (Throwable $e) {
        fail(46008, '该手机号已绑定其他账号', 409);
    }
    ok(['success' => true, 'phone' => $mobile]);
}

/** POST /api/sms/unbind */
function smsUnbind(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $userId = (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) fail(41007, '未登录', 401);
    db()->prepare('UPDATE users SET phone = NULL, phone_verified_at = NULL WHERE id = ?')
        ->execute([$userId]);
    ok(['success' => true]);
}
