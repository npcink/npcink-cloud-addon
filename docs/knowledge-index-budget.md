# 知识库按站保护与主动补录（变更前归档）

基线 95f2ad4，配合 Cloud 的 `docs/engineering/site-knowledge-budget-plan.md`。原 `class-cloud-entitlement-summary.php` 规范化账户 media_images，`class-cloud-settings-page.php` 的 fragment 把 0 当无限，经 admin-status-fragments.js 使用；标准套餐取消账户共享容量后，该文案会误导用户。仅在 Cloud 明示 per_site 时改为按站显示，保留旧响应及合同套餐口径。

原 `class-cloud-site-knowledge-change-bridge.php` 的手动 start/rebuild、自动重建均通过维护游标分批投递，失败统一重试。额度暂停时重复提交没有意义。拟按 Cloud 的终态错误码保留游标并暂停；仅原管理员 nonce 操作可明确继续历史批次，不自动挪用月额，不恢复旧宿主或增加钱包。媒体原生授权、撤回、图片尺寸、签名、普通积分和现有索引不变。

验证旧响应、标准站点、暂停无重试、明确继续和正常投递。异常先停投递，回退实现保留游标及 Cloud 账证，不清库；只有 Cloud 契约变化才重开旧账户口径。本记录不代表完成验证或上线。
