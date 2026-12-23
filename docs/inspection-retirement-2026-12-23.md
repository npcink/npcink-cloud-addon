# 内部开发决定：撤销夜间巡检额度与周扫候选桥

基线 `02db8be`。Toolbox ADR-023 候选 `77864cb` 已撤销晨报、夜间巡检和周扫。旧版仍有消费者，必须先换 Toolbox，再换 Addon，最后收缩 Cloud。内部阶段没有真实用户，展示不可执行的额度会误导站长，且会为已取消的周扫维护额外缓存。不是搜索提速证据。

- `/v1/entitlements/current` → `class-cloud-entitlement-summary.php::normalize_pro_cloud_runtime` → `class-cloud-settings-page.php` 概览：即使暂停时不展示，也会推算剩余次数并构造角色、保留期和额度字段。计划删除整段投影和独占翻译，旧响应即使声明 available 也不采纳。正常积分、用量、站点知识仍来自 Cloud；手动 Site Check 不消耗巡检次数。
- `class-cloud-site-knowledge-runtime-bridge.php` 曾从 status 响应收集最多 1000 个附件 ID，按凭据缓存 7 天，供 `npcink_toolbox_media_fingerprint_scan_evidence_attachment_ids` 返回周扫候选。计划连同缓存写入、键和过滤器移除，旧 transient 自然过期。正常变更通知和明确识别继续工作，不保证绕过 WP 的磁盘替换可自动发现。
- 不移除 cloud_inspection 拒绝、授权检查、共享 run/result（媒体续跑仍用）、状态缓存、索引归属或卸载清理。不改账户、账本或历史记录。

验证计划：新旧权益、无缓存写入、过滤器透传、保留传输及拒绝、翻译与 PHP 契约。若出现真实依赖或回归，停止切换，按 Cloud → Addon → Toolbox 恢复配套版本，不解禁执行。只有真实漏检或重新批准无人值守任务且确认费用与权限后才重开。

## 2026-12-23 本地结果（归档 `15bbb8e` 后的实现）

已撤销投影、概览指标、专属翻译、候选过滤器与缓存读写。旧权益 transient 仅在返回时剔除 `pro_cloud_runtime`，不触发刷新。保留卸载清理及旧请求拒绝。`composer test:all`（含旧响应、旧缓存、状态查询不再写候选、共享运行读取及暂停契约）、Composer 校验、`i18n:check`、`msgfmt --check`、`git diff --check` 通过。严格 UI 审计在旧 1.0.1 夹具失败，按 119 安装版本改用 WordPress AI 1.6.0 官方包，`composer ai:i18n:check` 通过。

119 只读核对：Toolbox 27 个目标文件中 `.po`、`.pot` 与 `e53869e` 不一致；Addon 7 个中 `.mo`、`.po`、`.pot` 与 `02db8be` 不一致。`npcink_toolbox_weekly_media_fingerprint_scan` 仍有回调和排程，旧每日预览未注册、无排程。未同步、未删事件。先确认翻译来源与可恢复版本、复核在途变更和互斥锁，按 Toolbox ADR-023 切换并确认回调消失后再清精确事件。未跑共享站浏览器、跨仓矩阵、独立审查、CI 或生产发布。
