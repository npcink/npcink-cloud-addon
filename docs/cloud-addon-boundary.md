# Cloud Addon Boundary

## Position

`npcink-cloud-addon` is a WordPress-side Cloud Connector / Cloud Addon.

It connects a local WordPress site to `npcink-cloud` and keeps only the local settings required to sign Cloud runtime requests.

It may also act as an opt-in observability transport for installed Npcink
plugins. Observability is metadata-only plugin monitoring for Cloud dashboards;
it is not local governance truth, Cloud governance truth, or a workflow/task
queue.

It may also bridge public WordPress content-change hints to Cloud Site Knowledge.
That bridge is delivery transport only; Cloud remains the Site Knowledge vector,
index, freshness, and collection lifecycle owner.

## Addon Owns

- Cloud Base URL.
- Cloud-side site authorization entry for the current WordPress site.
- Static, action-adjacent explanation that Free entitlement is account-owned
  and local disconnect neither releases the Cloud site nor starts its
  cross-account cooldown. Cloud remains the policy and timestamp authority.
- Connection Management manual fallback Cloud API Key wrapper entry.
- `mak1_{base64url(json)}` key parsing.
- Authenticated encrypted storage of the internal `site_id`, `key_id`, and
  `secret` envelope for server-side signing; split plaintext fields are never
  persisted in the WordPress option.
- HMAC signatures, trace headers, idempotency headers, and request nonce headers.
- Health and signed connectivity checks.
- Bounded manual connector readiness/test results with non-secret support facts.
- Table-native diagnostic grouping for existing local configuration,
  connectivity, signed transport, entitlement readiness, and support facts.
- Runtime request dispatch and known-ID run/result reads only.
  No inspection history list or inspection retry transport.
- Verified dispatch helpers for host-owned media derivative Cloud jobs.
- Stats and entitlement read projections.
- Bounded Cloud checks for credentials, combined connection/signed-read state,
  hosted runtime availability, and an explicitly requested readiness result.
- Bounded Site Knowledge settings details for connector state, buffered public
  changes, last delivery, local delivery consent, manual public refresh
  transport, and explicit administrator delivery intents for Cloud-owned index
  operations.
- Opt-in, verified, metadata-only plugin observability upload.
- A bounded local observability buffer used only to survive temporary delivery
  failures before upload.
- A bounded Site Knowledge public content-change buffer used only to survive
  temporary delivery failures before Cloud refresh transport.
- A light `Npcink AI -> Cloud Addon` page when Toolbox is active, with a
  standalone `Settings -> Npcink Cloud Addon` fallback.

## Addon Does Not Own

- Approval truth.
- Proposal truth.
- Final WordPress writes.
- Workflow/task queue control.
- Scheduler truth.
- Workflow engine truth.
- Billing truth.
- Prompt control plane.
- Router control plane.
- Preset control plane.
- Cloud service operations console.
- Developer diagnostics routes.
- Site Knowledge index execution or lifecycle truth.
- Site Knowledge freshness policy, collection lifecycle, or deep
  troubleshooting ownership.
- Cloud search, image source search, or provider tool product UX.

## Local Persistence Boundary

Cloud Addon local persistence is limited to Cloud connection settings, bounded
status projections, and bounded delivery buffers. The observability buffer and
Site Knowledge change buffer are local delivery durability only: they help the
addon survive temporary upload failures and expose health counts, but they are
not queue truth, run truth, billing truth, indexing truth, approval truth, or audit truth.

The addon derives its credential-encryption key from the WordPress
authentication salt and fails closed when the credential envelope cannot be
authenticated or decrypted. Security salt rotation therefore requires the site
to reconnect. The envelope reduces plaintext exposure in database backups and
option inspection; it is not a defense against complete server compromise,
because code executing inside WordPress can access both the salts and runtime
credentials.

The addon must not create WordPress custom tables for workflow runs, Cloud
runtime history, provider request logs, Site Knowledge indexing jobs,
observability history, retry queues, leases, or dead-letter records. If a
feature needs long-term queryable history, reliable queue semantics, retry
recovery, usage/billing detail, entitlement detail, vector indexing lifecycle,
or diagnostics detail, that state belongs in Cloud service storage.

