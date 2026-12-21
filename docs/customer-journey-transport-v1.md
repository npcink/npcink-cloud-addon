# Customer Journey Transport v1

> **已退役 · 2026-12-21。下文为历史设计，命令和端点不再有效。**
> 普通文本、编辑批注与旧标题/摘要/改写键无交集。119 只读检查时旅程缓冲、待匹配记录、专属反馈缓冲均为零；不代表所有环境为空。移除捕获、保存猜测、定时发送、摘要和专用冒烟工具，保留显式数据清理、一般监测、独立 Agent 反馈、回执以及用户实际确认与保存。不得以一次成功响应推断采用。旧 Provider 验证只检查受控调用与实际保存，不再报告旧关联结果。
> 恢复参考 `342f04c:includes/` 与同提交 tests、scripts；仅有经同意的实际采纳信号和明确使用目的才重开。若有存量待发送，先停止切换，核对授权与数据处置，不能自动补传。需和 Cloud `343856fb` 对照恢复两端及隐私测试，不重建写作任务。


## 2026-12-21 · Legacy feedback boundary

The native text model no longer creates a journey session or calls generation,
failure or quality capture. Its only keys (`text_generation`, `editorial_notes`)
matched neither legacy allowlist (`title_generation`, `content_summary`,
`content_rewrite`), so these calls could not start a pending record. Do not
infer an old key from a prompt or equate a response with adoption. Run IDs,
errors, receipt recovery and WordPress review remain independent.

The contract below describes legacy records, not evidence of live generation.
`smoke-editor-native-feedback.php` injects an old key directly. Preserve pending
save/expiry hooks, deletion, consent, buffered delivery and signed summary reads.
Cloud still consumes quality records in Admin usage statistics. Retire those
separately only after checking pending data, independent producers and readers.
Reopen generation telemetry only for a verified native adoption signal. Compare
`992c9cc:includes/class-cloud-wordpress-ai-text-model.php` for rollback; test
standard text, editorial, errors and existing pending saves independently.

## Purpose

The Cloud Addon records a minimal customer journey signal so pre-user and
invited-user acceptance failures can be diagnosed without asking non-technical
users for precise technical reports.

This transport is enabled only when verified Cloud settings have explicit
WordPress-local monitoring consent. It reuses the existing hourly observability
Cron hook and creates no scheduler, analytics dashboard, audit history, or
product-control truth.

## Closed Contract

The Addon emits `customer_journey_event.v1` only for the supported WordPress AI
editor journeys: title generation, summary generation, rewrite, and save. The
supported steps are `started`, `succeeded`, `failed`, `retried`, `accepted`,
and `abandoned`.

Allowed event fields are limited to:

- opaque event and rotating session identifiers;
- an optional operator-declared opaque cohort id;
- fixed surface, journey, and step values;
- UTC occurrence time and bounded duration;
- optional Cloud run id;
- bounded error category and machine error code.

Events must never include prompt text, source or generated content, post id,
user id, email, URL, DOM state, arbitrary exception messages, credentials, or
headers. Post and actor context are used only in a local keyed hash that rotates
every 30 minutes; raw values are not retained in the journey buffer.

For an explicitly controlled experiment, the local operator may optionally set
`NPCINK_CLOUD_ADDON_CUSTOMER_JOURNEY_COHORT_ID` in WordPress configuration.
This field is not required for normal production operation: Cloud assigns every
event to the authenticated WordPress site, and ordinary production operators
should leave the cohort unset.
The value must be an opaque 1-64 character identifier containing only letters,
digits, `.`, `_`, `:`, or `-`. It must not contain a person, account, site,
article, or prompt identifier. Invalid values fail closed and are omitted. The
constant is read at capture time, is not copied into an Addon setting, and
should be removed when the observation window closes.

Example experiment-only Local commands:

```bash
wp config set NPCINK_CLOUD_ADDON_CUSTOMER_JOURNEY_COHORT_ID human-value-20260819
wp config delete NPCINK_CLOUD_ADDON_CUSTOMER_JOURNEY_COHORT_ID
```

## Delivery and Query

The local option buffer is capped at 200 events. Each best-effort flush takes
the oldest 50 events and normally sends them in one signed request to
`POST /v1/customer-journey/events`. Each request uses a content-addressed
idempotency key for exactly the events it sends.

Only HTTP 400 with `customer_journey.run_reference_invalid` starts recovery:
Cloud checks the Run references before storing any event in the rejected batch.
The Addon bisects that batch, tries the older half first, and removes a rejected
event only when the same response is returned for that event alone and it has a
Run reference. It does not rewrite the reference or relax Cloud's authenticated
site check. Every flush is capped at eight requests, including the first one.
Unsent events are left for the next scheduled flush. A partial acknowledgement
removes only the accepted prefix and ends the flush. Any other failure, including
timeout, rate limiting, authentication or a different validation error, stops
the flush and retains every event not already acknowledged or rejected alone.

`local:journey:inspect` exposes the last and cumulative recovery counters so an
operator can distinguish this bounded cleanup from a normal upload failure.
`sent_count` and `total_sent` count Cloud-acknowledged events (including Cloud
duplicates), even if a later sub-batch fails. Confirmed invalid references use
separate local counters (`last_rejected_count`, `total_rejected`); they never
advance the successful-upload timestamp or count as delivered. Recovery does
not affect the separate native editor adoption feedback channel.

`npcink_cloud_addon_get_customer_journey_summary()` performs a manual signed
read from `GET /v1/customer-journey/summary`. It is deliberately a PHP helper,
not a WordPress analytics page. During early validation, operators inspect the
existing Cloud summary only when investigating a concrete acceptance session.
Passing the same opaque cohort id isolates the declared observation window from
earlier technical smoke events without exposing editor identity.

### Empty-buffer verification states (`local:journey:inspect`)

When the local journey buffer is empty, `verification_state` (persisted after
`#327`) distinguishes two operator-facing cases. Cron only flushes buffered
events; it does not create them.

- `pending_no_real_event` — `total_sent == 0` and no `last_real_upload_at`: this
  site has never uploaded a real journey event. Use the site normally to create
  one real editor AI event, wait for ordinary WP-Cron, then re-inspect. Do not
  invent seed helpers or a manual flush as the happy path. Inspect
  `next_action` then reads: "Use the site normally to create one real event;
  do not run Cron or flush manually."
- `real_events_uploaded` — a prior successful upload is persisted
  (`total_sent > 0` or `last_real_upload_at` set): an empty buffer is expected.
  Compare Cloud storage with prior `expected_cloud_event_id` / `run_id`
  evidence. Inspect `next_action` then reads: "Real journey events already
  uploaded; compare Cloud storage with prior expected_cloud_event_id/run_id
  evidence."

For an existing backlog after natural acceptance, follow the
[Local recovery and reconciliation procedure](verification-evidence-standard.md#customer-journey-natural-delivery-and-local-backlog-recovery).
Manual backlog recovery is not a substitute for natural WP-Cron evidence.

## Ownership Boundary

Cloud owns metadata ingestion and read-only aggregation. WordPress continues to
own monitoring consent, content, generation adoption, approval, and every final
write. Journey evidence may guide diagnosis but must not trigger automatic
repair, approval, content mutation, user scoring, or behavioral profiling.
