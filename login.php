<?php
/**
 * 登录页（服务端渲染）
 */
require_once __DIR__ . '/api/lib/db.php';
require_once __DIR__ . '/api/lib/helpers.php';
require_once __DIR__ . '/api/lib/redis.php';
require_once __DIR__ . '/api/lib/page.php';
require_once __DIR__ . '/ajcaptcha/vendor/autoload.php';

// 已登录 → 直接进控制台（next 安全校验，防 open redirect）
$me = currentUser();
$thirdPartyOn = featureEnabled('third_party_login');
$smsOn = featureEnabled('sms')
    && trim((string)cfg('smsbao_user', '')) !== ''
    && trim((string)cfg('smsbao_key', '')) !== '';
if ($me) {
    $next = $_GET['next'] ?? '';
    $safe = false;
    if ($next) {
        if (str_starts_with($next, '/') && !str_starts_with($next, '//')) {
            $safe = true; // 相对路径
        } elseif ($next === APP_BASE || str_starts_with($next, APP_BASE . '/')) {
            $safe = true; // 本站完整 URL（精确前缀，防 .evil.com 绕过）
        }
    }
    header('Location: ' . ($safe ? $next : '/user/index.php'));
    exit;
}

$error = '';
$oldEmail = '';

// POST 登录（限流：每 IP 每分钟 20 次）
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // AJ-Captcha 服务端强校验（防绕过：滑块验证通过才允许登录）
    // 校验通过后 captcha token 立即作废（一次性），防重放
    $capOk = false;
    try {
        captchaVerify();
        $capOk = true;
    } catch (\Throwable $e) {
        $capOk = false;
    }
    if (!$capOk) {
        $error = '请先完成滑块验证';
        $oldEmail = strtolower(trim($_POST['email'] ?? ''));
    } elseif (!rateLimit('login:' . clientIp(), 20, 60)) {
        $error = '尝试过于频繁，请 1 分钟后再试';
        $oldEmail = strtolower(trim($_POST['email'] ?? ''));
    } else {
    $email    = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';
    $oldEmail = $email;

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = '请输入有效的邮箱地址';
    } elseif ($password === '') {
        $error = '请输入密码';
    } else {
        $st = db()->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
        $st->execute([$email]);
        $user = $st->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $error = '邮箱或密码错误';
        } elseif ((int)$user['status'] !== 1) {
            $error = '账号已被禁用';
        } else {
            session_start();
            session_regenerate_id(true);
            $_SESSION['user_id']  = (int)$user['id'];
            $_SESSION['nickname'] = $user['nickname'];

            $next = $_POST['next'] ?? ($_GET['next'] ?? '');
            // 安全校验：仅允许本站相对路径或本站完整 URL，防止开放重定向
            $safe = false;
            if ($next) {
                if (str_starts_with($next, '/') && !str_starts_with($next, '//')) {
                    $safe = true; // 相对路径
                } elseif ($next === APP_BASE || str_starts_with($next, APP_BASE . '/')) {
                    $safe = true; // 本站完整 URL（精确前缀，防 .evil.com 绕过）
                }
            }
            header('Location: ' . ($safe ? $next : '/user/index.php'));
            exit;
        }
    }
    }
}

$next = htmlspecialchars($_GET['next'] ?? ($_POST['next'] ?? ''), ENT_QUOTES);
pageHead('登录', '<link rel="stylesheet" href="/lib/captcha.css?v=' . (filemtime(__DIR__ . '/lib/captcha.css') ?: 1) . '">');
?>
<button class="theme-toggle fixed" onclick="toggleTheme()" title="切换主题"><mdui-icon id="theme-icon" name="dark_mode--outlined"></mdui-icon></button>

