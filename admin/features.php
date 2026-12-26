<?php
/**
 * 管理后台 · 功能开关
 * 控制非核心功能；关闭后用户端与 API 完全隐藏，核心认证能力始终开启。
 */
require_once __DIR__ . '/../api/lib/db.php';
require_once __DIR__ . '/../api/lib/helpers.php';
require_once __DIR__ . '/../api/lib/features.php';
require_once __DIR__ . '/../api/lib/page.php';

$admin = requireAdminPage();

if (($_POST['action'] ?? '') === 'save') {
    featureSave((array)($_POST['features'] ?? []));
    header('Location: features.php?msg=saved');
    exit;
}

$defs = featureDefs();
$stored = [];
$effective = [];
$requiresOk = [];
foreach ($defs as $key => $def) {
    $stored[$key] = featureStoredEnabled($key);
    $effective[$key] = featureEnabled($key);
    $ok = true;
    foreach (($def['requires'] ?? []) as $dep) {
        if (!featureEnabled($dep)) { $ok = false; break; }
    }
    $requiresOk[$key] = $ok;
}
$msg = $_GET['msg'] ?? '';

pageHead('功能开关', '<link rel="stylesheet" href="/css/user.css">
<style>
.feat-list{display:flex;flex-direction:column;gap:12px;}
.feat-row{display:flex;align-items:flex-start;gap:16px;padding:18px 20px;border-radius:16px;background:rgb(var(--mdui-color-surface-container));}
.feat-row .fic{width:42px;height:42px;flex:0 0 42px;border-radius:12px;display:flex;align-items:center;justify-content:center;background:rgba(255,167,38,.14);color:#ffb74d;}
.feat-row .fmain{flex:1;min-width:0;}
.feat-row .fname{font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
.feat-row .fdesc{font-size:12.5px;opacity:.62;line-height:1.7;margin-top:4px;}
.feat-row .fmeta{font-size:11.5px;opacity:.5;margin-top:6px;line-height:1.7;}
.feat-side{display:flex;flex-direction:column;align-items:flex-end;gap:8px;flex:0 0 auto;}
.feat-state{font-size:11.5px;padding:2px 9px;border-radius:999px;white-space:nowrap;}
.feat-state.on{background:rgba(27,138,90,.15);color:#49c98d;}
.feat-state.off{background:rgba(128,128,128,.15);opacity:.75;}
.feat-state.dep{background:rgba(255,167,38,.15);color:#ffb74d;}
.feat-switch{position:relative;display:inline-flex;cursor:pointer;}
.feat-switch input{position:absolute;opacity:0;width:0;height:0;}
.feat-switch .track{width:46px;height:26px;border-radius:999px;background:rgba(128,128,128,.32);position:relative;transition:background .2s;display:inline-block;}
.feat-switch .thumb{position:absolute;top:3px;left:3px;width:20px;height:20px;border-radius:50%;background:#fff;box-shadow:0 1px 4px rgba(0,0,0,.3);transition:transform .2s;}
.feat-switch input:checked+.track{background:#ffa726;}
.feat-switch input:checked+.track .thumb{transform:translateX(20px);}
.feat-switch input:disabled+.track{opacity:.38;cursor:not-allowed;}
.feat-actions{display:flex;align-items:center;gap:12px;margin-top:18px;flex-wrap:wrap;}
</style>');
pageNav($admin);
echo '<div class="shell">';
adminSidebar('features');
contentOpen('功能开关', '关闭后用户端不出现任何入口、文案与脚本，相关页面和 API 直接返回 404');
?>
    <?php if ($msg === 'saved'): ?>
    <mdui-alert severity="success" icon="check_circle--outlined" style="margin-bottom:14px;">✅ 功能开关已保存，立即生效</mdui-alert>
    <?php endif; ?>

    <mdui-card variant="elevated" style="border-radius:16px;padding:16px 18px;margin-bottom:16px;font-size:13px;line-height:1.8;opacity:.82;">
      核心功能始终开启：登录 / 注册、OAuth 2.0 授权与 OIDC、应用管理、API 密钥、授权管理、个人设置。<br>
      易支付收款仅管理员账号创建的应用可用，普通用户应用完全隐藏该模块；<code>billing</code> 关闭时管理员也一并隐藏。<br>
      开关只影响用户端与接口；后台对应的管理页仍保留，方便查看历史数据。
    </mdui-card>

    <form method="POST" id="feature-form">
      <input type="hidden" name="action" value="save">
      <div class="feat-list">
        <?php foreach ($defs as $key => $def):
            $on = $effective[$key];
            $depLocked = !empty($def['requires']) && !$requiresOk[$key];
            $blocked = $stored[$key] && $depLocked;
            $stateClass = $on ? 'on' : ($blocked ? 'dep' : 'off');
            $stateText = $on ? '运行中' : ($blocked ? '依赖未开启' : '已关闭');
            $requireNames = [];
            foreach (($def['requires'] ?? []) as $dep) {
                $requireNames[] = $defs[$dep]['label'] ?? $dep;
            }
        ?>
        <div class="feat-row">
          <div class="fic"><mdui-icon name="<?= htmlspecialchars($def['icon']) ?>" style="font-size:24px;"></mdui-icon></div>
          <div class="fmain">
            <div class="fname">
              <?= htmlspecialchars($def['label']) ?>
              <span class="feat-state <?= $stateClass ?>" data-state-for="<?= htmlspecialchars($key) ?>"><?= $stateText ?></span>
            </div>
            <div class="fdesc"><?= htmlspecialchars($def['desc']) ?></div>
            <div class="fmeta">
              <code><?= htmlspecialchars(featureKey($key)) ?></code>
              <?php if ($requireNames): ?> · 依赖：<?= htmlspecialchars(implode('、', $requireNames)) ?><?php endif; ?>
            </div>
          </div>
          <div class="feat-side">
            <label class="feat-switch" title="开启或关闭<?= htmlspecialchars($def['label']) ?>">
              <input type="checkbox"
                     name="features[<?= htmlspecialchars($key) ?>]"
                     value="1"
                     data-feature="<?= htmlspecialchars($key) ?>"
                     data-requires="<?= htmlspecialchars(implode(',', $def['requires'] ?? [])) ?>"
                     <?= $on ? 'checked' : '' ?>
                     <?= $depLocked ? 'disabled' : '' ?>>
              <span class="track"><span class="thumb"></span></span>
            </label>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

      <div class="feat-actions">
        <mdui-button variant="filled" icon="save--outlined" type="submit">保存开关</mdui-button>
        <span style="font-size:12px;opacity:.55;">保存后立即生效，无需重启服务。</span>
      </div>
    </form>

    <script>
    (function () {
      const inputs = Array.from(document.querySelectorAll('#feature-form input[data-feature]'));
      const byKey = {};
      inputs.forEach(function (el) { byKey[el.dataset.feature] = el; });
      function sync() {
        inputs.forEach(function (el) {
          const reqs = (el.dataset.requires || '').split(',').filter(Boolean);
          const ok = reqs.every(function (k) { return byKey[k] && byKey[k].checked && !byKey[k].disabled; });
          el.disabled = !ok;
          if (!ok) el.checked = false;
        });
      }
      inputs.forEach(function (el) { el.addEventListener('change', sync); });
      sync();
    })();
    </script>
<?php
contentClose();
echo '</div>';
pageFoot();
