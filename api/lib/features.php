<?php
/**
 * 非核心功能开关
 * ------------------------------------------------------------
 * 功能状态存 settings 表，键名 feature_<key>，值为 1/0；缺省视为开启。
 * 关闭后的约定：用户端不出现任何入口/文案/脚本，相关页面与 API 直接 404，
 * 与「这个功能从未存在」一致。核心认证流程（登录、注册、OAuth、应用与密钥）
 * 不在此处控制，始终可用。
 */
require_once __DIR__ . '/helpers.php';

/**
 * 可开关功能定义
 * label/desc 用于后台；requires 为依赖的功能 key。
 */
function featureDefs(): array
{
    return [
        'third_party_login' => [
            'label'    => '第三方登录与绑定',
            'desc'     => '登录页的 GitHub / Microsoft / QQ / 微信 / Gitee 入口、绑定渠道页及相关 OAuth 接口。',
            'icon'     => 'link--outlined',
            'requires' => [],
        ],
        'points' => [
            'label'    => '积分',
            'desc'     => '积分总览、积分明细、积分流水接口及积分相关入口。',
            'icon'     => 'stars--outlined',
            'requires' => [],
        ],
        'checkin' => [
            'label'    => '每日签到',
            'desc'     => '用户总览与积分页的签到卡片、签到接口；依赖「积分」功能。',
            'icon'     => 'event_available--outlined',
            'requires' => ['points'],
        ],
        'billing' => [
            'label'    => '余额与支付',
            'desc'     => '我的余额、充值、卡密、统一收银台与应用余额。易支付收款商户仅管理员账号创建的应用可用；普通用户应用完全隐藏该模块。',
            'icon'     => 'account_balance_wallet--outlined',
            'requires' => [],
        ],
        'image_host' => [
            'label'    => '图床与图片上传',
            'desc'     => '我的图床、图床接口、image 权限范围，以及头像/应用图标的图床上传入口；支付功能关闭时全部过期档位免费。',
            'icon'     => 'image--outlined',
            'requires' => [],
        ],
        'notify' => [
            'label'    => '通知推送',
            'desc'     => '应用向用户发送邮件通知的接口与 notify 权限范围。',
            'icon'     => 'notifications--outlined',
            'requires' => [],
        ],
        'moderation' => [
            'label'    => '内容审核',
            'desc'     => '公开的文本内容审核接口。',
            'icon'     => 'report--outlined',
            'requires' => [],
        ],
        'sms' => [
            'label'    => '短信验证码',
            'desc'     => '手机号绑定与短信验证码登录；需要先在系统设置填写短信宝用户名和密钥。',
            'icon'     => 'send--outlined',
            'requires' => [],
        ],
    ];
}

/** settings 表中的完整键名 */
function featureKey(string $key): string
{
    return 'feature_' . $key;
}

/** 只看显式存储值（不计算依赖） */
function featureStoredEnabled(string $key): bool
{
    return (string)cfg(featureKey($key), '1') === '1';
}

/** 账号是否为管理员（管理员专属模块：易支付收款等） */
function isAdminUser(?array $user): bool
{
    return is_array($user) && (($user['role'] ?? 'user') === 'admin');
}

/** 功能是否生效：自身开启且所有依赖均生效 */
function featureEnabled(string $key): bool
{
    $defs = featureDefs();
    if (!isset($defs[$key])) return false;
    if (!featureStoredEnabled($key)) return false;
    foreach (($defs[$key]['requires'] ?? []) as $dep) {
        if (!featureEnabled($dep)) return false;
    }
    return true;
}

/**
 * 保存开关（仅接受 featureDefs 里的 key）
 * @param array<string,mixed> $input 例如 ['points' => '1', 'checkin' => '']
 */
function featureSave(array $input): void
{
    $defs = featureDefs();
    $enabled = [];
    foreach ($defs as $key => $def) {
        $enabled[$key] = !empty($input[$key]);
    }
    // 依赖未开启时，强制关闭依赖方
    foreach ($defs as $key => $def) {
        foreach (($def['requires'] ?? []) as $dep) {
            if (empty($enabled[$dep])) {
                $enabled[$key] = false;
                break;
            }
        }
    }

    $st = db()->prepare('REPLACE INTO settings (skey, svalue) VALUES (?,?)');
    foreach ($enabled as $key => $on) {
        $st->execute([featureKey($key), $on ? '1' : '0']);
    }
    // 配置可能缓存在 Redis（ac:cfg:<ver>）；后台页通常未加载 redis.php，
    // 先确保函数可用，cfgClear() 才能递增版本号让所有请求立即失效缓存。
    if (!function_exists('redis') || !function_exists('rk')) {
        require_once __DIR__ . '/redis.php';
    }
    cfgClear();
}

/** 通用 404 页面：不包含任何被关闭功能的名称或线索 */
function featureNotFoundPage(): void
{
    if (function_exists('securityHeaders')) securityHeaders();
    if (!headers_sent()) {
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');
    }
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>404 Not Found</title><style>'
       . 'body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0b0b0f;color:#e8e4ee;font-family:system-ui,-apple-system,"Segoe UI",sans-serif}'
       . '.box{text-align:center;padding:24px}.box h1{font-size:56px;margin:0;line-height:1;letter-spacing:.04em}'
       . '.box p{color:#8a8595;font-size:14px;margin:14px 0 20px}'
       . '.box a{color:#ffa726;text-decoration:none;font-size:13px}'
       . '</style></head><body><div class="box"><h1>404</h1><p>页面不存在</p><a href="/">返回首页</a></div></body></html>';
    exit;
}

/** 页面级守卫：功能关闭时直接返回通用 404 */
function featureRequirePage(string $key): void
{
    if (!featureEnabled($key)) {
        featureNotFoundPage();
    }
}

/**
 * API 路由守卫：功能关闭时返回与「路由不存在」完全一致的 404 响应。
 * 仅负责判断并终止请求；成功时返回 null。
 */
function featureApiGuard(string $controller, string $action): void
{
    $missingController = static function () use ($controller, $action): void {
        fail(40000, '接口不存在: /' . $controller . ($action !== '' ? '/' . $action : ''), 404);
    };

    switch ($controller) {
        case 'oauth':
            if (in_array($action, ['github', 'gitee', 'rainbow', 'microsoft'], true) && !featureEnabled('third_party_login')) {
                fail(40000, '未知 OAuth 操作', 404);
            }
            return;

        case 'user':
            if ($action === 'avatar' && !featureEnabled('image_host')) {
                fail(40000, '未知用户操作', 404);
            }
            return;

        case 'apps':
            if (in_array($action, ['icon', 'icon_remove'], true) && !featureEnabled('image_host')) {
                fail(40000, '未知应用操作', 404);
            }
            return;

        case 'balance':
        case 'pay':
        case 'app_balance':
            if (!featureEnabled('billing')) $missingController();
            return;

        case 'points':
            if (!featureEnabled('points')) $missingController();
            return;

        case 'checkin':
            if (!featureEnabled('checkin')) $missingController();
            return;

        case 'notify':
            if (!featureEnabled('notify')) $missingController();
            return;

        case 'moderation':
            if (!featureEnabled('moderation')) $missingController();
            return;

        case 'image':
            if (!featureEnabled('image_host')) $missingController();
            if (in_array($action, ['unlock_prepare', 'unlock_confirm', 'unlock_notify'], true)
                && !featureEnabled('billing')) {
                fail(40000, '未知图床操作', 404);
            }
            return;

        case 'sms':
            if (!featureEnabled('sms')) $missingController();
            return;
    }
}
