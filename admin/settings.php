<?php
/**
 * 管理后台 · 系统设置
 * 可视化编辑后台配置项（值存 settings 表，代码里用 cfg() 读取）
 */
require_once __DIR__ . '/../api/lib/db.php';
require_once __DIR__ . '/../api/lib/redis.php';
require_once __DIR__ . '/../api/lib/helpers.php';
require_once __DIR__ . '/../api/lib/page.php';
require_once __DIR__ . '/../api/lib/mailer.php';

$admin = requireAdminPage();
$db = db();

// 测试邮件发送
$testMsg = '';
if (($_POST['action'] ?? '') === 'test_email') {
    $to = trim((string)($_POST['test_to'] ?? ''));
    if ($to === '') {
        $testMsg = '请填写收件人邮箱';;
    } else {
        $r = mailSend($to, 'Auth Center 邮件测试', '<h3>✅ 邮件发送成功</h3><p>这封是 Auth Center 后台「邮件通知」的测试邮件，说明 SMTP 配置正常。</p>');
        $testMsg = ($r === true) ? '✅ 测试邮件发送成功，请检查 ' . htmlspecialchars($to) . ' 收件箱' : '❌ 发送失败：' . htmlspecialchars((string)$r);
    }
}

// 可配置项分组（键 => [标签, 说明, 是否密码]）
$groups = [
    'third_party' => [
        'title' => '第三方登录',
        'desc'  => 'GitHub / Gitee / Microsoft / 彩虹聚合，按渠道展开',
        'icon'  => 'link--outlined',
        'keys'  => [],
        'subgroups' => [
            'github' => [
                'title' => 'GitHub',
                'desc'  => 'GitHub OAuth 应用',
                'keys'  => [
                    'github_client_id'     => ['GitHub Client ID', 'GitHub OAuth 应用', false],
                    'github_client_secret' => ['GitHub Client Secret', 'GitHub OAuth 密钥', true],
                ],
            ],
            'gitee' => [
                'title' => 'Gitee',
                'desc'  => 'Gitee OAuth 应用',
                'keys'  => [
                    'gitee_client_id'     => ['Gitee Client ID', 'Gitee OAuth 应用', false],
                    'gitee_client_secret' => ['Gitee Client Secret', 'Gitee OAuth 密钥', true],
                ],
            ],
            'microsoft' => [
                'title' => 'Microsoft',
                'desc'  => 'Microsoft Entra 应用注册',
                'keys'  => [
                    'microsoft_client_id'     => ['Microsoft 应用程序(客户端) ID', 'Microsoft Entra 应用注册中的 Application (client) ID', false],
                    'microsoft_client_secret' => ['Microsoft 客户端密码', '填「证书和密码」里客户端密码的“值(Value)”，不是 36 位“机密 ID”', true],
                    'microsoft_tenant'        => ['Microsoft Tenant', 'common / organizations / consumers 或目录(租户) ID，默认 common', false],
                ],
            ],
            'rainbow' => [
                'title' => '彩虹聚合',
                'desc'  => 'QQ / 微信等聚合登录',
                'keys'  => [
                    'rainbow_appid'  => ['彩虹 AppID', '彩虹聚合登录', false],
                    'rainbow_appkey' => ['彩虹 AppKey', '彩虹聚合登录密钥', true],
                    'rainbow_api'    => ['彩虹接口地址', '彩虹聚合登录 API，如 https://login.9o3.cn/connect.php', false],
                ],
            ],
        ],
    ],
    'image_host' => [
        'title' => '图床',
        'desc'  => '图片上传与图床服务',
        'icon'  => 'add_a_photo--outlined',
        'keys'  => [
            'imgbb_key' => ['图床 IMGBB Key', '用户头像图床上传', false],
        ],
    ],
    'sms' => [
        'title' => '短信验证码',
        'desc'  => '短信宝 smsbao.com，用于手机号绑定与验证码登录',
        'icon'  => 'send--outlined',
        'keys'  => [
            'smsbao_user' => ['短信宝用户名', '短信宝后台的登录用户名', false],
            'smsbao_key'  => ['短信宝密钥', '短信宝后台的密码/接口密钥', true],
        ],
    ],
    'billing' => [
        'title' => '余额与支付',
        'desc'  => '易支付收款与钱包充值',
        'icon'  => 'payments--outlined',
        'keys'  => [
            'epay_api_url' => ['易支付接口地址', 'mapi.php 上级地址', false],
            'epay_mch_id'  => ['易支付商户ID', '商户号', false],
            'epay_key'     => ['易支付 MD5 密钥', '商户密钥', true],
        ],
    ],
    'mail' => [
        'title' => '邮件通知',
        'desc'  => 'SMTP 发信配置',
        'icon'  => 'send--outlined',
        'keys'  => [
            'smtp_host'      => ['SMTP 服务器', '默认 smtp.qq.com，可改其他邮箱服务商', false],
            'smtp_port'      => ['SMTP 端口', '默认 465（SSL）。TLS 用 587', false],
            'smtp_secure'    => ['加密方式', 'ssl / tls / none，默认 ssl', false],
            'smtp_user'      => ['邮箱账号', 'QQ 邮箱填完整地址，如 yourname@qq.com', false],
            'smtp_pass'      => ['邮箱授权码', 'QQ 邮箱：设置→账户→开启 SMTP 后生成的授权码（非登录密码）', true],
            'smtp_from'      => ['发件人地址', '留空默认用邮箱账号', false],
            'smtp_from_name' => ['发件人显示名', '默认 Auth Center', false],
        ],
    ],
    'security' => [
        'title' => '安全与系统',
        'desc'  => '密钥加盐等底层配置，修改前请确认',
        'icon'  => 'lock--outlined',
        'keys'  => [
            'secret_pepper' => ['密钥加盐 Pepper', '密钥 HMAC 加盐，修改会使旧密钥失效', true],
        ],
    ],
];

