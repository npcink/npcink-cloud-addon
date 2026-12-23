# 普通知识库与原生文章：删除捕获和 119 调度边界

2026-12-23，基线 Addon 069269a，Toolbox e53869ea，Cloud 384d3ac6。以下是变更前决策，不是部署记录。

## 哪些不能删

Toolbox `Provider_Site_Knowledge_Service` → `Provider_Client` 的普通 `site_knowledge_search.v1` 仍服务于 `Abilities`、`Rest_Site_Knowledge_Bridges`、编辑器和图片候选。Cloud `app/domain/site_knowledge/service.py` 对普通 `withdrawn_post_ids` 和 `native_article_change.v1` 使用不同索引范围。原生文章成功不证明普通文章、页面、评论或媒体已同步。保留两个目的地、授权、来源保护、指纹、幂等、回执及补扫；不新增后台按钮、队列或定时器。

## 拟移除的重复捕获

`class-cloud-site-knowledge-change-bridge.php` 旧 `before_delete_post → handle_removed_post → buffer_post_ids` 在删除前即可被消费，此时文章可能仍公开；若该轮已完成，旧 `deleted_post → handle_deleted_article → mark_article` 只补原生，不补普通。此为时序风险，不是历史积压归因。119 核对核心 `wp_delete_post` 顺序为 deleted_post、clean_post_cache、after_delete_post。拟改为最后一个钩子使用删除前公开快照，同时登记普通和原生意向，校验 ID、来源锁和可见性；不接受缺失快照作为删除证据。回收站已有 transition_post_status 直接登记，不再用请求内 public_posts_pending_removal 和 trashed_post 重复登记。附件仍用独立 deleted_post 和原生媒体钩子，评论不变。仓内旧回调除注册和测试未见其他调用。

## 119 事故与停止条件

开发站禁用访问触发 Cron；专项 timer 只推进带参文章、媒体，不推进普通无参 flush 和 hourly reconcile。三条已删除样本无普通成功回执。现场 edge 的 articles.js 中 knowledge/cleanup 只收原生或单媒体，receipt 不收 site_knowledge_change_；不应把普通撤回改名冒充已授权操作。无参 flush 还能推进其他来源和整库任务，补扫会发现其他公开内容，均不得用于清理。无索引残留不等于成功回执，不清 option、不改日期、不隐藏延迟。

如另获授权，先成对验证网关与回执、零费用和范围，再在已有宿主锁内核对站点、绑定、精确缓冲、无在途、真实缺失；混入其他内容、读取失败、费用未知、重新公开或回执不明即停。只允许明确 ID 撤回、终态确认并发复核后出队。长期补扫另需同锁限量、预算、漏扫游标、重启续扫和过期告警验收，不能仅放行三条就宣称调度恢复。

## 验证与回退

计划离线验证公开文章/页面、非公开与错配快照、回收站、原生专用唤醒隔离、三条纯 ID 撤回、漏扫补偿、失败与并发保护；现场只读取证。若支持的删除路径不能提供完成钩子、遗漏已公开对象或来源保护失效，回退实现提交保留本记录，不清持久状态。只有出现实际未覆盖的调用方或新契约证据才重开旧入口。

## 本地验证记录（2026-12-23，归档 ac4f185 后的实现提交）

已按上述方案合并普通文章/页面和原生文章的永久删除捕获，移除重复回收站登记与请求内标志。旧实现未通过新增的完成钩子断言；修改后 `composer run test:all`、`composer run stan`、`git diff --check` 通过。检查 includes 和 tests 无旧回调或标志残留。测试经注册回调覆盖快照缺失、错配、草稿、密码、附件、受保护页面、普通文章和页面；模拟原生唤醒不消费普通缓冲、三项纯 ID 撤回和内联确认。已有回归覆盖同秒 51 行跨页补扫及缓冲写失败不推进游标；公开内容扫描不能证明已删除对象的撤回。

119 只读复核：仍为三条、尝试零、无评论，两个普通事件逾期；三个来源在普通和原生 SQL 文档与分块均为零，原生 Milvus 强一致过滤无命中。未获取普通终态回执，未处理积压或恢复调度。未改公共连接 API、启动或兼容基线，不涉及 Playground 启动门禁。未做 CI、部署、现场删除或界面验收。后续只在有网关授权和明确预算边界后继续现场工作。
