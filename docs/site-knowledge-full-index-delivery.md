# Site Knowledge: initial and incremental delivery

## Current contract — 2026-12-24 candidate

Read the [retirement decision](decisions/knowledge-index-reuse-2026-12-23.md) before changing the writer. A verified administrator can start an authorized empty index or continue a budget-paused delivery. Start selects at most 10,000 published, password-free IDs, not bodies. Pages require a separate grant. One planned ID at a time shares `native_article_change.v1`, the existing Cron argument, revision fence and receipt checks with ordinary edits. Real edits and withdrawals replace planned IDs. A receipt must match the run and item accounting. Never infer a complete index from the absence of pending work.

Public text is the anonymous visitor projection, never stored editor content. No automatic comment import, full rebuild, site deletion, manual exclusion/restore, second text queue or fallback writer. The normal buffer now sends only eligible attachments; missing attachment cleanup still requires typed evidence and fresh absence checks. Historical intent is preserved, not re-executed. The CLI and media transport sections below describe the retained mechanisms, not permission to run them.

This does not create a local index job, queue, or independent schedule. Cloud continues to own queued execution, index lifecycle, vector storage, budget checks and pricing. This source contract does not establish deployment.

## Historical implementation and evidence — superseded for text and manual operations

`npcink-cloud-addon` delivers an administrator-requested `start` or `rebuild`
across the site's bounded public `post`, `page` and eligible image attachment
corpus. PDF/video and image download/OCR remain outside this delivery path.

The Addon remains a transport bridge:

- WordPress is the source-content owner and selects at most 10,000 published
  typed post/page/media identities for one explicit administrator action.
- New full cursors plan slices of four texts or one image. Only explicit `start` may combine unsent text slices (up to 20) through the existing
  `POST /v1/runtime/execute` contract.
- The administrator request only records one bounded local delivery cursor and
  schedules the existing Site Knowledge flush hook. Each Cron invocation sends
  or polls at most one Cloud batch, so a large corpus does not hold the
  administrator HTTP request open across many Cloud calls. The final encoded request is still checked before sending.
- A rebuild's first batch uses `sync_mode=rebuild` with empty `post_ids`, so
  Cloud clears the site's previous index before indexing that batch. Remaining
  batches use `sync_mode=refresh`.
- Each batch has a stable idempotency key. The full cursor records selected
  typed public IDs, current batch, bounded attempts, an optional Cloud run ID,
  and a bounded poll generation. The same maintenance option also retains
  immutable in-flight delivery payloads and scoped administrator intents. Once an exact run ID is persisted, the body snapshot is released while its key, fingerprint and run identity remain for writer fencing; lost responses retain exact payloads for replay. One Cloud run may be polled at most 120 times before
  consuming a delivery attempt; three exhausted attempts block the cursor.
  This does not create a local index job, queue, scheduler truth, workflow
  runtime, or vector truth.
- A second start, rebuild, delete, or automatic maintenance request cannot
  overwrite an active full-index cursor. Ordinary content changes remain in the
  existing bounded change buffer and are scheduled again after the full-index
  delivery completes.
- Cursor advancement and deletion are conditional on the exact version read by
  the Cron callback, preventing an older overlapping callback from mutating a
  newer administrator request.
- Post/page bodies use `wordpress_public_text_bytes.v3`, capped at 48,000 UTF-8 bytes after anonymous visibility filtering. Evidence records projected byte/character counts and truncation, not fidelity to source formatting. Public links, contacts, numbers and tutorial assignments in visitor-visible text are not masked. The canonical permalink remains a separate field. Comments and image descriptions retain their existing minimization and 1,800-byte limit. No access to author profile fields or hidden content is granted. See [decision and rollback](native-article-incremental-delivery.md).

Cloud continues to own queued execution, index lifecycle, vector storage,
embedding execution, freshness, and diagnostics. Every request remains
`suggestion_only` and cannot write WordPress content.

## Customer machine load budget

### 新增投递路径的资源评审

