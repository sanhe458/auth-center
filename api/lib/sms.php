<?php
/**
 * 短信宝（smsbao.com）短信验证码
 * 短信内容：【AuthCenter】您的短信验证码是：123456
 * 短信宝会自动把 AuthCenter 签名替换为已备案的合法签名。
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/redis.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/features.php';

const SMS_CODE_TTL = 300;
const SMS_COOLDOWN = 60;
const SMS_MAX_ATTEMPTS = 5;

/** 短信宝是否已配置 */
function smsConfigured(): bool
{
    return trim((string)cfg('smsbao_user', '')) !== ''
        && trim((string)cfg('smsbao_key', '')) !== '';
}

/** 归一化手机号：去空格/连字符，兼容 +86 / 86 前缀 */
function smsNormalizePhone(string $phone): string
{
    $phone = preg_replace('/\D+/', '', trim($phone)) ?? '';
    if (strlen($phone) === 13 && str_starts_with($phone, '86')) {
        $phone = substr($phone, 2);
    }
    return $phone;
}

/** 中国大陆手机号格式 */
function smsValidPhone(string $phone): bool
{
    return (bool)preg_match('/^1[3-9]\d{9}$/', $phone);
}

/** 调用短信宝发送短信，成功返回，失败抛 RuntimeException */
function smsbaoSend(string $mobile, string $content): void
{
    $user = trim((string)cfg('smsbao_user', ''));
    $key  = trim((string)cfg('smsbao_key', ''));
    if ($user === '' || $key === '') {
        throw new RuntimeException('短信服务未配置');
    }

    $url = 'https://api.smsbao.com/sms?' . http_build_query([
        'u' => $user,
        'p' => $key,
        'm' => $mobile,
        'c' => $content,
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['User-Agent: AuthCenter'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $err !== '') {
        throw new RuntimeException('短信服务请求失败');
    }
    $code = trim((string)$resp);
    if ($http === 200 && $code === '0') {
        return;
    }

    $map = [
        '-1' => '参数错误',
        '30' => '短信宝账号或密码错误',
        '40' => '短信宝账号不存在',
        '41' => '短信宝余额不足',
        '42' => '短信宝账号已过期',
        '43' => 'IP 地址受限',
        '50' => '短信内容含有敏感词',
        '51' => '手机号码不正确',
        '52' => '短信内容为空',
    ];
    $reason = $map[$code] ?? ('错误码 ' . ($code !== '' ? $code : (string)$http));
    throw new RuntimeException('短信发送失败：' . $reason);
}

/** 发送验证码。$scene 为 login / bind */
function smsSendCode(string $phone, string $scene, int $userId = 0): array
{
    $phone = smsNormalizePhone($phone);
    if (!smsValidPhone($phone)) {
        throw new RuntimeException('请输入正确的手机号');
    }
    if (!in_array($scene, ['login', 'bind'], true)) {
        throw new RuntimeException('不支持的验证码用途');
    }
    if (!smsConfigured()) {
        throw new RuntimeException('短信服务未配置');
    }

    $st = db()->prepare('SELECT id, status FROM users WHERE phone = ? LIMIT 1');
    $st->execute([$phone]);
    $owner = $st->fetch();

    if ($scene === 'login') {
        if (!$owner) throw new RuntimeException('该手机号未绑定账号');
        if ((int)$owner['status'] !== 1) throw new RuntimeException('账号已被禁用');
    } elseif ($scene === 'bind') {
        if ($userId <= 0) throw new RuntimeException('请先登录');
        $cur = db()->prepare('SELECT phone FROM users WHERE id = ? LIMIT 1');
        $cur->execute([$userId]);
        if (trim((string)$cur->fetchColumn()) !== '') {
            throw new RuntimeException('已绑定手机号，不能重复绑定');
        }
        if ($owner) throw new RuntimeException('该手机号已绑定其他账号');
    }

    if (redis()->exists(rk('sms:cool:' . $phone))) {
        throw new RuntimeException('发送过于频繁，请稍后再试');
    }
    if (!rateLimit('sms_phone:' . $phone, 5, 3600)) {
        throw new RuntimeException('该手机号发送次数过多，请稍后再试');
    }
    if (!rateLimit('sms_ip:' . clientIp(), 20, 3600)) {
        throw new RuntimeException('发送过于频繁，请稍后再试');
    }

    $code = (string)random_int(100000, 999999);
    smsbaoSend($phone, '【AuthCenter】您的短信验证码是：' . $code);

    $pepper = (string)cfg('secret_pepper', '');
    if ($pepper === '') $pepper = 'authcenter-sms';
    redis()->setex(rk('sms:code:' . $scene . ':' . $phone), SMS_CODE_TTL, hash_hmac('sha256', $code, $pepper));
    redis()->del(rk('sms:try:' . $scene . ':' . $phone));
    redis()->setex(rk('sms:cool:' . $phone), SMS_COOLDOWN, '1');

    return ['cooldown' => SMS_COOLDOWN, 'expires_in' => SMS_CODE_TTL];
}

/** 校验验证码，成功后一次性消费 */
function smsVerifyCode(string $phone, string $scene, string $code): bool
{
    $phone = smsNormalizePhone($phone);
    $code  = trim($code);
    if (!smsValidPhone($phone) || !in_array($scene, ['login', 'bind'], true) || !preg_match('/^\d{6}$/', $code)) {
        return false;
    }

    $key = rk('sms:code:' . $scene . ':' . $phone);
    $stored = redis()->get($key);
    if ($stored === false || $stored === '') return false;

    $tryKey = rk('sms:try:' . $scene . ':' . $phone);
    $tries = (int)redis()->incr($tryKey);
    if ($tries === 1) redis()->expire($tryKey, SMS_CODE_TTL);
    if ($tries > SMS_MAX_ATTEMPTS) {
        redis()->del($key);
        redis()->del($tryKey);
        return false;
    }

    $pepper = (string)cfg('secret_pepper', '');
    if ($pepper === '') $pepper = 'authcenter-sms';
    if (!hash_equals((string)$stored, hash_hmac('sha256', $code, $pepper))) {
        return false;
    }

    redis()->del($key);
    redis()->del($tryKey);
    return true;
}
