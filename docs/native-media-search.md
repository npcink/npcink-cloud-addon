# 后台媒体描述搜索：开发候选，默认关闭

## 2027-01-02 原生描述搜索移交（变更前归档，取代旧归属，不是部署记录）

基线 Addon `f706170`、Toolbox `c8b20236`。Toolbox #491、#501 的 Plugin 在文章列表和媒体库加载 Native_Article_Search、Native_Media_Search、Native_Search_List 和 native-description-search.js。文章组装请求交给 Addon runtime，媒体调用 Native_Media_Transport；Cloud 按原契约检索和计量。#538 后 Daily_Article_Access 复用 public_matches，Smart_Ask_Managed_Agent 在 REST 强制加载界面类，Addon managed-agent 又反向调用它。独立安装 Addon 因而不能完成本属 Cloud 的基础检索。

本次批准把两个原生入口、筛查、结果和本地复核移到 Addon，Toolbox 只消费，不另建索引、调度、授权或计费。保留 WordPress 关键词、个人偏好、开发试点开关、独立文章/媒体同意、Agent 单次键与在途回执；不扩大公开读取、写入或模型范围。只迁移本功能，非通用工作台。内部配对升级，先 Addon 后 Toolbox；旧界面仍注册时不得重复接管。反向混装缺能力时停用相应入口，不回退付费。

验证单装、共存、旧版混装、撤权、无匹配与故障、一次请求及回执。异常先停止新请求并核对回执，按上述版本先恢复 Toolbox 再恢复 Addon，不重放、不恢复撤销的许可。仅当独立安装或现有消费者有可复现阻塞时重审归属。

### 本地候选复核（归档 Addon `0c8d922`、Toolbox `77f7b064`）

Addon 现在持有两套列表钩子和 `Npcink_Cloud_Addon\Search\Native_Article_Search::public_matches`。旧 Toolbox 已加载原生类时让出对应钩子，仅用于配对升级；确认现场移除旧版再退役判断。`NPCINK_TOOLBOX_NATIVE_*_PILOT` 沿用开发配置名，不依赖插件。Toolbox 已移除两套搜索实现和资源，Daily 消费 Addon；旧 Addon 缺读取类时 Smart Ask 不新建任务和回执，已有轮询保留。Agent 的 Smart Ask 通知和 REST 入口仍依赖 Toolbox，不属于原生搜索。下文原试点安装与测试路径仅作历史参考。

两仓 `composer test:all`、PHPStan 通过。Addon 的 `tests/native-search-owner.php` 模拟独立与加载新版消费者时每类各一个处理器，旧类已加载或开发未开时各零个新增处理器。文章 95、媒体 48、列表 12 例及 JS 替身通过。签名模拟一次 start、一次搜索、一次 submit，丢回执不重发；撤权拒绝，空结果可提交、故障不冒充空集。无真实模型、费用、内容写入、重建或回执重放。Addon 翻译检查、67 文件打包校验通过。未验真实插件升级/停用/卸载、PC 浏览器、119、线上授权、真实扣费、CI、生产或人工验收。

`Npcink_Cloud_Native_Media_Transport` 仅允许 local/development、已验证站点、已启用知识交付、当前用户具有管理及媒体上传权限。`npcink_cloud_native_media_scope` 绑定 `lifecycle_scope()`，`items` 按附件 ID 指定 `source` 输入版本和 `sha256` 交付 JPEG 的摘要（[缩略图选择及旧授权兼容](media-inventory-scale.md)）。Cloud 另需匹配的独立媒体授权。无自动扩权，不因已有文章授权或管理员身份允许整库外发。手工试验许可只覆盖原清单。单独授权的开发机可按下文轮换清单，不改变普通站点默认行为。

- 文章正文索引仍只允许公开且无密码的文章。图片索引不要求关联文章；关联公开内容须可公开查看且当前用户可读，关联标准文章草稿、待审核或定时发布须可读且可编辑。附件本身也必须可读、可编辑、状态为 inherit。
- **任何非空 `post_password`（含字符串 `0`）一律排除**，包括父文章及附件；不看解锁 cookie。父对象私密、回收、缺失或不支持的状态同样排除。此规则针对 WP `post_parent`，不等于扫描文章正文中的所有图片引用。
- 复用签名上传及执行客户端，`internal/result_only/inline`，无重试或备用模型。固定 `media_surface=wordpress_native_media_v1`。不要将媒体请求交给会改写为 `public_site_content` 的文章同步通道。后台入口由 Toolbox 的开发试点开关控制，Addon 不另建入口。