- 先列出谁承担成本：访客请求、编辑保存、后台展示还是后台任务。前台与编辑路径只做必要的本地判断与有界记录；不要同步遍历正文或等待 Cloud。
- 同时测首批和峰值：记录首次调度延迟、单轮访客请求数、响应字节、重试次数和完成轮数。区分访客读取与 Cloud 请求，明确样本规模、类型及缓存条件。不能以平均速度掩盖某一轮的集中负载。
- 正常、慢响应、REST 不可用、恢复四种路径都要证明能继续且不漏不重。只调整未尝试的工作，保留回执身份。节流不靠占住 PHP 进程等待，也不因打开进度页加速。
- 数值预算见下文。调整时一并更新回归样本与权衡说明；[复盘](site-knowledge-retrospective-2026-12-21.md)中的单次测量不是所有站点的承诺。

### Delivery limits and observations

- Save hooks buffer changes, never render pages. When full, use ID-only queries
  to find evictable edits instead of loading up to 500 bodies. Full planning
  requests IDs and attachment parent IDs only. Check actual public eligibility
  again at delivery; selection is not permission.
- Except for adaptive `start`, the next successful non-final full batch or ordinary remainder is scheduled
  60 seconds later. WP-Cron may run later. This is a scheduling interval, not
  a global lock or a guaranteed time limit. No sleeping PHP worker. Receipt
  polling, failure backoff, explicit resumption and withdrawals remain separate.
- Enabling delivery is not a start request. An explicit `start` makes the first
  event due immediately (no inline visitor reads). Core can spawn Cron at shutdown;
  traffic, Cron configuration and locks can delay it. An ordinary `refresh` can
  become searchable after Cloud commits that batch, not merely after submission.
  Automatic maintenance publishes only at completion. No readiness is inferred
  from a receipt or a count. Rebuild still requires separate confirmation.
- Start tries up to 12 consecutive same-type texts in one anonymous collection,
  rising to 20 after two fast reads (<350 ms and <300,000 encoded bytes).
  Fast reads target 10 seconds until next batch or first receipt check; moderate
  reads target 25 seconds until next batch. At 800 ms, 512 KiB response,
  incomplete data, >600,000 encoded bytes or fallback, keep only the first
  slice and target 60 seconds. Slow submissions (>=2 seconds), retries and
  repeated polls also slow subsequent batches. No extra benchmark requests.
  Pin merged slices before sending; retries never regroup attempted IDs.
  The initial batch count can grow or shrink. Progress uses items in confirmed
  batches divided by planned items, not the number of batches.
- Start uses the most recently modified public content first, without a picker
  or a separate candidate query. Existing exclusions still apply.
- On an unavailable REST route, a new start window or a buffered edit attempts
  just the first page. Persist the split before submission, keep the tail in
  order, and recheck edits after sending. Fixed rebuilds and already attempted
  windows never change shape. A normal visible admin Heartbeat gives Core a
  chance to dispatch due Cron events. After two minutes overdue the status
  explains the wait, without spawning Cron, speeding up Heartbeat or polling Cloud.
- One anonymous request has a three-second timeout and a 1 MiB response cap.
  Never expand a REST-denied group larger than four into individual pages.
  Existing cursors keep their batch identities. Oversized legacy/caller groups
  may fail closed and require a smaller new selection, not silent truncation.
  Native article delivery stops after one non-withdrawal per callback.
- In a 200-post, single-type REST-denied fixture the first full callback went
  from 208 visitor requests to 2; buffered edits went from 52 to 4 (including
  the post-send recheck). Not global maxima: mixed routes, oversized responses,
  comments and Cloud traffic differ. Small slices trade more total batch calls
  and longer rebuilds for lower peaks. Ordinary edits remain buffered during
  a full operation. Prefer incremental refresh over unnecessary rebuilds.
- Roll back by pausing delivery and draining or reconciling outstanding receipts
  before reverting the pacing commit. Never renumber an active cursor.

## Anonymous WordPress delivery (candidate based on `23e9e43`)

- The installed official AI plugin 1.6.0 `Read_Content_Bodies` runs `the_content`
  with the caller's privileges. It is not an anonymous reader. WordPress Core's
  posts, pages, comments and media collections render `context=view` in a
  separate same-origin HTTPS request without login cookies, auth headers or
  redirects. Request only the selected IDs (25 per read); bisect oversized
  responses only within a four-item slice. No loopback on save, admin searches or full-index planning.
