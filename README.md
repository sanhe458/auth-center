# Auth Center

基于 OAuth 2.0 的统一认证中心，提供登录、注册、应用与密钥管理、授权流程及完整的文档站。

## 功能

- 统一登录 / 注册 / 授权（OAuth 2.0 流程）
- 手机号绑定与短信验证码登录（短信宝）
- 应用管理：创建、生命周期（开发中/已上线/已吊销）
- API 密钥管理：按环境区分、独立吊销、轮换
- 完整文档（`docs-src/`，VitePress 构建）
- 非核心功能开关：后台「功能开关」可随时启停，关闭后用户端与接口完全隐藏

## 非核心功能开关

后台入口：`/admin/features.php`（功能开关）。状态存在 `settings` 表，键名为 `feature_<key>`，
值为 `1` / `0`，缺省视为开启；保存后即时生效，无需重启。

| key | 功能 | 关闭后的表现 |
| --- | --- | --- |
| `third_party_login` | 第三方登录与绑定 | 登录页第三方入口、绑定渠道页、相关 OAuth 接口消失 |
| `points` | 积分 | 积分卡片、我的积分页、积分接口消失 |
| `checkin` | 每日签到 | 签到卡片、签到接口消失；依赖「积分」，积分关闭时自动停用 |
| `billing` | 余额与支付 | 余额、充值、卡密、收银台、应用余额、易支付收款与支付接口消失 |
| `image_host` | 图床与图片上传 | 我的图床、图床接口、`image` 权限、头像/应用图标上传消失 |
| `notify` | 通知推送 | 通知接口与 `notify` 权限消失（管理后台 SMTP 配置保留） |
| `moderation` | 内容审核 | 内容审核接口消失 |
| `sms` | 短信验证码 | 登录页短信登录入口、个人设置手机号绑定、短信接口消失（管理后台短信宝配置保留） |

关闭采用「无痕」策略：用户端不输出对应导航、卡片、按钮、文案与脚本；直接访问相关页面或
API 一律返回 404，响应与不存在的路由一致，不提示「功能已关闭」。核心的登录/注册、
OAuth 2.0 授权与 OIDC、应用管理、API 密钥、授权管理、个人设置始终可用。

易支付收款另有固定的角色门禁（不受开关反向放开）：

- 仅**管理员账号创建的应用**可使用「易支付收款」模块；普通用户的应用详情完全不渲染该区块。
- 普通用户的开发者侧边栏不显示、直接访问「应用余额」页返回 404；`/api/app_balance/*` 对普通用户返回 404。
- 普通用户应用名下的历史商户不再能下单、支付或确认到账，统一按「不存在 / 已禁用」处理。
- `billing` 总开关关闭时，管理员应用的易支付模块同样隐藏。

> 运行时开关覆盖 PHP 服务端渲染的用户端、开发者控制台与 API；`docs-src/` 是静态文档源，
> 需要重新构建才会更新。后台的充值卡密、商户管理等管理页保留用于查看历史数据。

## 目录结构

```
auth-center/
├── index.html        # 入口页
├── login.html        # 登录页
├── register.html     # 注册页
├── oauth.html        # OAuth 授权页
├── user/             # 用户控制台页面
├── css/              # 样式
├── js/               # 脚本
├── lib/              # 前端库（mdui、material-icons 等）
├── icons/            # 图标
└── docs-src/         # 文档站源码（VitePress）
```

## 文档

文档源码在 `docs-src/`，构建输出到 `docs/`：

```bash
cd docs-src
npm install
npm run docs:build
```

## 部署要点

- **PHP 8.3**：需要 `fileinfo`、`redis`、`opcache` 扩展；建议在 `php.ini` 开启 OPcache（`opcache.memory_consumption=128`、`max_accelerated_files=10000`），并加固会话 Cookie（`session.cookie_httponly=1`、`session.cookie_secure=1`、`session.cookie_samesite=Lax`、`session.use_strict_mode=1`）。会话存储使用 Redis（`session.save_handler=redis`、前缀 `ac_sess:`）并启用 Redis 会话锁，替代 PHP 文件会话与文件锁，配置见 `deploy/php-session-redis.ini`。
- **数据库**：MySQL 8，按 `api/migrations/*.sql` 建表；数据库与 Redis 连接在 `api/config.php`（不入库）。
- **Nginx**：站点根目录指向项目根，重写规则见 `deploy/nginx-rewrite.conf`（API 入口、OIDC 端点、内部目录屏蔽、文档站无 `.html` 访问与哈希资源长期缓存）。
- **定时任务**：每小时执行 `php api/scripts/settle_d1.php` 做应用余额 D+1 结算。
- **目录权限**：代码目录 `755`、文件 `644`，`api/config.php` 为 `640`；`ajcaptcha/` 需执行 `composer install --no-dev --optimize-autoloader`。
- **构建产物**：`docs-src/.vitepress/dist/` 需重新构建后同步到站点 `docs/` 目录。

## 许可

[MIT](./LICENSE)（MIT License）。