<div class="page active" id="page-login">
  <div class="center-wrap">
    <div class="auth-card">
      <div class="brand">
        <div class="logo"><img src="/logo.svg" alt="Auth Center" style="width:100%;height:100%;border-radius:20px;"></div>
        <h1>Auth Center</h1>
        <p>统一身份认证 · 一个账号，通行所有应用</p>
      </div>
      <mdui-card class="auth-card" variant="elevated" style="border-radius:24px;">
        <div style="padding:24px;">
          <?php
          if ($error) {
              echo '<mdui-alert severity="error" icon="error--outlined" style="margin-bottom:14px;">' . htmlspecialchars($error) . '</mdui-alert>';
          }
          $ghErr = $_GET['error'] ?? '';
          $ghMsgMap = ['account_disabled' => '该账号已被禁用'];
          if ($thirdPartyOn) {
              $ghMsgMap += [
                  'github_denied' => '已取消 GitHub 授权',
                  'github_no_code' => 'GitHub 授权失败（缺少授权码）',
                  'github_token_failed' => 'GitHub 登录失败（获取令牌失败）',
                  'github_user_failed' => 'GitHub 登录失败（获取用户信息失败）',
                  'gitee_denied' => '已取消 Gitee 授权',
                  'gitee_no_code' => 'Gitee 授权失败（缺少授权码）',
                  'gitee_token_failed' => 'Gitee 登录失败（获取令牌失败）',
                  'gitee_user_failed' => 'Gitee 登录失败（获取用户信息失败）',
                  'microsoft_denied' => '已取消 Microsoft 授权',
                  'microsoft_no_code' => 'Microsoft 授权失败（缺少授权码）',
                  'microsoft_token_failed' => 'Microsoft 登录失败（获取令牌失败）',
                  'microsoft_user_failed' => 'Microsoft 登录失败（获取用户信息失败）',
                  'rainbow_no_code' => '第三方授权失败（缺少授权码）',
                  'rainbow_state' => '第三方登录会话已失效，请重新尝试',
                  'rainbow_failed' => '第三方登录失败',
              ];
          }
          $ghMsg = $ghMsgMap[$ghErr] ?? '';
          if ($ghMsg) {
              echo '<mdui-alert severity="error" icon="error--outlined" style="margin-bottom:14px;">' . $ghMsg . '</mdui-alert>';
          }
          ?>
          <form method="POST" action="/login.php" id="login-form">
            <input type="hidden" name="next" value="<?= $next ?>">
            <div class="form-field">
              <mdui-text-field name="email" label="邮箱" placeholder="name@example.com" icon="mail--outlined" type="email" value="<?= htmlspecialchars($oldEmail) ?>" clearable full-width></mdui-text-field>
            </div>
            <div class="form-field">
              <mdui-text-field name="password" label="密码" placeholder="请输入密码" icon="lock--outlined" type="password" toggle-password clearable full-width></mdui-text-field>
            </div>
            <div style="text-align:right; margin: 4px 0 16px;">
              <mdui-button variant="text" style="font-size:13px;" type="button" onclick="toast.info('忘记密码', '请联系管理员重置密码')">忘记密码？</mdui-button>
            </div>
            <div id="captchaSlider" style="margin:2px 0 14px;"></div>
            <mdui-button variant="filled" icon="login" full-width type="submit">登 录</mdui-button>
          </form>
          <?php if ($smsOn): ?>
          <div id="smsLoginEntry" style="text-align:center; margin-top:10px;">
            <mdui-button variant="text" onclick="toggleSmsLogin(true)">使用短信验证码登录</mdui-button>
          </div>
          <form id="sms-login-form" method="POST" action="/login.php" style="display:none;">
            <input type="hidden" name="login_mode" value="sms">
            <input type="hidden" name="next" value="<?= $next ?>">
            <div class="form-field">
              <mdui-text-field id="smsLoginPhone" name="mobile" label="手机号" placeholder="请输入已绑定的手机号" icon="smartphone--outlined" type="tel" inputmode="numeric" maxlength="11" clearable full-width></mdui-text-field>
            </div>
            <div class="form-field">
              <div style="display:flex; gap:10px; align-items:flex-start;">
                <mdui-text-field id="smsLoginCode" name="code" label="验证码" placeholder="6 位验证码" icon="pin--outlined" inputmode="numeric" maxlength="6" clearable style="flex:1;"></mdui-text-field>
                <mdui-button id="btnSmsLoginSend" variant="tonal" type="button" onclick="sendSmsLoginCode()">获取验证码</mdui-button>
              </div>
            </div>
            <mdui-button variant="filled" icon="login" full-width type="submit">短信登录</mdui-button>
            <div style="text-align:center; margin-top:12px;">
              <mdui-button variant="text" onclick="toggleSmsLogin(false)">返回密码登录</mdui-button>
            </div>
          </form>
          <?php endif; ?>
          <?php if ($thirdPartyOn): ?>
          <div class="divider">其他登录方式</div>
          <div class="socials2">
            <a class="social-btn" href="/api/oauth/rainbow?type=wx" style="--c:07c160">
              <img src="/icons/wechat.png">
            </a>
            <a class="social-btn" href="/api/oauth/rainbow?type=qq" style="--c:12b7f5">
              <img src="/icons/qq.png" style="width:20px;height:20px;object-fit:contain">
            </a>
            <a class="social-btn" href="/api/oauth/github" style="--c:24292f">
              <img src="/icons/github.png">
            </a>
            <a class="social-btn" href="/api/oauth/microsoft" style="--c:#0078d4">
              <img src="/icons/microsoft.svg" style="width:20px;height:20px;object-fit:contain">
            </a>
            <a class="social-btn" href="/api/oauth/gitee" style="--c:de6d2c">
              <img src="/icons/gitee.png">
            </a>
          </div>
          <?php endif; ?>
          <div style="text-align:center; margin-top:18px;">
            <mdui-button variant="text" onclick="location.href='register.php<?= $next ? '?next=' . $next : '' ?>'">还没有账号？立即注册</mdui-button>
          </div>
        </div>
      </mdui-card>
      <div class="foot">© 2026 Auth Center · 登录即代表同意服务条款与隐私政策</div>
    </div>
  </div>