## Local Truth Rule

Local Core remains the owner for final WordPress permissions, proposal/preflight, approval, apply, and canonical WordPress writes.

Cloud may return generated output or write intent, but this addon must not apply it. Any write intent must be passed to Core proposal/preflight and final local approval paths.

For media derivative Cloud jobs, the addon may validate the local
`npcink-abilities-toolkit/build-media-derivative-cloud-request` output, sign the runtime
request, and build a Core-ready proposal payload from a non-expired Cloud
artifact descriptor. It may forward a host-supplied source upload or same-site
short TTL artifact id, and it may forward an optional host-supplied watermark
upload or artifact id when the local ability output contains a watermark plan.
Derivative proposal adoption requires a non-expired Cloud artifact id, and any
Cloud result artifact id, run id, or checksum must match the artifact descriptor
before the addon returns a local proposal payload. It must not call the ability,
persist the proposal, choose logo defaults, own a logo registry, replace the
attachment file, update attachment metadata, or perform adoption.

## Observability Transport Rule

Cloud Addon may collect and upload plugin behavior metadata only after Cloud
settings are verified and the administrator explicitly enables monitoring.

Allowed event fields are limited to operational metadata such as:

- `plugin_slug`
- `plugin_version`
- `source`
- `event_kind`
- `event_id`
- `emitted_at`
- `captured_at`
- `status`
- `status_detail`
- `error_code`
- `latency_ms`
- `ability_id`
- `proposal_id`
- `correlation_id`
- `adapter_request_id`
- `method`
- `route`
- `status_code`
- `mode`
- `deduplicated`
- `proposal_count`
- `blocked_count`
- `executed_count`
- `failed_count`

The local observability buffer is a bounded transport buffer only. It must not
be used as Core audit, proposal state, execution state, AI request logs, billing
truth, or local workflow/task queue state.

Monitoring must not collect or upload prompts, generated content, article body
content, media bytes, raw request payloads, raw response payloads, provider
credentials, Cloud API secrets, passwords, cookies, nonces, Authorization
headers, database names, table names, or filesystem paths.

Cloud observability summaries are read-only dashboard projections. They must
not drive local approval, proposal status, WordPress writes, router, prompt, or
preset configuration.

## Site Knowledge Change Bridge Rule

Cloud Addon may listen for public `post`/`page` and approved comment changes,
after Cloud settings are verified, buffer affected post ids locally, and request
a Cloud Site Knowledge refresh through `POST /v1/runtime/execute`.

Cloud Addon may also let a present administrator enable or disable local Site
Knowledge delivery consent, start indexing, request a rebuild, or request
deletion of the Cloud Site Knowledge index for this site. Those actions are
local operator intent plus bounded public WordPress manifests; Cloud remains the
executor and index lifecycle owner.

The local delivery consent setting controls future public content delivery and
administrator start/rebuild requests only. It is not index lifecycle truth.
It defaults to disabled and must be explicitly enabled by an administrator;
successful Cloud credential verification does not enable delivery.
Turning it off does not delete existing Cloud index data; the explicit delete
action remains available as a confirmed cleanup path.

The bridge must send only public content manifests, affected post ids, and
`write_posture=suggestion_only`. It must not create a local vector index,
perform re-index policy decisions, own stale-index detection, become a workflow
engine, become scheduler truth, or perform WordPress writes.

The settings page may embed Site Knowledge status on Overview, show delivery,
bounded buffered public changes, and the last local delivery outcome, update local delivery consent, and
send bounded public refresh plus explicit administrator delivery intents for
Cloud-owned index operations. Cloud remains responsible for index execution,
rebuild/delete handling, freshness policy, and lifecycle. The addon must not
expose collection management, stale-index policy controls, embedding/vector
provider settings, or Cloud operations-console actions.
Local error and WP-Cron recovery detail should appear only when action is needed.

The public PHP health seam
`npcink_cloud_addon_site_knowledge_change_bridge_health()` returns
`site_knowledge_change_bridge_status.v1`. Consumers should surface that payload
as `change_bridge` and use `buffer_count` as the preferred count field.
`buffer_count` describes only the bounded local delivery buffer that survives
until a signed Cloud refresh request can be sent. It is not queue truth,
freshness truth, index lifecycle truth, or Cloud diagnostics truth.

