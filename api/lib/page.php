<?php
/**
 * 公共布局库：页面头部/顶栏/侧边栏/登录态
 * 所有 PHP 页面共用，服务端渲染
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/features.php';

/** 当前登录用户（session），未登录返回 null */
function currentUser(): ?array
{
    session_start();
    $userId = $_SESSION['user_id'] ?? null;
    if (!$userId) return null;

    $st = db()->prepare('SELECT id, uid, nickname, avatar, email, phone, phone_verified_at, role, github_id, created_at FROM users WHERE id = ? AND status = 1 LIMIT 1');
    $st->execute([(int)$userId]);
    $u = $st->fetch();
    return $u ?: null;
}

/** 确保会话里存在 CSRF token（GET 时生成） */
function csrfToken(): string
{
    session_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** 表单/异步请求隐藏字段（供服务端输出） */
function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES) . '">';
}

/**
 * CSRF 防护：写操作（POST/PUT/DELETE）必须携带与 session 匹配的 csrf_token。
 * 来源：表单 $ _POST['csrf_token'] 或请求头 X-CSRF-Token。
 * 不匹配直接 403，阻断跨站请求伪造（SameSite=Lax 不挡同站 XSS 与子域）。
 */
function csrfGuard(): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH'], true)) return;
    session_start();
    $sent = (string)($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $mine = (string)($_SESSION['csrf_token'] ?? '');
    if ($mine === '' || $sent === '' || !hash_equals($mine, $sent)) {
        if (function_exists('securityLog')) securityLog('csrf.blocked', ['path' => $_SERVER['REQUEST_URI'] ?? '']);
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'CSRF 校验失败，请刷新页面后重试';
        exit;
    }
}

/** 必须登录，未登录跳登录页 */
function requireLoginPage(): array
{
    csrfGuard();
    $u = currentUser();
    if (!$u) {
        header('Location: /login.php?next=' . urlencode($_SERVER['REQUEST_URI']));
        exit;
    }
    return $u;
}

/** 必须管理员，未登录跳登录，非管理员 403 */
function requireAdminPage(): array
{
    csrfGuard();
    $u = currentUser();
    if (!$u) {
        header('Location: /login.php?next=' . urlencode($_SERVER['REQUEST_URI']));
        exit;
    }
    if (($u['role'] ?? 'user') !== 'admin') {
        http_response_code(403);
        pageHead('无权限');
        echo '<div style="min-height:100vh;display:flex;align-items:center;justify-content:center;flex-direction:column;gap:12px;">';
        echo '<mdui-icon name="block--outlined" style="font-size:48px;opacity:.4;"></mdui-icon>';
        echo '<div style="font-size:18px;font-weight:700;">403 无权限</div>';
        echo '<div style="opacity:.6;font-size:13px;">此页面仅管理员可访问</div>';
        echo '<mdui-button variant="tonal" onclick="location.href=\'/user/index.php\'">返回控制台</mdui-button>';
        echo '</div>';
        pageFoot();
        exit;
    }
    return $u;
}

/** 后台侧边栏（$active: dashboard/users/apps/auths/tokens/cards/merchants/settings/features） */
function adminSidebar(string $active): void
{
    $items = [
        'dashboard' => ['仪表盘', 'dashboard--outlined', 'index.php'],
        'users'     => ['用户管理', 'people--outlined', 'users.php'],
        'apps'      => ['应用管理', 'apps--outlined', 'apps.php'],
        'auths'     => ['授权管理', 'verified_user--outlined', 'auths.php'],
        'tokens'    => ['令牌管理', 'vpn_key--outlined', 'tokens.php'],
        'cards'     => ['充值卡密', 'card_membership--outlined', 'cards.php'],
        'merchants' => ['商户管理', 'storefront--outlined', 'merchants.php'],
        'settings'  => ['系统设置', 'settings--outlined', 'settings.php'],
        'features'  => ['功能开关', 'tune--outlined', 'features.php'],
    ];
    echo '<div class="sidebar">';
    foreach ($items as $k => [$label, $icon, $href]) {
        $on = $k === $active ? ' on' : '';
        echo '<div class="nav-item' . $on . '" onclick="location.href=\'/admin/' . $href . '\'"><mdui-icon class="ic" name="' . $icon . '"></mdui-icon>' . $label . '</div>';
    }
    echo '<div class="nav-item" style="margin-top:auto;" onclick="location.href=\'/user/index.php\'"><mdui-icon class="ic" name="arrow_back--outlined"></mdui-icon>返回控制台</div>';
    echo '</div>';
}