验证：`php tests/behavior-native-media.php`、`composer run test:all`、`composer run stan`。模拟请求不代表本地站点已部署。

## 自动撤回（仅开发试点）

上传前、上传后提交索引前及查询返回时检查本地可见性与文件摘要。Addon 不自行触发上传。授权必须包含与 Cloud 一致的 `generation`（1–64 位 ASCII 字母、数字、下划线或连字符），重新授权必须换新值。管理员更新父对象或附件为不允许状态、删除前，按 `post_parent` 对已授权项同步发送一次签名 `withdraw`，只带 generation 和 `items`（附件 ID → 旧 JPEG 摘要），不读取图片。主机自动同步模式实际缩减授权时 Cloud 推进代次，旧快照只可刷新代号，须重新采集；手工模式不可用原代号重新扩权。

自动、显式及批量撤回开始时，先按 `scope + generation` 在本请求中停发，再写入不自动加载的独立拒绝标记。该代全部缩略图停止上传和提交索引，恢复文件或可见性不会解封。仍可继续撤回和只读 `fingerprint()`。重新授权必须使用新代号。

独立标记写入失败时，仅当宿主清单原值逐字节匹配时才以 CAS 增加 `upload_blocked_generation`，保留范围、代次及全部附件，不覆盖并发更新。该字段只阻止对应旧代交付，不是授权来源。若范围、代次和待撤回项仍匹配，仍尝试远端撤回；即使远端成功也报告本地失败，不能据此恢复交付。

**跨请求限制：** 数据库完全不可写、CAS 未命中或宿主覆盖停发字段时，不能仅靠本地状态保证其他进程停发。宿主每轮必须先完成 Cloud `media_host` reconcile，核实当前连接范围、授权代次及待交付附件 ID 与 JPEG 摘要，只交付本轮明确返回的缺失项。无法确认、状态冲突或存储异常时停止交付，不得直接重放旧清单或上轮结果。Addon 的 `deliver()` 不代替该宿主核验，也不自行发起 reconcile。

交付固定连接、范围、代次及附件双摘要。上传 JPEG 和提交索引前分别复核权限、清单、连接及持久化选项，避免请求缓存掩盖并发变更。两次请求使用同一连接快照；检查不能取消已经发出的请求，也不提供跨数据库和 HTTP 的原子性。

试点不新增队列、Cron 或重试。传输失败触发 `npcink_cloud_native_media_withdraw_failed`；非管理员修改、离线或绕过钩子的变更不能保证云端撤回。返回结果仍独立复核，不能把本地过滤当作已删库。

### 替换文件（隔离候选）

复用原生附件元数据通知（添加、更新、删除 `_wp_attached_file` 或 `_wp_attachment_metadata`）。同一请求结束时按附件合并检查，复核站点、授权代次、原摘要和用户权限。文件仍相同则不请求 Cloud；明确读到替换内容时只撤回旧缩略图摘要；文件不可读、数据库存在冲突或无法安全读取大图时停止投递，不把暂时失败当成删除。已有删除或可见性撤回优先。仅改 ALT 不触发文件检查。绕过 WordPress 直接覆盖磁盘文件、未触发元数据通知等不能保证及时撤回。

撤回会缩减 Cloud 授权，不等于允许重新上传。新增图片和替换后的新内容不能凭旧清单外发；恢复或扩大清单需要双方重新授权，不得沿用旧代次。不要复用仅允许公开内容的文章缓冲区来传未关联或草稿配图。验证见 `tests/behavior-native-media.php`。

## 开发机独立授权的增量核对

仅限已单独授权的本地站点。受信任的开发机定时任务以本地 WP-CLI 管理员身份调用 `fingerprint($id)`；这个方法只读并返回原文件和派生 JPEG 的摘要，不写清单、不上传。复用交付时同一套权限、父内容、路径及缩略图逻辑。文件哈希和类型未变时复用原摘要。不可解码、登记类型与字节不一致、超限或不可见则不入选。

由宿主通过管理通道把完整的附件 ID → JPEG 摘要快照交给 Cloud `media_host`，不提交原文件摘要。仅当远端显式开启 `host_sync_v1` 且连接范围、授权代次符合时才轮换；Cloud 删除过期项，返回缺失 ID 和幂等操作标识。宿主再核对 WP 旧清单、写入授权及用原 `deliver()` 重新核权上传。没有额外 REST 入口、插件 Cron、队列、索引库、模型或预算。部署或更换连接不能自动继承这份授权。后台 `available()` 只说明本地有清单，不证明远端可用。