- This replaces delivery of database text and administrator-derived excerpts,
  including ordinary edits, full batches, restore and Toolbox refresh. The
  posted text/hash from Toolbox is not proof of guest access. Use guest titles,
  body, link, embedded terms and comment content. Generate excerpts only from
  the cleaned body: Core's automatic excerpt can flatten hidden markup. Do not
  send an auto-caption for attachments with no explicit caption. Separate visual
  evidence, user-invoked editing and the development media grant remain distinct.
- For posts and pages only, REST 401/403/404/405/410 permits one anonymous
  same-origin HTTPS GET per selected permalink. Like Toolkit's public-page
  reader, a request-specific marker identifies exactly one singular main-loop
  `the_content` output in the returned HTML. No new endpoint, administrator
  rendering or theme selector. A page title may include the site name; terms
  are not inferred. Missing, duplicate or stale markers (including stripped
  comments or cached pages), multipage output and empty bodies fail closed.
  A successful REST response with a missing/protected row, a redirect, timeout,
  TLS failure, 429 or 5xx is **not** a reason to try another path. Comments
  and attachment metadata still require anonymous REST; if required by a
  batch, their absence blocks that batch. Large sites should prefer REST for
  batched reads. Reverting the fallback commit restores REST-only collection.
- Anonymous REST visibility is not a simulation of all theme CSS or JavaScript.
  Membership restrictions must also apply to Core REST. Sites without same-origin
  HTTPS, DOM or a working loopback cannot substitute
  database text. Unavailable, protected and mismatched rows stop collection;
  they are not delete evidence. Custom types without a verified route have no
  fallback. A later batch failing cannot undo earlier accepted rebuild batches.
- Ordinary buffer writes compare the exact serialized snapshot; inserts cannot
  overwrite a simultaneous writer. Prefer withdrawals on overflow. Keep the
  existing 500/200 bounds and report dropped changes when capacity is exhausted.
  Reclaim stopped native refresh markers under pressure without retrying paid
  work or evicting the current owner. Old snapshots that no longer match the
  guest view are not replayed; unresolved writers require receipt reconciliation.
- Regression: `php tests/behavior-site-knowledge-change-bridge.php`, plus
  `tests/integration/site-knowledge-mysql.php` on a disposable MySQL 8.4 site.
  Before rollout verify real site TLS, guest-vs-member output and Cloud receipts.
  No historical purge or automatic rebuild. On rollback pause delivery first,
  preserve receipts and restore the prior package; do not restart raw delivery.
  Reopen the reader choice only on an upstream anonymous contract or a concrete
  site failure, not by adding theme-specific parsers.

## Refresh replacement and explicit withdrawal (2026-10-28 candidate)

Ordinary refresh sends prepared public sources for replacement. An omitted
manifest is not deletion evidence. The paired Cloud safety candidate preserves
old rows when collection, quota, embedding or processing limits prevent a
replacement. Explicit rebuild remains destructive; it is not an atomic backup.

On refresh the bridge re-reads each selected post/page. Missing, private,
password-protected or otherwise non-public sources produce bounded
`withdrawn_post_ids`; public sources missing from the collected batch fail
before dispatch. These markers use the existing signed sync transport, not
WordPress write authorization. The legacy `post_ids` selector is retained for
older Cloud installations. A post withdrawal retains the existing legacy scope
(post/page root and associated comments); media uses its separate typed lane.

Comment hooks retain at most 200 comment identities and SHA-256 content/state
revisions beside parent IDs in the existing change-buffer option. No comment
plaintext, author or email is stored in that buffer. Before dispatch the bridge
re-reads each comment: approved public content is sanitized and capped at 1,800
UTF-8 bytes; missing/unapproved comments produce exact `withdrawn_comment_ids`.
A parent mismatch fails collection. The revision participates in the existing
in-flight fingerprint, so a new comment change cannot be acknowledged by an
older payload. A normal edit batch contains at most four parents and 25 comment changes. Only matching sent revisions are acknowledged; later revisions and unsent identities keep their parent buffered.
Overflow uses the existing `dropped_count` attention diagnostic; this bounded
bridge does not guarantee lossless capture under overflow or durable-storage limits.
Comment and post withdrawals are excluded from a split pure-media payload.

Migration order for this specific semantic change is **Addon first, then Cloud**.
Install the explicit-withdrawal producer before enabling preserve-on-omission
Cloud semantics. Other signed producers must also migrate legitimate withdrawals
to explicit delete/withdrawal markers; older producers can still update public
content, but omission no longer withdraws it. These are candidate source
contracts until merged/runtime evidence is recorded, not a production receipt.
No new option, queue, scheduler, ability or WordPress content write is introduced.