/** 页面头部 */
function pageHead(string $title, string $extraCss = ''): void
{
    if (function_exists('securityHeaders')) securityHeaders();
    $theme = $_COOKIE['auth_theme'] ?? 'auto';
    // CSRF：GET 时确保 token 存在，并注入 meta，脚本自动写入所有表单与 fetch 请求
    $csrf = csrfToken();
    $cls = $theme === 'light' ? 'mdui-theme-light' : ($theme === 'dark' ? 'mdui-theme-dark' : 'mdui-theme-auto');
    echo '<!DOCTYPE html>
<html lang="zh-CN" class="' . $cls . '">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, shrink-to-fit=no"/>
<meta name="renderer" content="webkit"/>
<meta name="description" content="Auth Center 统一身份认证：一个账号通行所有应用，支持 OAuth 2.0 与 OpenID Connect。">
<link rel="icon" type="image/svg+xml" href="/favicon.svg">
<link rel="stylesheet" href="/lib/mdui.css?v=' . (filemtime(__DIR__ . '/../../lib/mdui.css') ?: 1) . '">
<link rel="stylesheet" href="/lib/material-icons.css?v=' . (filemtime(__DIR__ . '/../../lib/material-icons.css') ?: 1) . '">
<link rel="stylesheet" href="/css/common.css?v=' . (filemtime(__DIR__ . '/../../css/common.css') ?: 1) . '">';
    if ($extraCss) echo $extraCss;
    echo '<title>' . htmlspecialchars($title) . ' · Auth Center</title>
<meta name="csrf-token" content="' . htmlspecialchars($csrf, ENT_QUOTES) . '">
<link rel="stylesheet" href="/lib/toast.css?v=' . (filemtime(__DIR__ . '/../../lib/toast.css') ?: 1) . '">
<script src="/lib/theme.js?v=' . (filemtime(__DIR__ . '/../../lib/theme.js') ?: 1) . '"></script>
<script src="/lib/toast.js?v=' . (filemtime(__DIR__ . '/../../lib/toast.js') ?: 1) . '"></script>
<script src="/lib/csrf.js?v=' . (filemtime(__DIR__ . '/../../lib/csrf.js') ?: 1) . '"></script>
</head>
<body>';
}