### 受信宿主的本地候选快照（实施中）

先读[媒体生命周期收敛决策](decisions/media-lifecycle-consolidation-2026-12-22.md)。`Npcink_Cloud_Media_Inventory::snapshot()` 仅在独立授权的 WP-CLI 环境提供本地候选，不写清单、不上传、不改变 Cloud 的授权真相。先复核所有原授权项，再考虑新附件；最多 100 项是现有 Cloud 合同上限，不代表全库扫完。自动发现比手填许可严格：不接收草稿父级。`WP_Error` 时禁止提交替代清单，空对象才是已核实的空集合。返回的完整结果不得用于浏览器或日志；仅受信宿主提取代次、范围和 JPEG 摘要，原文件摘要不外发。未启用新调度。

宿主须严格检查 `prior_complete === true`、原清单各 ID、范围、代次和持久化摘要；`limit` 只表示新增发现窗口或容量到顶，不能用来推断旧项是否查全。候选保留共享父对象的首次观察，并对照数据库中的附件、父对象、授权和唯一文件绑定。`fingerprint()` 的可选引用参数仅供本地比对实际读取路径，不得写入快照、日志或外发。绑定缺失、重复或缓存仍指向旧文件时整轮中止，不推断为已删除。即使本地完整，也不证明 Cloud 与本地同代同清单，宿主须在替换前独立确认。不得将 `refresh` 当作已完成替换。

`snapshot(int $before_id = 0, array $recovery_ids = [])` 每轮优先检查全部原授权项，发现窗口为最新 100 个候选与更早的最多 101 个候选。`before_id` 是本轮传入的排他上界，`next_before_id` 为下次上界，0 表示回到首段。原授权不受游标影响，满额不挤掉旧项；只有存在空位时才纳入新项。宿主同轮复核与 `refresh` 重读须沿用同一上界，原有锁内完成对账和本地授权比对写入后才能保存进度。读错、无权限或对账失败不能推断历史项消失。游标不发送给 Cloud，不充当授权，也不能据它判定所有图片已入库。

授权清单比对成功且本地写入确认后，单个模型请求仍待确认不应阻止后续历史发现；该请求仍须保留阻塞标记，不得因此重试、计作完成或放宽预算。旧公开媒体的自动撤回见[独立撤回边界](site-knowledge-full-index-delivery.md#trusted-cli-step-for-pending-media-withdrawals)。

宿主丢失轮换响应时，可用 `recovery_ids` 补查已知的窗口外 ID。只允许最多 100 个唯一正整数（最大 2147483647），连续下标从 0 开始。顺序为原授权、补查、普通发现；补查不改变游标和容量。返回原序列供宿主核对，缺失或不一致即停止。补查项要核对数据库，合格却无法取指纹或容纳时整轮失败。补查不授予权限，不能用 `eligible()` 的单次结果证明可撤回。

## 编辑器复用原生检索（实施前决策）

基线 Addon c5d901c / Toolbox 2adfb4f7。原生媒体库经 Native_Media_Search → Native_Media_Transport 检索并复核文件和可见性；编辑器另走通用 media_library_search，远程文本后端可能拒绝。提取同一只读 ID 查询，保留管理、上传、逐附件、连接与范围授权，生产 REST 不应依赖 admin 页面加载。试点仍按原开关，不复用 AJAX nonce 为其他入口授权。无新索引、重试、写入或计费。测敏感输入、权限变化、一次请求、空结果和异常；回退先停用编辑器调用，再还原本基线。仅有新的检索范围阻塞再拆分。

### 本地候选（归档 a742689，尚未切换编辑器）

原生 AJAX 和可直接调用的 description_ids 共用筛查、一次 Transport::search 及结果复核；can_return 供组装候选后复核访问权。只在原有环境和授权下运行。离线 AJAX 48 例、列表 12 例及读取、撤权、未配对零请求检查通过。未验证实站或真实计费。Toolbox 2adfb4f7 的 image-candidates 要求 edit_posts，角色测试含作者和编辑，原生读取另需 manage_options 和 upload_files。未获角色范围决定前不接管编辑器，不放开托管调用，也不更改原生列表授权。