## Ordinary delivery recovery after repeated failures

Ordinary change delivery keeps at most 500 post/media IDs and 200 comment
identities. After three fast failures, it retains the latest buffered IDs,
comment revisions and delivery identity instead of dropping the attempted batch.
It rotates that batch behind later work and schedules one recovery attempt per
hour. The persisted `retry_after` deadline is checked before delivery: new edits,
reconciliation or an early callback cannot turn the cooldown into a hot loop.
Failure renews the hourly deadline and keeps the fast-attempt count capped at
three. A successful accepted batch clears its cooldown and starts normal delivery
for the remainder; its uncertain unchanged payload keeps the existing replay key.

This uses the existing buffer option and single flush hook, not another queue
or scheduler. Consent and verified credentials still gate ordinary delivery;
turning delivery off pauses this work, and re-enabling resumes it subject to the
remaining cooldown. Pending source cleanup retains its separate higher-priority
path. Manual full-index operations keep their existing three-failure blocked
state; this change does not automatically restart a destructive rebuild.

Retries reread current public sources. They do not store additional body text,
restore notifications already discarded by older versions, recover overflow,
or prove that an accepted Cloud run eventually succeeded. The existing durable
writer/storage limits and diagnostic errors remain authoritative. Recovery still
requires WordPress Cron execution; a published-post scan alone cannot rediscover
an already-deleted comment or a notification before its saved cursor.

## Automatic reconciliation cursor

The hourly change scan enumerates at most 50 published candidates in ascending
`(post_modified_gmt, ID)` order. A missing cursor starts at the oldest
candidate; a recent successful delivery is not evidence that earlier content
was covered. Existing cursors remain authoritative and are never reset by
initialization. An empty scan records its execution without inventing a
watermark from the delivery clock.

Reconciliation uses only spare capacity in the existing 500-ID buffer. It
stops before the first new ID that cannot fit, preserves pending live changes
and retry attempts, and advances only through retained candidates. This scan
does not establish Cloud coverage: actual document/chunk evidence is required.
It does not recover arbitrary holes before an existing cursor or replace the
separately authorized article/full-content refresh paths. Initial catch-up may
re-send already covered content and require many natural hourly invocations.


## 有界内容选择、排除与恢复

站长从现有知识库状态卡的折叠「选择知识库内容」提交 1–100 项公开内容；
只有 `manage_options`、原 admin-post nonce、当前 credential/site scope 和准确
`EXCLUDE` / `RESTORE` 确认词均匹配才记录操作。原 handler 负责权限与 nonce，
Admin Actions 严格解析选择集。数量先于去重检查，不截断，不把空列表扩成全站删除。
记录请求不发 Cloud HTTP，页面渲染也不发 Cloud HTTP。健康态隐藏 Sync；失败恢复仍
沿原入口。选择器当前只显示前 100 个本地候选，不能据此声称支持完整媒体库管理。

持久身份为 `(sha256(base_url|site_id|key_id), source_type, source_id)`：
`post`、`page` 保留真实 WP 类型，`media` 对应图片 attachment。`text` 仅是容量桶，
不是 source 类型；评论按父 post/page 关联恢复，不提供独立评论写入选择器。
切换凭据不会移动或删除旧命名空间。断开连接和 cleanup 保留未决的既有 maintenance
option；其中没有复制 Cloud secret。WordPress 正文、附件文件及 metadata 均不修改。

状态与条件：

| 本地意图状态 | 自动 producer | 解除条件 |
| --- | --- | --- |
| `pending_delete` | 收集、buffer、full/reconcile 及最终派发均抑制 | D0/所需 C1 成功，旧 writer 全部获正面终态证据，fresh typed root/关联评论的 document 和 stored chunks 全 0 |
| `excluded` | 持续抑制 | 管理员对同一 typed 集合明确请求恢复 |
| `restore_pending` | 仅该批准的 restore attempt 可绕过，其余 producer 继续抑制 | 实际 refresh run 成功、完整结果无 failed/skipped/quota 项、每个批准输入 accepted/indexed 或 unchanged、新鲜 public document/chunks 成立，并满足已批准评论关联数 |
| blocked 操作 | 对应 source 保持 pending 抑制 | 不以超时、空 buffer 或 aggregate usage 自动解除 |