## Endpoint Rule

Allowed Cloud contract endpoints:

- `GET /health/live`
- `POST /v1/runtime/execute`
- `POST /v1/runtime/media/uploads` for bounded image source uploads only
- `POST /v1/runtime/media/jobs`
- `GET /v1/runs/{run_id}`
- `GET /v1/runs/{run_id}/result`
- `GET /v1/runtime/media/artifacts/{artifact_id}/download`
- `POST /v1/runtime/media/artifacts/{artifact_id}/delivery-ack`
- `GET /v1/entitlements/current`
- `POST /v1/observability/plugin-events`
- `POST /v1/agent-feedback/events`
- `GET /v1/observability/plugin-summary`
- `GET /v1/agent-feedback/summary`

For the opt-in Toolbox Code block pilot, the public
`npcink_cloud_addon_execute_toolbox_code_preview_runtime()` facade accepts only
`code`, `language` and `source_sha256` and signs the fixed inline, `no_store`
preview contract. It owns neither formatting nor editor adoption; there is no
generic client access, retry, or fallback. Cloud gates runtime availability.

Forbidden legacy endpoint:

- `/v1/runtime/workflows/runs`

Before each public Cloud hostname request the Addon checks that all returned
addresses are public. WordPress HTTP dispatch binds cURL to that address set
without changing the HTTPS hostname, SNI, or certificate identity. Redirects
remain disabled. There is no Addon DNS cache; resolver-level caches still apply.
Use the canonical hostname without a trailing dot. Hostname requests require
direct SSL-enabled cURL (libcurl 7.59 or later); the Addon rejects a selected
WordPress proxy and does not fall back to streams or implicit cURL environment
proxies. A host that requires proxied Cloud egress needs a separate supported
transport policy. Literal IPs and the explicit local loopback exception do not
use hostname address binding. The base URL remains administrator-controlled
and must use a trusted endpoint and DNS. Installed PHP code with control of
WordPress HTTP or cURL hooks is trusted; this is not a general network sandbox.

Media derivative transport must use the named upload, job, signed pull, and
verified-transfer ACK endpoints,
run/result endpoints, and explicit derivative artifact download endpoint above.
The alt-text vision wrapper may use only the named media upload endpoint to
create one short-TTL image source artifact from an authorized local attachment,
then pass only its `source_artifact_id` to the existing execute endpoint. Do
not silently add ad hoc artifact upload, generic download, source registry, or
logo registry endpoints to the addon.

The wrapper may capture attachment input only after WordPress Ability
validation and permission checks. It must not replace or short-circuit the
upstream ability callback, inspect its call stack, or become a second Ability
validation/result owner merely to avoid upstream Data URL allocation. That
performance improvement requires an upstream attachment-reference seam.

Observability transport must use only the observability endpoints above. Do not
add ad hoc log upload, support bundle, file upload, database export, or raw
payload endpoints to the addon.

Site Knowledge change bridge transport must use the existing
`POST /v1/runtime/execute` endpoint only. Do not add local collection lifecycle
endpoints, generic indexing routes, or direct Cloud control-plane mutation paths
to the addon. The only verified administrator intent for article delivery is initial start or explicit budget continuation. Use the same scoped revision and receipt as edits and withdrawals. The only typed delete is automatic missing-attachment cleanup. Do not restore generic text sync, comment collection, manual selection, rebuild, or broad delete. See [the retirement record](decisions/knowledge-index-reuse-2026-12-23.md).

Toolbox Site Knowledge runtime transport must use the existing
`POST /v1/runtime/execute` endpoint only. It may handle the bounded
`npcink_toolbox_site_knowledge_cloud_request` filter for the known search,
status, and sync contracts, but must keep every payload
`write_posture=suggestion_only`. It must not add local index jobs, stale-index
policy ownership, workflow queues, approval records, proposal records, or
WordPress writes.

