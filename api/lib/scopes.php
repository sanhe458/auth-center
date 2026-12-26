<?php
/**
 * 统一权限（Scope）定义
 * ------------------------------------------------
 * 所有权限相关的集中配置都在这里。
 * 新增一个权限只需在 scopeDefs() 里加一行：
 *   'xxxx' => ['名称', '描述'],
 * 创建/编辑应用的表单、授权确认页、校验白名单会自动生效，
 * 无需再改其他文件。
 * 若还需要在授权列表(用户/后台)显示短名称，另在 scopeLabels() 加一行。
 */
require_once __DIR__ . '/features.php';

/**
 * 全部权限定义（不过滤功能开关），用于内部保留被关闭功能的历史授权配置
 */
function scopeAllDefs(): array
{
    return [
        'basic'  => ['查看基本信息', '头像、昵称、用户 ID，用于展示登录状态（默认必选）'],
        'notify' => ['发送通知', '向用户设备推送登录与安全提醒'],
        'image'  => ['图床上传', '代为上传图片到用户图床（需经用户授权）'],
    ];
}

/**
 * 当前启用的权限定义：key => [标题, 描述]
 * 用于：创建/编辑应用时的权限勾选项、授权确认页的权限说明
 */
function scopeDefs(): array
{
    $defs = scopeAllDefs();
    if (!featureEnabled('notify')) unset($defs['notify']);
    if (!featureEnabled('image_host')) unset($defs['image']);
    return $defs;
}

/**
 * 权限短标签：key => 短名称
 * 用于：用户/后台的授权列表展示（空间有限的地方用短名）
 */
function scopeLabels(): array
{
    $labels = [
        'basic'  => '基本信息',
        'notify' => '通知',
        'image'  => '图床',
    ];
    // 被关闭功能对应的权限标签一并隐藏，避免在用户端暴露
    return array_intersect_key($labels, scopeDefs());
}

/**
 * 合法权限白名单（自动取自 scopeDefs 的 key）
 */
function scopeAllowed(): array
{
    return array_keys(scopeDefs());
}

/**
 * 校验并规范权限数组：
 *  - 过滤掉白名单之外的非法权限
 *  - 保证始终包含 basic（默认必选）
 */
function sanitizeScopes(array $scopes): array
{
    $allowed = scopeAllowed();
    $out = array_values(array_unique(array_filter($scopes, fn($s) => in_array($s, $allowed, true))));
    if (!in_array('basic', $out, true)) {
        $out[] = 'basic';
    }
    return $out;
}

/**
 * 过滤掉当前未启用的权限（用于展示历史授权/应用时隐藏已关闭功能）
 */
function scopeFilterEnabled(array $scopes): array
{
    $allowed = scopeAllowed();
    return array_values(array_unique(array_filter(
        $scopes,
        fn($s) => is_string($s) && in_array($s, $allowed, true)
    )));
}

/**
 * 权限短标签串：只输出当前启用的权限，已关闭功能不留下裸 scope 名
 */
function scopeLabelText(array $scopes, string $separator = '、'): string
{
    $labels = scopeLabels();
    $out = [];
    foreach ($scopes as $s) {
        if (isset($labels[$s])) $out[] = $labels[$s];
    }
    return implode($separator, $out);
}

/**
 * 当前被功能开关隐藏的权限 key（只限已定义的权限，避免保留历史垃圾）
 */
function scopeDisabledKeys(): array
{
    return array_values(array_diff(array_keys(scopeAllDefs()), array_keys(scopeDefs())));
}

/**
 * 保存应用/授权权限时，保留被功能开关隐藏的旧权限，避免开关来回切换丢配置。
 * 返回结果仍只包含当前启用的提交项 + 被隐藏的旧项；展示与校验时会继续过滤。
 */
function scopeMergeDisabled(array $selected, array $previous): array
{
    $hidden = array_values(array_intersect($previous, scopeDisabledKeys()));
    return array_values(array_unique(array_merge(sanitizeScopes($selected), $hidden)));
}