// 保存逻辑仍按扁平配置项处理
$defs = [];
foreach ($groups as $group) {
    foreach ($group['keys'] as $key => $def) {
        $defs[$key] = $def;
    }
    foreach ($group['subgroups'] ?? [] as $subgroup) {
        foreach ($subgroup['keys'] as $key => $def) {
            $defs[$key] = $def;
        }
    }
}

// 分批保存配置
if (($_POST['action'] ?? '') === 'save') {
    $values = $_POST['cfg'] ?? [];
    $st = $db->prepare('REPLACE INTO settings (skey, svalue) VALUES (?,?)');
    foreach ($values as $k => $v) {
        if (is_string($k) && $k !== '') {
            $v = trim((string)$v);
            // 密码字段留空 = 保持原值（不回显、不覆盖）
            $isPwd = isset($defs[$k][2]) && $defs[$k][2];
            if ($isPwd && $v === '') continue;
            $st->execute([$k, $v]);
        }
    }
    // 清理无效 key
    // 配置已变更，清空本请求缓存并递增 Redis 版本号
    cfgClear();
    header('Location: settings.php?msg=saved');
    exit;
}

$msg = $_GET['msg'] ?? '';

// 读取当前值
$cur = [];
$st = $db->query('SELECT skey, svalue FROM settings');
foreach ($st as $row) $cur[$row['skey']] = $row['svalue'];

