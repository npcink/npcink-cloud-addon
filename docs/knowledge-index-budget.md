# 知识库按站保护与主动补录（变更前归档）

基线 95f2ad4，配合 Cloud 的 `docs/engineering/site-knowledge-budget-plan.md`。原 `class-cloud-entitlement-summary.php` 规范化账户 media_images，`class-cloud-settings-page.php` 的 fragment 把 0 当无限，经 admin-status-fragments.js 使用；标准套餐取消账户共享容量后，该文案会误导用户。仅在 Cloud 明示 per_site 时改为按站显示，保留旧响应及合同套餐口径。

原 `class-cloud-site-knowledge-change-bridge.php` 的手动 start/rebuild、自动重建均通过维护游标分批投递，失败统一重试。额度暂停时重复提交没有意义。拟按 Cloud 的终态错误码保留游标并暂停；仅原管理员 nonce 操作可明确继续历史批次，不自动挪用月额，不恢复旧宿主或增加钱包。媒体原生授权、撤回、图片尺寸、签名、普通积分和现有索引不变。

验证旧响应、标准站点、暂停无重试、明确继续和正常投递。异常先停投递，回退实现保留游标及 Cloud 账证，不清库；只有 Cloud 契约变化才重开旧账户口径。本记录不代表完成验证或上线。

## 本地实施回填｜2026-12-22

归档 `d9d0c83` 后，保留账户用量键，`limit_source=per_site` 才显示「按站点限制」。旧版本和合同响应保留原有显示。管理页经 `manage_options` 和 nonce 提交；已有维护轮询收到 `site_knowledge.index_budget_exhausted` 或 `site_knowledge.capacity_exhausted` 时保存当前批次，自动刷新不重发暂停批次，其他变更可独立处理。只有预算暂停才提供「继续补录」，比较并交换成功后生成新的请求标识，使用 `admin_continue`，仍由 Cloud 决定能否执行。容量暂停不能用月额度绕过。原生媒体 `deliver` 仅允许管理员宿主显式传第四参数 true，不替宿主取得图片权限，不新增自动调用方或全库上传。

本地 `composer test:contracts`、`composer check:js`（34）、`composer i18n:check` 通过，含两种暂停、主动继续、媒体授权和既有语言包兼容；PHP 夹具输出结合插件 CSS 用 Chromium 在 1056/1440 检查按钮可见、无横向溢出，不是 WordPress 整页验收。`ai:i18n:check` 对本机 wordpress-ai 1.5.0 未通过：40 个 UI 缺口，独立导出 `95f2ad4` 审计正文完全一致，本次不改官方插件翻译。未同步 119，未联调真实模型，未推送或发布。若 Cloud 未先支持新标记，不开放试点。

## 119 开发联调｜2026-12-22

现场 #430 `2d312f5` 与界面候选 `0bc4c0e` 树相同，不能用旧 `9cbf0e7` 全文件覆盖。仅在新版上整合预算差异为 `e289f3c`，保留静默辅助读数、撤回与调度提示，6 个 PHP 和 2 个中文语言文件经 wp119-sync 核对旧 SHA、逐个同步、核对新 SHA。PHP 合同、35 项 JS、POT 通过。Cloud 0097、API `a5da123c` 明确仅标准方案返回媒体 `limit_source=per_site`。119 签名 GET 合同账户保持 25,000 张；本机转发到 119 的 WP CLI 禁外发夹具实际渲染了标准容量、预算暂停、容量暂停，只有预算暂停允许继续。投递授权和排队摘要未变，未提交表单、未调用付费模型。不是标准账户真实耗尽、整页人工验收或正式发版。回退须核对新 SHA，对照 `2d312f5` 逐个恢复，保留游标，先停止新增维护投递。

## 2026-12-22｜#431 独立审查回填

旧 Cloud 文章容量不足也发 `site_knowledge.refresh_incomplete`，导致历史批次进入普通重试。由 Cloud #1617 在明确容量耗尽时改发 `site_knowledge.capacity_exhausted`，不在 Addon 猜测原因。PHP 合同夹具验证扁平轮询容量错误保留游标、停止重试且禁止继续，普通刷新失败仍有限重试，嵌套预算错误可主动继续。此修复只补测试和记录，不改插件运行文件；依赖 Cloud 先合，不是现场重新部署。