/** 页面尾部 */
function pageFoot(string $extraJs = ''): void
{
    echo '<script src="/lib/mdui.global.js?v=' . (filemtime(__DIR__ . '/../../lib/mdui.global.js') ?: 1) . '"></script>';
    if ($extraJs) echo $extraJs;
    echo <<<'HTML'
<script>
(function () {
  function alertsAsToast() {
    if (!window.toast) return;
    var nodes = document.querySelectorAll('mdui-alert');
    for (var i = 0; i < nodes.length; i++) {
      var el = nodes[i];
      var text = (el.textContent || '').trim().replace(/^[✅❌]\s*/, '');
      if (!text) { el.remove(); continue; }
      var sev = (el.getAttribute('severity') || 'info').toLowerCase();
      var fn = toast[sev] || toast.info;
      var title = sev === 'error' ? '操作失败' : (sev === 'success' ? '操作成功' : (sev === 'warning' ? '请注意' : '提示'));
      fn(title, text, 4500);
      el.remove();
    }
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', alertsAsToast);
  else alertsAsToast();
})();
</script>
HTML;
    echo '</body></html>';
}

/** 顶部导航栏（登录用户可选） */
function pageNav(?array $user): void
{
    echo '<div class="nav">
  <div class="brand-mini" onclick="location.href=\'/index.php\'"><div class="dot">A</div>Auth Center</div>
  <div class="me">';
    if ($user) {
        echo '<span style="font-size:13px; opacity:.7;">' . htmlspecialchars($user['nickname']) . '</span>';
        if ($user['avatar']) {
            echo '<mdui-avatar style="--mdui-avatar-size:34px;"><img src="' . htmlspecialchars($user['avatar']) . '" alt="" style="width:100%;height:100%;object-fit:cover;border-radius:50%;"></mdui-avatar>';
        } else {
            echo '<mdui-avatar style="--mdui-avatar-size:34px;"><img src="/avatar.php?n=' . rawurlencode($user['nickname']) . '&s=' . rawurlencode($user['uid']) . '&size=68" alt="" style="width:100%;height:100%;object-fit:cover;border-radius:50%;"></mdui-avatar>';
        }
    }
    echo '</div>
</div>';
}

/** 常规用户侧边栏（$active: index/auth/profile） */
function pageSidebar(string $active): void
{
    $items = [
        'index'    => ['总览', 'dashboard--outlined', 'index.php'],
        'auth'     => ['授权管理', 'verified_user--outlined', 'auth.php'],
    ];
    if (featureEnabled('billing'))   $items['wallet']   = ['我的余额', 'account_balance_wallet--outlined', 'wallet.php'];
    if (featureEnabled('points'))    $items['points']   = ['我的积分', 'stars--outlined', 'points.php'];
    if (featureEnabled('image_host')) $items['images']  = ['我的图床', 'image--outlined', 'image.php'];
    if (featureEnabled('third_party_login')) $items['bindings'] = ['绑定渠道', 'link--outlined', 'bindings.php'];
    $items['profile'] = ['个人设置', 'person--outlined', 'profile.php'];
    echo '<div class="sidebar">';
    foreach ($items as $k => [$label, $icon, $href]) {
        $on = $k === $active ? ' on' : '';
        echo '<div class="nav-item' . $on . '" onclick="location.href=\'/user/' . $href . '\'"><mdui-icon class="ic" name="' . $icon . '"></mdui-icon>' . $label . '</div>';
    }
    echo '<div class="nav-item" style="margin-top:auto;" onclick="location.href=\'/developer/index.php\'"><mdui-icon class="ic" name="code--outlined"></mdui-icon>开发者控制台</div>';
    echo '</div>';
}

/** 内容区开/关 */
function contentOpen(string $title, string $sub = ''): void
{
    echo '<div class="content"><div class="page-title">' . htmlspecialchars($title) . '</div>';
    if ($sub) echo '<div class="page-sub">' . htmlspecialchars($sub) . '</div>';
}

function contentClose(): void
{
    echo '</div>';
}

/** 应用状态徽章 */
function appStatusBadge(int $status): string
{
    $map = [1 => ['开发中', 'primary'], 2 => ['已上线', 'tertiary'], 3 => ['已吊销', 'error']];
    [$text, $color] = $map[$status] ?? ['未知', 'primary'];
    return '<mdui-badge color="' . $color . '">' . $text . '</mdui-badge>';
}


/** 开发者控制台侧边栏（$active: devindex/devapps/devauths/devkeys/devbal） */
function devSidebar(string $active, ?array $user = null): void
{
    if ($user === null) $user = currentUser();
    $items = [
        'devindex' => ['开发总览', 'dashboard--outlined', 'index.php'],
        'devapps'  => ['我的应用', 'apps--outlined', 'apps.php'],
        'devauths' => ['收到的授权', 'verified_user--outlined', 'auths.php'],
        'devkeys'  => ['API 密钥', 'key--outlined', 'keys.php'],
    ];
    // 应用余额来自易支付收款，仅管理员账号创建的应用拥有该模块
    if (featureEnabled('billing') && isAdminUser($user)) {
        $items['devbal'] = ['应用余额', 'savings--outlined', 'app-balance.php'];
    }
    echo '<div class="sidebar">';
    foreach ($items as $k => [$label, $icon, $href]) {
        $on = $k === $active ? ' on' : '';
        echo '<div class="nav-item' . $on . '" onclick="location.href=\'/developer/' . $href . '\'"><mdui-icon class="ic" name="' . $icon . '"></mdui-icon>' . $label . '</div>';
    }
    echo '<div class="nav-item" style="margin-top:auto;" onclick="location.href=\'/user/index.php\'"><mdui-icon class="ic" name="person--outlined"></mdui-icon>用户控制台</div>';
    echo '</div>';
}