$renderSettingFields = static function (array $keys, array $cur): void {
    foreach ($keys as $key => [$label, $desc, $isPwd]) { ?>
          <mdui-card variant="outlined" style="border-radius:12px; padding:14px 16px; margin-bottom:10px;">
            <div style="font-weight:700; margin-bottom:4px;"><?= htmlspecialchars($label) ?></div>
            <div style="font-size:12px; opacity:.6; margin-bottom:10px;"><?= htmlspecialchars($desc) ?> · <code style="opacity:.7;"><?= htmlspecialchars($key) ?></code></div>
            <mdui-text-field
              name="cfg[<?= htmlspecialchars($key) ?>]"
              <?php if ($isPwd): ?>
              placeholder="<?= !empty($cur[$key]) ? '已设置（留空保持不变）' : '未设置' ?>"
              <?php else: ?>
              value="<?= htmlspecialchars($cur[$key] ?? '') ?>"
              <?php endif; ?>
              <?= $isPwd ? 'type="password"' : '' ?>
              clearable full-width
              <?= $isPwd ? 'toggle-password' : '' ?>></mdui-text-field>
          </mdui-card>
    <?php }
};

$settingsCss = <<<'CSS'
<style>
.settings-toolbar{display:flex;gap:8px;justify-content:flex-end;margin:-6px 0 10px;}
.settings-group{background:rgba(128,128,128,.06);border:1px solid rgba(128,128,128,.18);border-radius:16px;margin-bottom:12px;overflow:hidden;}
.settings-group>summary{list-style:none;cursor:pointer;display:flex;align-items:center;gap:12px;padding:15px 16px;user-select:none;}
.settings-group>summary::-webkit-details-marker{display:none;}
.settings-group[open]>summary{border-bottom:1px solid rgba(128,128,128,.14);}
.settings-group-icon{width:36px;height:36px;border-radius:10px;background:rgba(128,128,128,.12);display:flex;align-items:center;justify-content:center;flex:0 0 auto;}
.settings-group-icon mdui-icon{font-size:20px;opacity:.8;}
.settings-group-title{min-width:0;display:flex;flex-direction:column;gap:2px;}
.settings-group-title strong{font-size:15px;font-weight:700;}
.settings-group-title small{font-size:12px;opacity:.6;}
.settings-group-count{margin-left:auto;font-size:12px;opacity:.45;white-space:nowrap;}
.settings-chevron{font-size:18px;opacity:.55;transition:transform .18s ease;margin-left:4px;}
.settings-group[open] > summary .settings-chevron{transform:rotate(180deg);}
.settings-fields{padding:12px 14px 2px;}
.settings-fields mdui-card{display:block;margin-bottom:10px!important;}
.settings-subgroup{background:rgba(128,128,128,.05);border:1px solid rgba(128,128,128,.16);border-radius:12px;margin-bottom:10px;overflow:hidden;}
.settings-subgroup>summary{list-style:none;cursor:pointer;display:flex;align-items:center;gap:8px;padding:12px 14px;user-select:none;}
.settings-subgroup>summary::-webkit-details-marker{display:none;}
.settings-subgroup[open]>summary{border-bottom:1px solid rgba(128,128,128,.14);}
.settings-subgroup-title{font-size:14px;font-weight:600;flex:0 0 auto;}
.settings-subgroup>summary small{font-size:12px;opacity:.55;flex:1;min-width:0;}
.settings-subgroup-fields{padding:10px 10px 0;}
.settings-subgroup[open] > summary .settings-chevron{transform:rotate(180deg);}
</style>
CSS;
pageHead('系统设置', '<link rel="stylesheet" href="/css/user.css">' . $settingsCss);
pageNav($admin);
echo '<div class="shell">';
adminSidebar('settings');
contentOpen('系统设置', '敏感配置已从代码迁移到此处，修改即时生效（不重启）');
?>
    <?php if ($msg === 'saved'): ?>
    <mdui-alert severity="success" icon="check_circle--outlined" style="margin-bottom:14px;">✅ 配置已保存</mdui-alert>
    <?php endif; ?>

    <form method="POST">
      <input type="hidden" name="action" value="save">
      <div class="settings-toolbar">
        <mdui-button variant="text" type="button" onclick="toggleAllSettings(true)">展开全部</mdui-button>
        <mdui-button variant="text" type="button" onclick="toggleAllSettings(false)">收起全部</mdui-button>
      </div>
      <?php foreach ($groups as $gid => $group):
        $groupCount = count($group['keys'] ?? []);
        foreach ($group['subgroups'] ?? [] as $subgroup) {
            $groupCount += count($subgroup['keys']);
        }
      ?>
      <details class="settings-group" data-group="<?= htmlspecialchars($gid) ?>">
        <summary>
          <span class="settings-group-icon"><mdui-icon name="<?= htmlspecialchars($group['icon']) ?>"></mdui-icon></span>
          <span class="settings-group-title">
            <strong><?= htmlspecialchars($group['title']) ?></strong>
            <small><?= htmlspecialchars($group['desc']) ?></small>
          </span>
          <span class="settings-group-count"><?= $groupCount ?> 项</span>
          <span class="settings-chevron" aria-hidden="true">▾</span>
        </summary>
        <div class="settings-fields">
          <?php if (!empty($group['subgroups'])): ?>
            <?php foreach ($group['subgroups'] as $sid => $subgroup): ?>
            <details class="settings-subgroup" data-group="<?= htmlspecialchars($gid . '_' . $sid) ?>">
              <summary>
                <span class="settings-subgroup-title"><?= htmlspecialchars($subgroup['title']) ?></span>
                <small><?= htmlspecialchars($subgroup['desc']) ?></small>
                <span class="settings-group-count"><?= count($subgroup['keys']) ?> 项</span>
                <span class="settings-chevron" aria-hidden="true">▾</span>
              </summary>
              <div class="settings-subgroup-fields">
                <?php $renderSettingFields($subgroup['keys'], $cur); ?>
              </div>
            </details>
            <?php endforeach; ?>
          <?php else: ?>
            <?php $renderSettingFields($group['keys'], $cur); ?>
          <?php endif; ?>
        </div>
      </details>
      <?php endforeach; ?>
      <mdui-button variant="filled" icon="save--outlined" type="submit" style="margin-top:4px;">保存全部设置</mdui-button>
    </form>

    <?php if ($testMsg): ?>
    <mdui-alert severity="<?= str_starts_with($testMsg, '✅') ? 'success' : 'error' ?>" icon="<?= str_starts_with($testMsg, '✅') ? 'check_circle--outlined' : 'error--outlined' ?>" style="margin:18px 0 8px;"><?= $testMsg ?></mdui-alert>
    <?php endif; ?>

    <mdui-card variant="elevated" style="border-radius:12px; padding:16px 18px; margin-top:18px;">
      <div style="font-weight:700; margin-bottom:4px;">✉️ 测试邮件发送</div>
      <div style="font-size:12px; opacity:.6; margin-bottom:10px;">先保存上方 SMTP 配置，再填收件箱发一封测试邮件验证</div>
      <form method="POST" style="display:flex; gap:10px; align-items:flex-start;">
        <input type="hidden" name="action" value="test_email">
        <mdui-text-field name="test_to" placeholder="收件人邮箱，如 your@qq.com" clearable style="flex:1;"></mdui-text-field>
        <mdui-button variant="tonal" icon="send--outlined" type="submit">发测试邮件</mdui-button>
      </form>
    </mdui-card>

    <script>
    (function () {
      var groups = document.querySelectorAll('details.settings-group, details.settings-subgroup');
      groups.forEach(function (d) {
        var key = 'ac_settings_open_' + d.dataset.group;
        try { if (localStorage.getItem(key) === '1') d.open = true; } catch (e) {}
        d.addEventListener('toggle', function () {
          try { localStorage.setItem(key, d.open ? '1' : '0'); } catch (e) {}
        });
      });
      window.toggleAllSettings = function (open) {
        groups.forEach(function (d) { d.open = open; });
      };
    })();
    </script>
<?php
contentClose();
echo '</div>';
pageFoot();
