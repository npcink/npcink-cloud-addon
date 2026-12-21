# 后台文章描述搜索：自动增量交付（开发环境，默认关闭）

Toolbox 查询后实时检查文章公开状态、密码及对象权限。不要让它调度任务。Addon 保存时只在既有交付状态中合并同一文章的变更，复用 WP-Cron 和签名客户端。Cloud 按签名站点选择同账户的独立索引、核算费用。通用知识同步不等于已更新文章索引；不清空或重放通用历史缓冲。

## 启用与回退

先升级 Cloud API 和 worker，在已验证的开发站点 `native_article_reader` 配置中显式启用 `incremental: true`。确认报价、日月预算、索引归属和站点授权。不向 WordPress 复制供应商密钥。在 local/development 的 WordPress 上确认原同步启用并包含 post，确认同源匿名 HTTPS REST 可用；本机证书必要时用私有常量 `NPCINK_CLOUD_NATIVE_ARTICLE_CA` 指向可读的绝对 CA 证书路径，不关 TLS 校验。最后将 `npcink_cloud_native_article_scope` 选项设为当前 `Npcink_Cloud_Site_Knowledge_Change_Bridge::lifecycle_scope()`，不跨凭据作用域复用。仅处理新变动，不自动重建历史。回退先停新修改、核对在途撤回和终态，再移除该选项及 `incremental`，保留原 reader 和索引。停用期间的变更需另行核对。

## 事件与确认

- 公开无密码 post 新增、编辑或恢复公开：延迟约 30 秒安排，实际取决于 WP-Cron。只取匿名 REST `context=view` 的已渲染标题（最多 500 字符）和正文（最多 49,500 字符），清理隐藏区块、文件短码和敏感信息。读取失败不改用数据库原文，也不推断为删除。
- 转私密、草稿、加密、回收、永久删除：优先安排，发送 ID 而非正文，不调用模型。`post_updated` 使用前后快照，避免新密码遮蔽旧公开状态。发送时以最新状态为准。
- 现有 `site_knowledge_sync.v1` 外层，`whole_run_offload`、`public_site_content`、`result_only`、`retry_max=0`、禁用 fallback。内层仅 `contract_version=native_article_change.v1`、`index_surface=wordpress_native_articles_v1`、`sync_mode=refresh`、`source_revision`、单一 `post_ids`、`documents`、`withdrawn_post_ids`、`write_posture=suggestion_only`、`direct_wordpress_write=false`。更新与撤回互斥。禁止指定索引、混入评论或媒体。
- 变更标记与递增版本号在同一个 WordPress 原子更新中保存。网络重试复用版本号和幂等键。Cloud 按文章保留已接收的最高版本，防止晚到的公开快照覆盖撤回。不可单独回滚站点计数器或索引。
- queued 不是成功。按幂等键、站点、run_id、终态及计数确认；同内容不重算。撤回失败继续尝试，已失败的付费刷新不盲目自动重发。最多保留 500 个待处理文章标记，每轮最多 3 篇；刷新最多轮询 120 次。批量导入、缓冲满或长期中断后需核对遗漏，不保证实时删除。独立通道使用原 flush hook 的 `native_article_change.v1` 参数，勿手动执行通用缓冲代替。

验证：`php tests/behavior-site-knowledge-change-bridge.php`、`composer run test:all`、`composer run stan`；Cloud 对应 `tests/api/test_native_article_embedding.py`。上线前用合成文章核对发布、重复、编辑、加密、删除和重新公开的 ID、终态与计量。离线通过不代表站点已启用。

## 公开教程中的代码（2026-12-21）

以匿名访客可获取的公开正文为准。站长决定公开哪些内容，不为每种主题或短代码另写解释器，也不回读后台原文。参考 WordPress AI 1.6.0 `Post_Source::build_text()` 和 `normalize_content()` 的纯文本处理思路：DOM 已提取文字，示例中解码出的尖括号在交付前重新转义，不再因为一个示例丢弃整篇教程。不直接调用会默认读取 `post_content` 的来源类，不执行示例。保留现有权限、隐藏内容、凭据和长度限制。Cloud 仍按原合同做纯文本分块，不保证逐字符代码检索。

回归：匿名响应 200、正文含转义 HTML 示例及前后说明，真实脚本不进入输入，凭据保护不变。只影响后续交付；旧索引不会自动重算。回退此变更恢复原拒绝规则，不切换站点、授权或媒体调度。