Image context evidence transport must use the existing
`POST /v1/runtime/execute` endpoint only. It may forward a bounded
`image_context_evidence_request.v1` artifact for Cloud-owned visual recognition
and normalize `image_context_evidence.v1` as suggestion-only evidence. It must
not add a local image recognition model, local queue, proposal creation,
approval, media metadata write path, or generic image upload/download endpoint.
For the operator-only Local media pilot, the evidence seam may first use the
existing allowlisted `POST /v1/runtime/media/uploads` resource to create
same-site short-TTL image artifacts, then send only their ids to runtime
execute. It must not expose local paths or bytes in the execute payload, create
an artifact registry, or widen the endpoint allowlist.

Agent feedback transport must use only `POST /v1/agent-feedback/events` for
`cloud_agent_feedback.v1` local operator feedback and
`GET /v1/agent-feedback/summary` for read-only eval rollups. It is eval/quality
metadata, not approval truth, proposal truth, workflow truth, or WordPress write
authority.

Only generic run and result reads by known ID remain available. The WordPress settings page does not expose their
history, status, result, retention, or retry controls. Cloud owns the
run-state/detail surface.
It must not submit scheduled reviews, reconstruct Toolbox snapshots, own a
local retry queue, create Core proposals, approve changes, or write WordPress
data.

## UI Rule

The local UI stays shallow:

- status
- diagnostics
- access settings
- validation feedback
- last verification time
- entitlement summary
- opt-in monitoring consent and attention-only local buffer/error status; Cloud observability and Agent feedback aggregates stay in Cloud
- Cloud detail links when an abnormal local status needs technical investigation; runtime history and operations remain Cloud-only

The advanced checks table stays compact and may show credentials, one combined
connection/signed-read row, hosted-runtime, and an explicitly requested readiness result. It
must not add live checks on page render, durable diagnostic history, raw request
or response capture, or another service-status truth source.

It must not become a second control plane.

Toolbox no longer owns basic Cloud Checks / Troubleshooting Checks. Cloud
Addon may show Cloud connection and service-status diagnostics, but it must not
1:1 recreate the old Toolbox page or move Toolbox product workflows into this
settings surface. Missing Cloud service contracts must be shown as not
connected or Cloud-owned rather than simulated locally.

### 2027-01-02 — Recent public posts, offline candidate

At `9ca55fd`, semantic hits cannot establish recency or publication checks. The isolated CLI replay may project a date-ordered Toolkit list and one preflight batch in the same request. Only titles, IDs and three check states cross the fixture boundary. Do not treat listing as permission to read bodies, expose raw checks, inherit Workspace grants, or enable browser delivery. Preserve the existing search and receipt path. Verify withdrawal, missing fields, failures and duplicate calls before considering a paired rollout. Revert the candidate with its Cloud counterpart, never replay a pending submission.

Local evidence: Cloud `tests/api/test_managed_recent.py` uses `tests/managed-agent-harness.php --shared` with Toolbox `6064444a`, Toolkit `0cb2374` and synthetic WordPress callbacks. One list and one batch for three articles, one list for empty results; no submission or retry on read error or visibility withdrawal. No site or provider was contacted. This does not prove browser routing or model selection.

### 2027-01-02 | Bounded article replay

The CLI fixture only (`local` mock environment, no browser or HTTP grant) extends `d03a32a` with `get_article(ids, offset)`. Reserve before reading. Retain only the local version and issued byte position per hit in the existing task transient, never the body or destinations. Recheck actor and visibility. A changed document, unavailable renderer or unconfirmed result must not cause automatic resubmission. Leave browser, legacy calls and charging unchanged. Revert with the paired Cloud replay after outstanding calls stop.

The shared Markdown fixture loads parser and converter sources from a trusted `WP_REPLAY_ROOT`, not a site bootstrap. Synthetic success reads twice, changed content stops before the second submission and draft withdrawal prevents the second read. No live model or WordPress acceptance implied.

### 2027-01-02 | Reader capability on the existing signed start

Supersedes the replay-only scope above for the Markdown candidate, not recent posts. The authorized development browser bridge advertises `reader: markdown.v1` only when the installed Toolkit can render the projection. The UI cannot supply this field. Preserve the existing task profile and exact anonymous REST restriction on each read. Older installations and in-flight tasks retain the original input. Update Cloud first, then Toolkit and Addon; drain before reverting. Browser fixture checks capability, downgrade refusal and local-only version. Shared PHP and simulated daily dispatch cover delivery and withholding; no real provider acceptance. Pending independent review and coordinated deployment.