</div>

<script>
// 表单校验后提交
document.getElementById('login-form').addEventListener('submit', function (e) {
  const email = this.querySelector('[name=email]').value || '';
  const pass  = this.querySelector('[name=password]').value || '';
  if (!email.trim()) { e.preventDefault(); toast.warning('请输入邮箱'); return; }
  if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email.trim())) { e.preventDefault(); toast.warning('请输入有效的邮箱地址'); return; }
  if (!pass) { e.preventDefault(); toast.warning('请输入密码'); return; }
  const ctk = this.querySelector('[name=captcha_token]');
  const cpt = this.querySelector('[name=captcha_pointJson]');
  if (!ctk || !ctk.value || !cpt || !cpt.value) { e.preventDefault(); toast.warning('请先完成滑块验证'); return; }
});
</script>
<?php if ($smsOn): ?>
<script>
function toggleSmsLogin(on) {
  const pw = document.getElementById('login-form');
  const entry = document.getElementById('smsLoginEntry');
  const sms = document.getElementById('sms-login-form');
  if (pw) pw.style.display = on ? 'none' : '';
  if (entry) entry.style.display = on ? 'none' : '';
  if (sms) sms.style.display = on ? '' : 'none';
}

let smsLoginTimer = null;
function startSmsLoginCooldown(seconds) {
  const btn = document.getElementById('btnSmsLoginSend');
  if (!btn) return;
  let n = seconds;
  btn.disabled = true;
  btn.textContent = n + 's';
  if (smsLoginTimer) clearInterval(smsLoginTimer);
  smsLoginTimer = setInterval(function () {
    n--;
    if (n <= 0) {
      clearInterval(smsLoginTimer);
      smsLoginTimer = null;
      btn.disabled = false;
      btn.textContent = '获取验证码';
    } else {
      btn.textContent = n + 's';
    }
  }, 1000);
}

async function sendSmsLoginCode() {
  const phone = (document.getElementById('smsLoginPhone')?.value || '').replace(/\D+/g, '');
  if (!/^1[3-9]\d{9}$/.test(phone)) { toast.warning('请输入正确的手机号'); return; }
  const btn = document.getElementById('btnSmsLoginSend');
  if (btn && btn.disabled) return;
  if (btn) { btn.disabled = true; btn.textContent = '发送中…'; }
  try {
    const r = await fetch('/api/sms/send', {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({mobile: phone, scene: 'login'})
    });
    const d = await r.json();
    if (r.ok && d.sent) {
      toast.success('验证码已发送', '5 分钟内有效');
      startSmsLoginCooldown(d.cooldown || 60);
    } else {
      toast.error('发送失败', d.error || d.message || '未知错误');
      if (btn) { btn.disabled = false; btn.textContent = '获取验证码'; }
    }
  } catch (e) {
    toast.error('网络错误', e.message);
    if (btn) { btn.disabled = false; btn.textContent = '获取验证码'; }
  }
}

document.getElementById('sms-login-form')?.addEventListener('submit', async function (e) {
  e.preventDefault();
  const phone = (document.getElementById('smsLoginPhone')?.value || '').replace(/\D+/g, '');
  const code = (document.getElementById('smsLoginCode')?.value || '').trim();
  if (!/^1[3-9]\d{9}$/.test(phone)) { toast.warning('请输入正确的手机号'); return; }
  if (!/^\d{6}$/.test(code)) { toast.warning('请输入 6 位验证码'); return; }
  try {
    const r = await fetch('/api/sms/login', {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({mobile: phone, code: code})
    });
    const d = await r.json();
    if (r.ok && d.id) {
      toast.success('登录成功', '即将进入控制台');
      let next = document.querySelector('#login-form [name=next]')?.value || '';
      const safe = next && (
        (next.startsWith('/') && !next.startsWith('//')) ||
        next === location.origin ||
        next.startsWith(location.origin + '/')
      );
      setTimeout(() => location.href = safe ? next : '/user/index.php', 700);
    } else {
      toast.error('登录失败', d.error || d.message || '未知错误');
    }
  } catch (e) {
    toast.error('网络错误', e.message);
  }
});
</script>
<?php endif; ?>
<?php pageFoot('<script src="/lib/crypto-js.js?v=' . (filemtime(__DIR__ . '/lib/crypto-js.js') ?: 1) . '"></script>
<script src="/lib/captcha-verify.js?v=' . (filemtime(__DIR__ . '/lib/captcha-verify.js') ?: 1) . '"></script>
<script>initCaptchaSlider({ wrap: "#captchaSlider", form: "#login-form" });</script>'); ?>
