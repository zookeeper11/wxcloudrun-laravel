# 去动物园散步才是正经事 · 微信云托管 Laravel 接入说明

本目录基于微信云托管官方 Laravel 模板（`WeixinCloud/wxcloudrun-laravel`，Laravel 6.18 / PHP 7.2）改造，新增了小程序的 9 个数据同步接口，使用云托管 MySQL，通过 `wx.cloud.callContainer` 调用，微信网关自动注入 openid 做用户隔离。

## 一、你的云托管信息（已写入小程序配置）

| 项 | 值 |
|---|---|
| 云环境 ID | `prod-d4gt5s950e16689b9` |
| 服务名 | `laravel-r9kt` |
| 公网域名 | `https://laravel-r9kt-360032-14-1550724949.sh.run.tcloudbase.com` |
| 数据库 | 云托管 MySQL，账号 `root`，密码 `fM2kTQWH` |
| 代码源 | GitHub `WeixinCloud/wxcloudrun-laravel`（模板原始仓库） |

> ⚠️ 数据库密码 `fM2kTQWH` 已在对话中暴露，建议尽快在云托管控制台 MySQL 页面重置，并更新服务环境变量 `MYSQL_PASSWORD`。

## 二、已完成的改造（本目录）

1. `app/Http/Controllers/ZooWalkController.php` —— 9 个接口：
   - `GET /api/health` 健康检查
   - `POST /api/admin/login` 管理员登录（口令服务端校验，下发 HMAC 令牌）
   - `GET /api/bootstrap` 拉取全部快照
   - `PUT /api/catalog` 写共享目录（需管理员令牌）
   - `PUT /api/draft` / `plans` / `ratings` / `places` 用户数据整体覆盖
   - `GET /api/debug/headers` 联调辅助，回显网关注入的 openid 等头
2. `app/Services/ZooWalkInitializer.php` —— 首次请求自动建 6 张表 + 导入菜单种子数据（无需手动执行 SQL）
3. `config/database.php` —— 兼容云托管自动注入的 `MYSQL_ADDRESS` 等变量和手动 `DB_*` 变量
4. `routes/api.php` —— 注册全部路由（保留模板原有 `/api/count`）
5. `database/zoowalk/init-tables.sql`、`catalog-seed.json` —— 建表 SQL 与菜单种子

## 三、部署步骤

### 1. 准备代码仓库
官方模板仓库是只读的示例仓库，**不能直接推送**。你需要：
- 在 GitHub 上 fork `WeixinCloud/wxcloudrun-laravel` 到你自己的账号，或新建私有仓库
- 把本目录的全部文件替换到你的仓库中
- 云托管控制台 → 服务 `laravel-r9kt` → 部署发布 → 执行流水线 → 代码源改为你的仓库

### 2. 配置环境变量（云托管控制台 → 服务设置 → 环境变量）
若使用模板自动开通的 MySQL，平台会自动注入 `MYSQL_ADDRESS` / `MYSQL_USERNAME` / `MYSQL_PASSWORD` / `MYSQL_DATABASE`，**无需手动配置数据库变量**。

仅需补充管理员变量：
```
ZOOWALK_ADMIN_PASSWORD = xiaoman2026    （与小程序管理页口令一致）
ZOOWALK_ADMIN_KEY      = 一段随机长字符串（如 32 位字母数字，用于令牌签名）
```

如果是手动开通的 MySQL（非模板自动注入），需额外配置：
```
MYSQL_ADDRESS    = 内网地址:端口（如 10.0.0.5:3306）
MYSQL_USERNAME   = root
MYSQL_PASSWORD   = 你的数据库密码
MYSQL_DATABASE   = 数据库名（默认 laravel_demo）
```

### 3. 部署发布
- 云托管会自动构建 Docker 镜像（Dockerfile 已由模板提供，监听 80 端口）
- 部署完成后，小程序端已配置好 ENV 和服务名，直接可用

### 4. 小程序端（已改好，无需再动）
- `utils/cloud-config.js`：ENV / SERVICE / BASE_URL 已填你的值
- `utils/cloud-sync.js`：优先 `wx.cloud.callContainer`，失败降级公网 `wx.request`
- `app.js`：onLaunch 已初始化 `wx.cloud.init`

### 5. 验证部署
浏览器访问 `https://laravel-r9kt-360032-14-1550724949.sh.run.tcloudbase.com/api/count` 应返回模板计数器 JSON，说明服务正常。
用小程序调用 `GET /api/debug/headers` 可回显 openid，确认身份注入正常。

## 四、数据表
首次调用 `/api/health` 或 `/api/bootstrap` 时自动创建 6 张表：
`zoowalk_catalog` / `zoowalk_draft` / `zoowalk_plans` / `zoowalk_ratings` / `zoowalk_places` / `zoowalk_meta`
并自动导入菜单种子（5 分类 / 22 场景 / 65 品类 / 195 选项）。

如需手动建表，可执行 `database/zoowalk/init-tables.sql` 和此前交付的 `server/init-data.sql`。

## 五、安全提醒
1. 数据库密码已暴露，务必重置。
2. `.env` 中 `APP_DEBUG=false`（已设置），生产环境不要开启。
3. `ZOOWALK_ADMIN_KEY` 用随机长串，不要和数据库密码、AppSecret 相同。
4. 用户数据按 openid 隔离；卸载重装小程序不会丢失数据（解决了之前 client_id 的问题）。