### Recent article fields in the development bridge (candidate, 2027-01-02)

Baseline #477 only permits the existing list and preflight projection offline. A browser with current sharing, notice, actor and all three Toolkit abilities may sign `markdown.v2` at start. Keep v1 for older installs and in-flight tasks. One latest-public list and one same-order batch, no body, URL, term names, private fields or links to unread posts. Reject failure, changed visibility or lost access; distinguish empty and unknown. No extra setting, credentials, routing or fee logic. Verify signed poll, revocation and delivery against simulated Cloud before coordinated rollout. Roll back the Addon declaration first, drain existing tasks, then revert Cloud.

Local joint replay with Cloud `test_managed_recent.py`: `can_list_recent_posts()` is false outside the current request or without bulk support. Three public posts use one list and one batch. Empty lists skip the batch; lookup errors or loss of visibility never submit and do not reread. Unknown remains distinct from missing. Signed terminal replay charged once only for complete nonempty fields in the synthetic ledger. Browser routing, deployed ability registrations and real provider use are not established by the fixture.


### Combined catalog replay (offline only)

Toolkit batch preflight requires the synthetic `development` environment. Use that environment for the same CLI Markdown replay when the renderer is present, without any HTTP grant. The existing `local` parser-only fixture remains supported. Neither enables real HTTP. Catalog calls require CLI, development, no browser or HTTP grant, the existing administrator and sharing checks, and Toolkit registration ownership. Directory names or requested memberships additionally require public taxonomies and term permissions. List IDs never join search hits. Old browser profiles and their receipts are unchanged. Roll back with the paired Cloud replay; no data migration.

### Daily public content (development candidate)

Supersedes offline-only catalog access for the existing development Smart Ask browser session after current Toolbox content notice proof and Toolkit readiness. Persist `markdown.v3` at start, never upgrade a poll. Recheck the actor, sharing, registration and taxonomy permissions before catalog access and submission. Prior profiles and receipts remain unchanged. Roll back new starts before reverting Cloud; drain tasks and do not retry unknown submissions.

Local checks with Toolbox `c3b80916`: PHP harness (default and browser), PHPStan and Cloud recent fixtures passed. After start, receipt-only polls continue the bound task without enabling new catalog starts. Revocation stops further reads. Simulated transport only; live supplier negotiation and site installation remain unverified.

## 智能问答：列表选读与组合限制（变更前归档）

基线 Cloud 95ef496f6、Addon 97a8b4a、Toolbox 8fbe5fe9。日常问答经 usage-v6、Addon 任务预约、Cloud markdown.v3 和智谱适配器，只接受检索命中后的正文。119 原题「接下来写什么」在列表、分类、标签、检索后，第五次读被总次数拒绝；「最近发布的文章」在列表、检索后读被范围拒绝（未保存请求 ID）。两次均 503，不能据此推断具体文章。

计划新告知 v7 绑定 v4：保留各工具限额和单批上限，取消重复的累计四次限制。仅本任务已核列表或绑定检索可提供候选；仍由 Toolkit 提供事实，Addon 复核公开性、权限和版本。只允许一次无数据的范围反馈，不放行撤权、未知投递或预算失败。旧任务不升级，保留回执。验证第五次读、免检索选读、越界与重复、撤权和不完整不签收，再复测原题。未验证不视为上线。异常时停新起、保存在途至终态后回退上述版本；仅有新失败证据再调整限制。

本地候选验证（整合基线 Cloud 95ef496f6、Addon a292797、Toolbox a6be3f9、Toolkit 1647de2）：已接通 usage-v7 → markdown.v4。`test_managed_recent.py` 离线复现同轮列表、分类、标签后一次绑定检索和第五次正文读取；另以真实插件和模拟站点、供应商验证一次列表、零检索、一次匿名正文投影，重复轮询仅一笔模拟 5 积分。越界一次未读该对象，改选合法文章可完成但不签收；再次越界、撤权、未知投递均不继续业务读取，节选未读完不签收。旧 v3 不扩权。未验证本候选的真实回答、供应商费用或正式环境；不据此删除旧专项。