所有 mutation producer（普通 buffer、article refresh、Toolbox/public facade、
full/reconcile 和图片事件）共用原 `MAINTENANCE_OPTION` 的 serialized SQL CAS owner。
收集时过滤不能替代最终派发检查。派发前保存不可变 payload、fingerprint、key 和 owner；
并发请求能登记 pending 并保留这次旧 writer；已进入 sending 的 owner 不能被抹去或接管。确定尚未发送的
owner 可标 `not_sent`；HTTP timeout、响应解析失败、任意 4xx 都不能据此取消 pending。
发送后保存失败或进程消失的 owner 保守阻断，不借 lease 自动断言无旧 writer。

2026-11-16 回执恢复候选（Cloud → Addon；未证明生产安装）：保存回执和确定未发出
的 owner 释放，最多进行 4 次 fresh-state CAS 合并；失败 CAS 失效本请求 option cache，
只修改同 token/scope/key/fingerprint 的派发项，保留并发 pending 意图。重试耗尽返回
`cloud_site_knowledge_receipt_not_saved`，不再把 Cloud 成功当作本地保存成功。
新 owner 先持久化为 `phase=preparing`，发送前必须再以完整旧 envelope CAS 转为
`phase=sending`。后续 Cron/派发可 CAS 取消同一 preparing token 为 `not_sent`：
即使旧 PHP 进程恢复，其准备→发送 CAS 也必然失败，不能再执行 HTTP。这也覆盖
发送前进程退出和已知未发送释放的 4 次 CAS 全部失败。旧版无 phase 的 owner 按
可能已发送处理，不能依此取消。派发前安排既有 Cron 回调；后续 Cron/派发对已发送
及旧版 owner 先用签名
`GET /v1/runs/by-idempotency/{key}` 找回当前站点既有 run，再读取 run 并核对下文
完整 writer 身份及正常 executor 终态，才补存 run_id 并释放 owner。不重新执行或
POST replay，不新增队列或设置页恢复控制台。请求仍在执行、任意记录缺失、身份不符、
权限/网络错误、旧 Cloud 不支持接口及非可信终态均保持 owner/原 payload，不按时间解锁。
查询不到也不能证明旧 PHP 请求不会再发送。旧凭据命名空间不能由新凭据解锁。
确定性回归见 `tests/behavior-site-knowledge-receipt-recovery.php`；真实 MySQL/cache、
进程中断和跨仓证据必须独立记录，隔离 fixture 通过不替代它们。
漏检原因、当日验证台账和保留窗口见[回执恢复复盘](site-knowledge-receipt-recovery-retrospective-2026-11-16.md)；
后续修改遵循[跨系统回执验收要求](verification-evidence-standard.md#跨系统回执与中断恢复验收)。

### D0、C1 与 Cloud writer 证据

同批准 operation O、规范 typed 集合 S 首次删除使用稳定 D0。若批准时存在已派发
producer，则等待其所有真实 writer 终态，再按排序 `(run_id, terminal_status)` 集合 T
派发至多一个 distinct C1。D0/C1/restore 的 key 独立，C1 失去响应只重放原 key/payload，
不会用 D0 的已缓存成功，也不生成 C2。已知 run 优先读取；未知 run ID 保留原 payload
并以原 key 恢复身份。每轮最多核对 4 个旧 writer，正面证据进入同一 CAS 进度；超过
120 轮只标 blocked，run ID、原请求与抑制均保留。

writer 证据逐项匹配当前 site、run、ability、contract、idempotency key，且必须具有
`execution_kind=knowledge`、`provider_id=site_knowledge`、
`model_id=site-knowledge-managed`、`instance_id=cloud-runtime` 和有效 finished_at。
成功必须没有 error_code。失败只接受冻结 Cloud 821/66 中正常 executor unwind 来源：
`source_items_invalid`、`source_identity_conflict`、`source_selector_conflict`、
`zilliz_probe_failed`、`zilliz_delete_failed`、`zilliz_upsert_failed`、
`embedding_provider_missing`、`embedding_budget_context_missing`、`embedding_invalid`、
`embedding_dimension_mismatch`（均为 `site_knowledge.` 前缀）。失败可能已部分写入，
仍需 C1。operator stale failure、auto-fail、cancel、其它未知失败不构成 writer fence。
这不是对任意 succeeded/failed 的泛化，也不依赖 fixture 进程 join 作为产品条件。

升级前已配置、却没有可追溯派发记录的旧安装保持 `legacy_writer_identity_unknown`；
旧 flat full cursor 同样保留。未配置且空状态时建立 coverage 起点用于之后完整登记
本安装的派发；它不会追溯证明旧 Cloud worker 已结束。没有自动清除此未知标记的 UI，
也没有新增 Cloud run 枚举接口。本地 fixture 能演练可追溯的新链路，不能把旧安装
blocked 写成完成。

### 图片、full 与恢复结果

图片来自真实 attachment：允许 JPEG/PNG/WebP/GIF/AVIF，attachment 非 trash/private，
实际 parent 是公开无密码的 post/page。`inherit` 和文章里出现 URL 不能单独证明公开；
无 parent 的图片本批保守不选。发送真实 url/title/alt/caption/description/modified_gmt
及稳定 metadata fingerprint；无可索引文本则拒绝，不造 visual_summary、不抓图、不 OCR。

full 使用同一 typed cursor，总上限 10,000、初始切片最多 4 篇正文或 1 张图片，仅管理员明确开始的非破坏性 start 可按匿名读取表现合并未发送的同类型正文至最多 20 篇；post/page 批次之后发送图片
批次，首次 rebuild 清理后仍会交付合格图片。图片不进入 wire post_ids，恢复图片发送
pure media_items refresh，避免清理父文章。普通混合 buffer 也先拆纯图片，再投递文字。
post/page 恢复读取 Cloud comments_enabled，按当前公开批准评论的真实父关联生成内容；
不发送作者/email。公开性变化、评论配置变化、配额/失败/结果丢失均保持 restore_pending。
fresh presence 只证明 relational_index；必须独立以真实 backend 执行测试证明 vector，
不能声称 SQL+vector 跨库原子事务。usage 始终只展示容量，不决定 source 是否消失。

### 运行寿命与内存预算

`npcink_cloud_addon_site_knowledge_maintenance_cursor` 是交付状态信封的兼容存储名，
不只是游标。断开保留信封中的待恢复回执，卸载删除整个信封；独立的对账游标在两种操作中都清理。

仍是一个既有 option/CAS，没有新队列、锁、表或框架。每次 JSON payload 上限 900,000
字节，整个 serialized maintenance envelope 上限 4,194,304 字节；包含 full cursor、
8 个以内 credential scopes、每 scope 最多 500 个 source/dispatch 和 100 个未决意图。
新增 scope 撞到 8 个上限时，最多用同一次 CAS 替换一个已知仅有媒体对账游标的旧
scope；以后重连旧 scope 只需从头扫描。只有明确从新安装开始记录且三类记录
（source、operation、dispatch）均为空的扫描位置可回收。任何 owner、旧版全量
游标、未知字段、排除标记、意图、回执或 producer generation 都不作为可回收状态。
没有安全候选时仍保留原记录并返回 `durability_full`；没有 TTL，也不会创建第 9 个 scope。
达到 400 条派发或 2 MiB 压力后，每次最多核对 8 个 producer：只有 Cloud 正面 writer
终态或确证 not_sent 且没有 active/blocked 操作引用、没有当前 full 请求引用才退休。
unknown/inflight 不按时间清除；总预算满时拒绝新发、保留已有证据。

操作完成后立即删除其正文 payload 快照，保留 key/fingerprint/run 最小证据和 tombstone；
下一次管理员请求在同一 CAS 中退休已完成意图及其 attempt。退休本身不改变 producer
确定性键，同 payload 再发仍由 Cloud replay，不能由退休制造新执行。只有明确完成
restore 才更新 producer_generation，防止后来自动更新复用删除前的旧成功结果。

本地确定性回归覆盖 521 次真实 fixture producer 调用、105 轮排除/恢复、未知 writer
与 active 引用保留、相同 retired key replay 和 700 KB payload 的总字节压力。其 SQL CAS
与 Cloud HTTP 均使用隔离 double；它们不是 MySQL、PG/Redis/vector 或真实浏览器证据。
24 项跨系统验收仍必须由 parent 对冻结候选执行，未执行项统一记 NOT_RUN。

新 full cursor 的 claim 与 pending/restore_pending 检查属于同一个 raw serialized CAS；
存在未决 source 时不先拍一个遗漏该 source 的新 full 快照。反向也一样：已有未决 full
cursor 时暂不接受 restore，先完成原 full delivery，避免稍后的全站 clear 抹掉已恢复项。

## Full-body projection rollout (2026-10-30 local candidate)

Deploy the Cloud reader for `wordpress_public_text_bytes.v2` before enabling
this Addon producer. The v1 excerpt reader remains compatible. The field name
`content_excerpt` is retained on the wire; v2 carries a bounded body, not an
assertion that every WordPress article fits. No index or model migration is
triggered by installing this code. Existing sources need ordinary refresh.

Full-index planning stores typed IDs, not a second content snapshot. Dispatch
re-reads public state and enforces the final 900,000-byte limit. If many articles
grow after planning, or comments/envelope exceed the reserved space, delivery
fails visibly with the existing bounded retry/blocked state; it does not send
an oversized request or acknowledge omitted sources. A new explicit full
operation can plan a fresh manifest after the old operation is resolved.
Large restore selections also retain the existing payload/durability guard.
Rebuild is still explicitly destructive; prefer refresh for safe replacement.

Local behavior covers 605 Chinese long bodies through bounded batches,
late tail facts, UTF-8 boundaries, explicit partial delivery, accepted-run body
compaction, and exact lost-response replay retention. This is local evidence,
not CI, M4, production or customer relevance acceptance.


## Missing attachment withdrawal (2026-11-10 candidate)

WordPress remains the only source of attachment existence. After successful
permanent deletion, the `deleted_post` hook checks `post_type=attachment` and
persists an internal typed `withdraw_media` operation before any HTTP. The
pre-delete event is insufficient evidence. This internal action is not added
to the public administrator exclude/restore selector and creates no new UI,
queue, table, scheduler or consent switch.

The existing hourly reconciliation callback also reads one Cloud media identity
page of at most 100 IDs. It queries WordPress SQL for those exact attachment IDs,
bypassing object cache. Every existing attachment is retained regardless of file
availability, parent, publication status or indexing eligibility. A same-ID
post/page does not preserve an obsolete *media* identity, and typed deletion
must preserve its text index. A complete Cloud page is not a whole-site snapshot
or deletion authority; local SQL absence supplies that authority.

The cursor is credential-scoped in the existing CAS envelope and advances only
after the missing IDs are durably retained. The last page resets it to zero.
A lost deletion event is therefore repaired in a later pass, including Cloud
orphan SQL chunks. SQL errors, partial/old/unsupported Cloud responses and
credential changes fail closed; errors remain in the existing health projection.
The scan reads no pixels and calls no model. `media_cleanup_error` independently
projects scan/withdrawal failure when an article delivery error also exists;
cleanup never updates article delivery counters or clears an article failure. Disabled delivery makes no new
automatic reconciliation request. A complete pass takes multiple hourly
callbacks for more than 100 indexed media identities and depends on WP-Cron
execution; this is not an immediate whole-site cleanup guarantee.

### Trusted CLI step for pending media withdrawals

`Npcink_Cloud_Site_Knowledge_Change_Bridge::process_media_withdrawal()`
lets an existing trusted host advance at most one pending media withdrawal or
recover its dispatch owner. It requires WP-CLI, an administrator and a verified
connection. The host must separately bind the site, scope, role and lock. This
is not a command for users, a new scanner or a fixed historical ID allowlist.
It does not run a general flush, schedule a wake-up, reconcile all sources,
resume paused backfills or upload images. Native thumbnail authorization and
public media cleanup are separate: a missing local file or an ineligible parent
alone is not SQL evidence of permanent attachment deletion.

A true return reports a persisted step, including a failed attempt; it is not
a Cloud deletion receipt. False can also mean busy, unauthorized or a lost
compare-and-swap. Do not clear state based on either return value. Keep the
existing poll cap, source locks and typed presence requirements. Both the
original automatic callback and this CLI entry look up an uncertain producer
by its existing idempotency key; neither resubmits the producer to unblock a
media withdrawal. This does not prohibit a same-key retry of the deletion
itself after rechecking SQL absence.

Already-pending cleanup survives a later delivery-consent shutdown. Bootstrap
retains or recreates its existing single flush wakeup without HTTP, while the
hourly scan and ordinary uploads remain disabled. Only pending operations in
the current verified credential scope may advance. Completed/blocked operations
and other sites do not keep Cron awake. Pending restores pause without spending
the poll budget or blocking later cleanup; explicitly enabling delivery wakes
them again. Existing retry bounds and unresolved-failure visibility still apply.

Automatic withdrawal reuses immutable dispatch identities, pending source
suppression, D0 deletion, known-writer terminal evidence, compensation and fresh
typed relational presence checks. Current attachment absence is rechecked before
advancement; a newly registered image producer is rejected if its attachment has
already vanished from SQL. Completed withdrawal removes temporary suppression
and changes `producer_generation`, allowing a genuinely reintroduced attachment
to be delivered later. User-requested exclusion semantics remain unchanged.

For upgraded installations, `legacy_unknown` remains recorded. Automatic source
repair fences known writers, confirms current cleanup and rescans on later
passes; an untracked historical writer can temporarily reintroduce a row until
that next pass. It cannot promise permanent exclusion or prove all historical
writers ended. Explicit user exclusion retains its stronger unknown-writer
block. This is a bounded eventual repair exception to that stronger exclusion
guarantee, not a way to clear the unknown flag.

For automatic withdrawal only, a failed writer record with matching run,
site, idempotency key, contract and executor identifiers can proceed to
compensation even when its exit cannot be verified. Such records are retained
separately from verified terminal writers. Transport errors, mismatched
receipts and running writers still stop advancement. If a late write is
observed after compensation, the next attempt uses a new delete identity
within the existing poll limit; fresh typed absence is required to complete.
After completion, the existing hourly scan can repair another late write.
Explicit exclusions still require verified exit.

If an attachment reappears during an unresolved withdrawal, deletion stops and
keeps the source pending rather than deciding what restoration should mean.
The existing poll cap eventually blocks it with a visible error; unrelated
article deliveries remain operational and cannot hide that error. Resolving
such a restoration race remains a support operation; no automatic restore
engine is introduced. The ordinary failure retry and durability budgets apply.

Local evidence: Cloud typed/source-evidence tests (163 passed); Addon SQL/HTTP
fixtures cover missed events, 205 IDs across three pages, read failures,
malformed responses, credential changes, late known and unknown writers,
reappearing attachments and producer guards. A read-only check against the
current Local MySQL source confirmed 69 Cloud-only identities missing and two
matching attachments retained, with zero mutations. These observations are
not M4 acceptance, historical data cleanup, production or customer acceptance.
Cloud must be rolled out first; its new page field is required by this consumer.


## Private-origin image source transport (2026-11-11)

For eligible public attachments whose origin is HTTP, `.local`, localhost,
`.internal`, or a literal private/reserved IP, the dispatch boundary uploads
actual image bytes through the existing site-scoped `POST /v1/runtime/media/uploads`
endpoint and adds `source_artifact_id` to the media manifest. The original URL
and semantic media fingerprint remain unchanged. Public HTTPS sources retain
the existing Cloud fetch path; this is not a DNS reachability guarantee.

The upload reads only regular files contained in WordPress uploads, at most
8 MiB and 16 million pixels, with exact JPEG/PNG/WebP MIME agreement. It runs
only after public eligibility and delivery suppression checks, never from a
metadata read, editor hook, or page render. Invalid/unavailable local bytes or
failed uploads stop dispatch; they do not fall back to metadata-only indexing.
Cloud's private-network fetch prohibition remains intact.

A transient cache holds only the artifact ID/expiry, scoped to connection and
file checksum, and expires before Cloud's 30-minute source TTL. No source bytes
or local paths enter persistent delivery state. The existing durable dispatch
stores the exact artifact-bearing body and its semantic fingerprint before the
sync request. Ordinary delivery retries and explicit exclusion fences may replay that exact
body/key subject to current visibility and consent, even after cache loss or
expiry. Automatic media withdrawal uses read-only recovery instead. Neither
path mints another writer to replace an uncertain one. Accepted run IDs remain deduplicated.

A successful transport receipt means Cloud accepted the request, not that its
worker indexed the image. Validate final run status and exact media fingerprint
using Cloud evidence. This change does not add completion polling to ordinary
buffer delivery, an indefinite retry guarantee, or a new local queue.
