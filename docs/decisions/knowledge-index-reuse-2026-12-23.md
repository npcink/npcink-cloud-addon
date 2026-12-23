# 普通知识库与原生检索：复用文章数据，不复用后台权限

2026-12-23 · Addon `02db8be`、Cloud `384d3ac6`、Toolbox `a1783d7`。状态：完成消费者盘点和离线可行性验证；**未迁移、未退役**。承接[删除捕获和 119 调度边界](knowledge-delete-capture-2026-12-23.md)。

## 为什么会有两条路径

- 普通 Site Knowledge 早于原生搜索。Cloud `22efa8ae`（6 月 4 日）已有运行观测；`62a9443e`（10 月 30 日，#1317）明确事实回答需要当时公开、可验证的证据。Addon `collect_documents` 交付公开正文、URL、修改时间、分类及投递完整性；普通缓冲还关联系统中的页面、评论与附件。
- 12 月 19 日 Cloud `62bad108`（#1575）是**开发环境独立授权的文章向量试点**。它冻结站点绑定、模型空间、账户版本和价格，避免把新模型与原库混查或将后台权限外推。Cloud `1cc38535` 和 12 月 20 日 Addon `856bce8`（#412）追加独立版本、增量与撤回。后续 Milvus 是检索投影，不能再算一个业务知识库。
- 试点上线时没有迁移普通消费者。Addon `handle_saved_post` 等同时登记 `mark_article` 和 `buffer_post_ids`；前者只在匹配开发授权时生效。#441 合并的是删除捕获时点，不是授权与回执。119 的宿主调度只接手特定任务；用原生成功回执清普通队列或以原生运行时间替换普通健康状态均属误报。

## 哪些能复用

| 入口与真实需求 | 当前结论 |
| --- | --- |
| Toolbox `Native_Article_Search::ajax/visible` | 限管理及编辑权限，Cloud 仅返回文章身份，本地复核。保持 ID 输出，不给这个接口增加段落。 |
| Cloud `wordpress_ai_connector/runtime.py::_apply_factual_evidence` | 要求 `writing_context`、`chunk`、公开 post/page、分数门槛和同版本原文；仅声明需要证据的任务调用。普通站点与绑定索引的查询作用域不同。不允许站点指定其他索引。 |
| Toolbox `Provider_Site_Knowledge_Service`、`Rest_Editor_Flow_Cache`、`Abilities` 与编辑器 | 内链有来源段落，相关推荐可排除当前文章；不能全部改成后台 site_search。声明支持某 intent 不等于每次写作都依赖该意图。 |
| 页面、评论、媒体 | 原生文章合同仅 post。页面是事实问答明确来源，评论不进入该证据包；普通图片候选和识图仍有旧证据消费者。内部媒体缩略图不得用于公开问答。 |

## 证据及可重现检查

119 组合环境只读 SQL 聚合，2026-12-23：普通站点 0 文档、0 分块；已核对绑定的文章空间 1,965 条已发布 post、3,905 分块；按站点、来源类型、文章 ID、content_hash 与已发布文档关联仍为 3,905。非空 URL、非空 modified_gmt、包含 delivery_evidence 的文档各为 0。仅证明库内匹配，不证明 WordPress 当下仍公开或向量最新；没有两份完整文章数据的证据。

- Cloud 离线：`python -m pytest -q tests/domain/test_grounded_context.py tests/api/test_native_article_embedding.py -k 'read_only_native_index or automatic_article_lifecycle or projection_rechecks_sql or grounded_context'`：31 通过，67 未选择。Toolbox `php tests/native-article-search-behavior.php`：85 通过。
- SQLite 合成单文章、单分块，使用 Cloud `grounding_metadata_for_post_ids`、实际分数门槛和 `build_evidence_pack`：后台 ID、无对应记录、低分、文本不符、版本不符、私密、撤回均拒绝；同版段落但无完整性证据为 partial；同一分块配合经过 `normalize_delivery_evidence` 校验的合成元数据、链接和时间为 available。没有新建第二份分块。此为召回后的合同验证，不是已实现业务路由；链接和修改时间本身不构成完整性证明。

## 最小下一步与停止条件

先由 Cloud 在现有受权文章读取链内部验证**一个**明确需要站内证据的任务。只允许服务端核准的同站绑定、用途、预算和模型空间；保留分块位置与分数，在同一绑定读取同版本公开 SQL，再交给原证据校验。WordPress 对命中文章验证当前匿名可读性及投递文本版本，按需补元数据；正文不同走既有变更机制，无法验证则拒绝，不从旧片段推断全文完整。不要用管理员接口代查、跨站回退、额外制造一次付费搜索或复制整库。页面缺口必须显式处理。

在以上路径、页面覆盖、撤回及时性、在途回执、停用与费用隔离通过前，不删普通捕获、补扫或状态判断，不对空库无游标直接启用首扫。无绑定站点保留普通投递。只有目标站点消费者逐项迁移且旧回执结清后，才另行归档移除重复投递；回退到原有各自授权路径，不删除任何索引或篡改游标。本次仅记录决策，无运行时开关或数据变更，无需部署。

## 第二消费者复核结果（2026-12-23）

按 [Toolbox 规范 #526](https://github.com/npcink/npcink-workflow-toolbox/pull/526) 复核。[Cloud #1630](https://github.com/npcink/npcink-ai-cloud/pull/1630) 候选 `71a96013` 已在本地用签名请求验证来源校验，普通文章、页面可正常引用，私密分块、错配、已撤回和版本失效在模型前拒绝。测试替身绑定单份文章数据仅证明复用可行；没有授予连接器原生模型预算。托管策略在伪引文场景实际出现 4 次模拟调用，不能将客户端零重试当作费用保证。**暂不迁移**：Cloud 先确认用途、费用及页面适用范围，Addon 再核对匿名可读性和完整性，未通过前不启动旧库首扫或退役撤回处理。无现场变更。
