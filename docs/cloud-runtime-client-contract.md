# Cloud Runtime Client Contract

The internal candidate removes the inspection collection facade and signed list path. Only generic status/result reads for a known run ID remain. The endpoint policy rejects the old collection URL before transport.

## Site Knowledge image metadata changes

The existing opt-in public-content bridge buffers image changes after
`add_attachment`, `edit_attachment`, and additions, updates or deletions of
`_wp_attachment_image_alt` and `_wp_attached_file`. This includes removing ALT
and replacing an attachment file through WordPress's `update_attached_file()`;
those metadata operations need not update the attachment post's modification
time. Unrelated metadata remains outside this trigger.

Delivery uses the current public `media_items` manifest and fingerprint through
the existing bounded buffer. It does not generate ALT, inspect pixels, change
WordPress content, or add a scheduler. File bytes overwritten in place without
a WordPress content/metadata event are not detected by these hooks.

## Purpose

`Npcink_Cloud_Runtime_Client` is the server-side transport client for current Npcink Cloud runtime APIs.

It is responsible for request signing, Cloud error mapping, and a small set of stable runtime/read methods.

It also exposes a bounded observability transport for opt-in, verified,
metadata-only plugin monitoring. Observability transport is for Cloud dashboard
projection, not for approval, audit, workflow, billing, prompt, router, preset,
or WordPress write truth.

## Public PHP Facades

Use the bounded functions below for integrations. A global function name does
not by itself make a WordPress hook or an internal helper part of the public API.

<!-- php-api:facades -->
```php
npcink_cloud_addon_is_configured(): bool
npcink_cloud_addon_get_connection_state(): array
npcink_cloud_addon_get_manual_readiness_result(): array
npcink_cloud_addon_pull_media_artifact(string $artifact_id, string $trace_id = '')
npcink_cloud_addon_acknowledge_media_artifact_delivery(string $artifact_id, array $payload, string $trace_id = '')
npcink_cloud_addon_dispatch_media_derivative_cloud_request(array $ability_response, array $source_artifact, string $trace_id = '', string $idempotency_key = '', array $watermark_artifact = [], string $processing_purpose = '')
npcink_cloud_addon_get_media_derivative_run(string $run_id, string $trace_id = '')
npcink_cloud_addon_get_media_derivative_dispatch_receipt(string $dispatch_key, string $trace_id = '')
npcink_cloud_addon_get_media_derivative_run_result(string $run_id, string $trace_id = '')
npcink_cloud_addon_media_derivative_run_id(array $cloud_response): string
npcink_cloud_addon_public_media_derivative_cloud_projection(array $cloud_response)
npcink_cloud_addon_media_derivative_artifact_from_cloud_result(array $cloud_result)
npcink_cloud_addon_build_media_derivative_proposal_payload(array $ability_response, array $cloud_result, array $derivative_artifact)
npcink_cloud_addon_build_media_derivative_optimization_payload(array $ability_response, array $cloud_result, array $derivative_artifact, array $media_details_input)
npcink_cloud_addon_receive_media_derivative_artifact(array $artifact, string $trace_id = '')
npcink_cloud_addon_request_image_context_evidence(array $image_context_evidence_request, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_execute_wordpress_ai_connector_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_execute_wordpress_ai_image_generation_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_project_ai_task_contract(string $ability_name)
npcink_cloud_addon_execute_registered_ai_task_runtime(string $ability_name, array $request, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_execute_toolbox_image_generation_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_execute_toolbox_web_search_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_execute_toolbox_content_format_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_execute_toolbox_code_preview_runtime(array $input)
npcink_cloud_addon_execute_toolbox_article_review_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_execute_toolbox_image_source_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_execute_toolbox_content_support_runtime(array $runtime_payload, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_execute_toolbox_site_helper_runtime(array $runtime_payload, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_get_toolbox_runtime_run(string $run_id, string $trace_id = '')
npcink_cloud_addon_get_toolbox_runtime_run_result(string $run_id, string $trace_id = '')
npcink_cloud_addon_get_toolbox_runtime_entitlement(string $trace_id = '')
npcink_cloud_addon_upload_toolbox_site_media_visual_source(array $file, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_send_agent_feedback_event(array $payload, string $trace_id = '', string $idempotency_key = '')
npcink_cloud_addon_get_agent_feedback_summary(int $window_hours = 24, string $trace_id = '')
npcink_cloud_addon_dispatch_site_knowledge_runtime(array $runtime_payload, string $ability_name = '', string $contract_version = '')
npcink_cloud_addon_site_knowledge_change_bridge_health(): array
```
<!-- /php-api:facades -->

Deprecated compatibility only (do not use in new integrations):

<!-- php-api:deprecated -->
```php
npcink_cloud_addon_get_settings(): array
```
<!-- /php-api:deprecated -->

## Internal Client Configuration

If no config is provided, the client loads normalized addon settings.

Required config:

- `base_url`
- `site_id`
- `key_id`
- `secret`
- `timeout`

## Internal Client Methods

These signatures are a maintainer reference, not an alternative public API.
Regenerate the reference blocks with `php scripts/update-php-api-reference.php --write`.

<!-- php-api:transport -->
```php
__construct(array $config = [])
acknowledge_media_artifact_delivery(string $artifact_id, array $payload, string $trace_id = '', string $idempotency_key = '')
create_media_job(array $payload, string $trace_id = '', string $idempotency_key = '')
execute_runtime(array $payload, string $trace_id = '', string $idempotency_key = '')
execute_toolbox_article_review_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
execute_toolbox_content_format_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
execute_toolbox_image_generation_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
execute_toolbox_image_source_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
execute_toolbox_web_search_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
execute_wordpress_ai_connector_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
execute_wordpress_ai_image_generation_runtime(array $request, string $trace_id = '', string $idempotency_key = '')
get_agent_feedback_summary(int $window_hours = 24, string $trace_id = '')
get_current_entitlement(string $trace_id = '')
get_observability_summary(int $window_hours = 24, string $trace_id = '')
get_run(string $run_id, string $trace_id = '')
get_run_by_idempotency(string $key, string $trace_id = '')
get_run_result(string $run_id, string $trace_id = '')
is_configured(): bool
managed_agent_step($default = NULL, $request = [])
manual_readiness_test(): array
probe_connectivity(): array
pull_media_artifact(string $artifact_id, string $trace_id = '')
request_image_context_evidence(array $image_context_evidence_request, string $trace_id = '', string $idempotency_key = '')
request_media_batch_admission(array $payload, string $key, string $trace_id)
request_media_batch_status(string $run_id, string $trace_id)
send_agent_feedback_event(array $payload, string $trace_id = '', string $idempotency_key = '')
send_observability_events(array $events, string $trace_id = '', string $idempotency_key = '')
upload_media_artifact(array $file, string $trace_id = '', string $idempotency_key = '')
upload_wordpress_ai_alt_text_source(array $file, string $trace_id = '', string $idempotency_key = '')
```
<!-- /php-api:transport -->

The low-level signed `request()` helper is private implementation detail. It must enforce the endpoint allowlist in this contract and must not be exposed as a generic public Cloud proxy.

### Caller authorization

Public PHP facades use the site's Cloud identity. They are not WordPress user
authorization checks, and Cloud request signing does not convey the caller's
WordPress permissions. A REST, AJAX, admin-form, or other user-facing adapter
**must**, before calling any signed helper:

- Authenticate the caller and require the WordPress capability for that action.
- Check object access for the actual post, attachment, run, or artifact in
  context. Resolve Cloud IDs against the caller's authorized local context
  when applicable; accepting a well-formed ID is not an access check.
- Validate the applicable nonce for cookie-authenticated requests using the
  host entry point's rules. A valid nonce does not replace a capability check.

Deny the request before uploading bytes, submitting work, or reading signed
results. The WordPress AI approval adapter governs provider approval for the
calling extension when the host enables that feature; it does not authorize a
WordPress user or substitute for these checks.

Trusted background continuations and WP-CLI are not required to have an
interactive WordPress user. They are responsible for the provenance, scope,
and authorization of the task or CLI invocation they are executing. The Addon
does not impose a blanket `manage_options` check in PHP transport functions.

The article-language review facade is a fixed read-only transport for Toolbox's
editor report. It accepts only `article_review_cloud_request.v2` with a
`zh-CN` language, ordered checks, bounded Toolbox instruction, UTF-16 offset declaration, and bounded
`b1`–`b9999` title/excerpt/body text blocks. The Addon verifies the canonical
snapshot hash before signing. The public facade accepts the contract name, but
the Cloud runtime `input` excludes `contract_version`: that identity belongs
only to the outer runtime envelope. Compact canonical JSON keeps literal Unicode
(including U+2028/U+2029) and slashes; UTF-16 bounds work without mbstring.
Each explicit call without a caller-supplied idempotency key gets a fresh key.
It sends the request through `/v1/runtime/execute`
with `profile_id=wp-ai.editorial`, `data_classification=pii`,
`storage_mode=no_store`, `retention_ttl=0`, `retry_max=0`, and
`allow_fallback=false`. Cloud returns evidence only; no replacement, apply,
save, publish, approval, or `version_compare` gate exists in this facade.

Article review keeps its 30-second Cloud execution budget and zero retries.
Its HTTP wait allows 40 seconds so the Cloud timeout envelope and `run_id` can
arrive after that execution deadline. This transport margin neither extends
model execution nor retries an unavailable review. A failed frozen quality case
remains failed; a later successful diagnostic is separate evidence.

The ordinary Smart Ask selector (`hosted_ai_content_support.v1`, 15-second
execution budget and `smart_ask_<uuid>` idempotency key) has a minimum HTTP
wait of 25 seconds. This allows Cloud to finalize and return the provider
timeout and its `run_id`. It does not extend the signed execution budget,
change other Smart Ask stages, or replay a request. If the HTTP response never
arrives, dispatch remains unconfirmed and Addon does not synthesize a `run_id`.

Every runtime, liveness, artifact, and authorization-exchange request also
passes through the shared Addon outbound policy. Non-local targets require
HTTPS and public-only DNS results; redirects are disabled because signatures
bind the original request path; TLS verification stays enabled; JSON calls
require a JSON response media type. JSON runtime responses are limited to 1
MiB, authorization responses to 64 KiB, and raw artifact previews to 25 MiB.
Only exact loopback hosts may use the explicit local-development exception.
The Addon checks hostname resolution for each outbound request without its own
DNS cache, but does not pin the answer to the eventual transport connection.
WordPress safe HTTP validation and HTTPS certificate verification remain
mandatory. Trusted Cloud DNS is still required; rebinding between validation
and connection remains a residual risk.

For Cloud jobs that download artifacts, use the bounded, verification-gated
`npcink_cloud_addon_pull_media_artifact()` facade listed above. It returns a
`WP_Error` until the addon settings have passed Save and Verify.

## Endpoint Mapping

| Method | Endpoint |
| --- | --- |
| `probe_connectivity()` | `GET /health/live`, then signed `GET /v1/entitlements/current` |
| `manual_readiness_test()` | Reuses `probe_connectivity()` and returns bounded local result shape |
| `execute_runtime()` | `POST /v1/runtime/execute` |
| `upload_wordpress_ai_alt_text_source()` (internal attachment handoff only) | `POST /v1/runtime/media/uploads` |
| `execute_wordpress_ai_connector_runtime()` | `POST /v1/runtime/execute` |
| `execute_wordpress_ai_image_generation_runtime()` | `POST /v1/runtime/execute` |
| `execute_toolbox_image_generation_runtime()` | `POST /v1/runtime/execute` |
| `execute_toolbox_web_search_runtime()` | `POST /v1/runtime/execute` |
| `execute_toolbox_image_source_runtime()` | `POST /v1/runtime/execute` |
| `execute_toolbox_article_review_runtime()` | `POST /v1/runtime/execute` |
| `npcink_cloud_addon_dispatch_site_knowledge_runtime()` | `POST /v1/runtime/execute` |
| `request_image_context_evidence()` | `POST /v1/runtime/execute` |
| `upload_media_artifact()` | `POST /v1/runtime/media/uploads` |
| `create_media_job()` | `POST /v1/runtime/media/jobs` |
| `get_run_by_idempotency()` | `GET /v1/runs/by-idempotency/{key}` (read only; no execution/replay) |

For media preview dispatches, trusted WordPress PHP callers can pass their
original dispatch key to `npcink_cloud_addon_get_media_derivative_dispatch_receipt()`.
The Addon derives the same job key as the original media dispatch and returns a
status-only projection of a `media_derivative` receipt. An absent or invalid
receipt never uploads or dispatches. The host owns operator/object authorization
and supplies a key from a scope it has already checked. A site signature is not
operator authorization and the Addon does not store task associations.

| `get_run()` | `GET /v1/runs/{run_id}` |
| `get_run_result()` | `GET /v1/runs/{run_id}/result` |
| `pull_media_artifact()` | `GET /v1/runtime/media/artifacts/{artifact_id}/download` |
| `acknowledge_media_artifact_delivery()` | `POST /v1/runtime/media/artifacts/{artifact_id}/delivery-ack` |
| `get_current_entitlement()` | `GET /v1/entitlements/current` |
| `send_observability_events()` | `POST /v1/observability/plugin-events` |
| `send_agent_feedback_event()` | `POST /v1/agent-feedback/events` |
| `get_agent_feedback_summary()` | `GET /v1/agent-feedback/summary` |
| `get_observability_summary()` | `GET /v1/observability/plugin-summary` |

## Diagnostics Surface

The Cloud Addon `Checks` section reuses the existing connection state,
`probe_connectivity()` result cache, entitlement summary, and Cloud Portal
links. Liveness and signed-read state share one compact connection row. It does not expose the private `request()` helper,
register a Developer diagnostics route, or add ad hoc Cloud service endpoints.

The bounded manual readiness result contract is
`cloud_addon_readiness_result.v1`. It may expose only non-secret fields:
`manual_test_action`, `connector_slot`, `connector_diagnostic_category`,
`credential_slot_readiness`, `signed_transport_status`,
`service_liveness_status`, `status`, `bounded_status`, `owner_label`,
`blocked_reason`, `next_action`, `next_safe_action`, `support_facts`,
`copyable_support_facts`, `diagnostic_panel_groups`,
`write_posture=read_only`, and `tested_at`.
`connector_diagnostic_category` is a bounded operator bucket derived from the
existing local slot, liveness, and signed-read statuses, such as
`not_configured`, `credential_missing`, `cloud_unavailable`,
`signed_transport_failed`, `ready`, or `unknown`.
For a reachable service returning exactly `auth.site_inactive`, the result keeps
`status=failed` and signed-read failure facts but projects `owner_label=operator`
and `next_safe_action=activate_site`. Checks directs the owner to the existing
same-tab authorization form instead of classifying a disabled site as a service
outage or linking to an already-verified Connection page without recovery.
A successful connection verification clears the current administrator's older
manual-check transient; it does not claim that a model generation was tested.
The local Diagnostics page must trigger this test only through an explicit
administrator action and may display the latest bounded result; page render
must not automatically run `/health/live` or the signed entitlement read.
Support facts may include booleans such as whether credential slots are
present, the Cloud host, timeout, liveness status, signed-read status, and the
signed read endpoint. They must not include the stored secret, raw provider
logs, raw prompts, raw outputs, Authorization headers, cookies, nonces,
billing/quota detail, queues, registries, approval records, or WordPress write
targets.

`diagnostic_panel_groups` is an additive read-only projection over the same
manual result. Its fixed initial groups are `local_configuration`,
`cloud_connectivity`, `signed_transport`, `entitlement_readiness`, and
`support_facts`. Every group exposes `diagnostic_panel_group`,
`diagnostic_category`, `severity`, `owner_label`, `bounded_status`,
`blocked_reason`, `safe_support_facts`, `next_safe_action`,
`visibility=administrator_only`, and `write_posture=read_only`. It adds no
request, endpoint, option, queue, registry, durable history, or provider log.

Capability rows such as Platform Models, provider readiness, Cloud web search,
image source search, image generation, and Site Knowledge bridge must only show
status backed by an existing addon contract. If no addon read contract exists,
the row must say that the capability is not connected or Cloud-owned instead of
fabricating a check.

## Runtime Runs Ownership

The Cloud Addon does not expose a WordPress runtime-runs UI. Run history,
run-ID lookup, status, result, retention, and retry presentation belong to
Cloud, where technical detail can be shown without turning WordPress settings
into an operations console.

The existing `get_run()`
and `get_run_result()` methods remain bounded transport
contracts for maintained integrations. They must not create local run truth,
submit scheduled reviews, rebuild Toolbox local snapshots, create Core
proposals, approve changes, create a local retry queue, or write WordPress
data.

## Entitlement Projection

`get_current_entitlement()` returns Cloud entitlement detail for local display.
The summary ignores legacy `pro_cloud_runtime` even if marked available. See [retirement decision](inspection-retirement-2026-12-23.md).

This projection must not be treated as local billing truth, a local quota
engine, scheduler truth, queue state, retry ownership, or WordPress write
authority.

## Signing

Signed requests include:

- `X-Npcink-Site-Id`
- `X-Npcink-Key-Id`
- `X-Npcink-Timestamp`
- `X-Npcink-Signature`
- `X-Npcink-Trace-Id`
- `traceparent`
- `X-Npcink-Nonce` for POST requests
- `Idempotency-Key` when provided

The signature is HMAC SHA-256 over:

```text
METHOD
path
site_id
key_id
timestamp
nonce
idempotency_key
traceparent
sha256(body)
```

## Error Shape

The client returns a decoded Cloud response array on success.

On failure it returns `WP_Error` with:

- local error code prefixed with `cloud_`
- bounded, redacted human-readable message
- local non-success `status`
- upstream `cloud_http_status` as transport evidence
- bounded `cloud_error_code`

Raw Cloud failure payloads are not projected into `WP_Error`; untrusted nested
fields may contain provider diagnostics or credentials and are therefore not a
local public contract.

## Observability Transport

`send_observability_events()` may send only sanitized plugin behavior metadata
received from the Addon observability collector. Event payloads must be shaped
by an explicit allowlist before they reach the runtime client.

`get_observability_summary()` reads a Cloud-generated aggregate dashboard
projection. This signed read remains available, but the Addon collector does
not mirror Cloud monitoring or Agent feedback summaries into local options.
Its settings status reports local collection and delivery facts only. Retiring
the unused summary mirrors does not change event capture, consent, buffering,
scheduled uploads, or Cloud storage and aggregation. Legacy summary options
are left untouched during ordinary operation and remain covered by explicit
connection cleanup and uninstall.

`send_agent_feedback_event()` may send only `cloud_agent_feedback.v1` local
operator feedback for Cloud eval and quality rollups. The payload must preserve
local approval, preflight, and final write truth; Cloud must not treat it as
training permission, workflow truth, proposal truth, or WordPress write
authority.

`get_agent_feedback_summary()` reads an aggregate eval/quality projection for
display. It is read-only and must not become local approval, proposal, workflow,
or WordPress write authority.

Observability transport must not send prompts, generated content, article body
content, media bytes, raw request payloads, raw response payloads, provider
credentials, Cloud API secrets, passwords, cookies, nonces, Authorization
headers, database names, table names, or filesystem paths.

The Addon-owned observability buffer is a temporary transport buffer only. It
must not be treated as Core audit truth, proposal truth, execution truth, AI
request logs, billing truth, or workflow/task queue truth.

## Image Context Evidence Transport

`request_image_context_evidence()` accepts only the Toolbox
`image_context_evidence_request.v1` artifact. It must keep:

- `write_posture=suggestion_only`
- `direct_wordpress_write=false`
- `no_local_model=true`
- `no_media_write=true`
- `source_policy=bounded_media_urls_for_visual_context_only` for URL-only
  requests, `bounded_source_artifacts_for_visual_context_only` for
  Artifact-only requests, or the bounded mixed-source value

The method dispatches a bounded `npcink-cloud/image-context-evidence` runtime
execute payload with `profile_id=vision.ai` and
`execution_kind=image_context_evidence`. It may send only a bounded media URL
or same-site short-TTL `source_artifact_id`, attachment id, MIME type,
title/filename context, and local candidate-quality flags. Artifact requests
use `data_classification=internal`; URL-only requests retain
`public_site_media_metadata`. It must not send provider credentials, Cloud
signing data, raw WordPress database fields, local filesystem paths, media
bytes, Data URLs, or Base64.

The method returns `image_context_evidence.v1` only as suggestion-only evidence
for local review. It must filter Cloud evidence to the requested attachment ids,
force `direct_wordpress_write=false`, require human visual confirmation, and
fail closed when Cloud returns no usable evidence. The bounded item projection
includes `visual_summary`, `subject_tags`, `visible_text`, `alt_text_basis`,
`caption_basis`, `confidence`, and `uncertainty_flags`; legacy `objects`,
`text_seen`, and `needs_human_visual_check` aliases remain additive for existing
consumers. Structured runtime source metadata is reduced to a non-secret
`evidence_basis` label plus `model_id`; provider and instance identifiers are
not projected.

The inline vision execution budget stays at 30 seconds, with zero automatic
retries and fallback disabled. The HTTP request waits at least 40 seconds to
leave ten seconds for transport and the Cloud deadline receipt, using the same
bounded margin as article review. A Cloud timeout keeps its error reason and
original run id; the connector does not redispatch it automatically. Model choice
and execution remain Cloud-owned. Development local-model behavior is not
production third-party API acceptance.

This helper is not a local image recognition model, a product workflow, a
queue, a proposal creator, a media metadata writer, or a second control plane.
See `docs/image-context-evidence-integration-summary.md` for the cross-repo
Toolbox/Add-on rationale and boundary summary.

## WordPress AI Connector Runtime

The addon registers one fixed `Npcink Cloud` connector on the WordPress
Connectors surface when Cloud settings have passed Save and Verify. The
connector uses a synthetic marker option to satisfy the WordPress Connectors
page's `ai_provider` + `api_key` render contract and local AI plugin
availability checks. The marker is not a Cloud secret and is not exposed through
REST. Cloud credentials remain owned by the addon settings page, and the
Connectors card stays status-only for this fixed Cloud connector.

`execute_wordpress_ai_connector_runtime()` is the bounded transport seam for
text connector/provider calls. `execute_wordpress_ai_image_generation_runtime()`
is the bounded transport seam for the WordPress AI image generation feature.
Both must be treated as scene runtimes, not as generic chat providers, image
provider proxies, model proxies, or OpenAI-compatible endpoints.

When WordPress HTTP cannot confirm that a native title-generation request
completed, the Addon keeps the original idempotency key for up to 15 minutes.
The same signed-in editor, draft, Cloud connection and unchanged title input
can check the original receipt and result on the next click. That click does
not send another execution request, even if the receipt is missing or still
running. The transient stores no draft text or output. A recovered result must
match the original run and pass the same suggestion-only result checks. A
confirmed failed or canceled run, or a confirmed unavailable result on a
successful run, is reported and clears the recovery key without replay.
Unsaved contexts without a draft ID and other tasks retain their current
behavior. This is best-effort recovery, not a guarantee that the transient or
Cloud result is still available. It does not extend either timeout or change
the Cloud retry, retention, or WordPress write rules.

`execute_toolbox_image_generation_runtime()` is the bounded transport seam for
Toolbox AI image candidate generation. It lets Toolbox keep the editor
recommendation UI and `image_candidate.v1` normalization while the addon owns
Cloud credentials, signing, runtime dispatch, and Cloud error mapping.

`execute_toolbox_web_search_runtime()` is the bounded transport seam for
Toolbox managed web search evidence. It accepts `web_search.v1` request packets
and projects them to `channel=toolbox_web_search` for Cloud
`npcink-cloud/web-search`. The allowlist includes the exact-URL
`source_extraction_preview` intent and preserves its bounded `source_url` field;
the Addon remains a validating signed transport and does not fetch that URL.
For `web_search.v1` the signed input and policy forbid fallback and retries
are zero. Toolbox owns business mapping; the Addon accepts only bounded
Zhihu content and hot-list selectors, never silently recasts retired intents
as news, and leaves provider selection, enforcement and pricing to Cloud.
It does not expose local provider keys, create
proposals, or write WordPress content.

`execute_toolbox_image_source_runtime()` is the bounded transport seam for
Toolbox image-source candidates. It accepts `image_source_cloud_request.v1`
request packets and projects them to `channel=toolbox_image_source` for Cloud
`npcink-toolbox/search-image-source`. It does not import media, set featured
images, write attribution, or own image-source candidate UX.

The optional PHP AI Client provider registers `npcink-cloud-scene-text`,
`npcink-cloud-scene-vision`, and `npcink-cloud-scene-image` as scene wrapper
models. These ids represent bounded WordPress AI surfaces, not bottom-level
Cloud provider model ids. The addon may make those wrappers first-choice
text/vision/image preferences only after Cloud settings pass Save and Verify;
otherwise it must preserve the WordPress AI plugin's original preferred model
order. Bottom-level provider/model routing stays with Cloud hosted runtime
profiles.

The addon registers a bounded `wpai_preferred_vision_models` override only for
WordPress AI alt-text generation. The scene must carry a local WordPress
`attachment_id` that the current user may edit. The provider wrapper verifies
that the attachment resolves to a regular readable file under the WordPress
uploads directory, limits the source to 8 MiB, and accepts only detected JPEG,
PNG, or WebP content whose MIME matches WordPress attachment metadata.

The attachment id is captured only from `wp_before_execute_ability`, after
WordPress Ability input validation and permission checks. The wrapper rejects
stack inspection and binds the checked path metadata to the opened file with
`stat()`/`fstat()` before reading. MIME is detected from the bounded bytes that
were actually read. The transport also requires current Save-and-Verify state
and rejects returned artifacts whose remaining lifetime cannot cover the
bounded execution window.

The wrapper then calls the dedicated
`upload_wordpress_ai_alt_text_source()` transport. That method sends one
short-TTL `media_upload_request.v1` image upload through
`POST /v1/runtime/media/uploads`, validates the returned same-site available
artifact against its media kind, MIME, byte size, checksum, identifier, and
expiry, and returns only the bounded artifact descriptor. It is not a generic
upload API or artifact registry. External image URLs, attachment URLs, Data
URLs, caller-supplied base64, arbitrary file paths, and compatibility fallback
shapes are rejected before Cloud execution.

The installed upstream WordPress AI alt-text ability currently converts its
local file reference to a Data URL before selecting an AI Client model. The
addon must not override or short-circuit that ability through
`wp_pre_execute_ability`, because that would make the addon responsible for
upstream validation, permission, and result semantics. Eliminating the
upstream transient base64 allocation therefore depends on a future public
attachment-reference model seam. This known upstream cost does not change the
Addon transport contract: no Data URL or base64 crosses the Cloud boundary.

Only after upload succeeds may `alt_text_suggest` execute. Its scene request
contains exactly `source_artifact_id`, `prompt`, and the optional bounded
`filename`, `title`, `existing_alt`, `existing_caption`, `locale`, and
`max_tokens` fields. Alt-text requests normally use
`data_classification=internal`; when their bounded text context contains an
obvious personal-data value, they use `data_classification=pii` with
`storage_mode=no_store`. They remain `suggestion_only`; the addon does not
become a generic vision provider or router, write media metadata, or own final
approval.

Input must use the platform-neutral
`contract_version=cloud_connector_runtime.v1` envelope and one of the supported
WordPress task surfaces:

- `title_generation`
- `excerpt_generation`
- `meta_description`
- `content_summary`
- `content_rewrite`
- `content_classification`
- `comment_moderation`
- `comment_reply_suggest`
- `alt_text_suggest`

The method projects accepted requests into a fixed runtime payload:

- verified top-level `site_id`
- `ability_name=npcink-cloud/connector-runtime`
- `channel=editor`
- `execution_kind=text` for text tasks or `vision` for `alt_text_suggest`
- `execution_pattern=inline`
- `data_classification=internal` with `storage_mode=result_only` for ordinary
  editor scenes
- `data_classification=pii`, `storage_mode=no_store`, and `retention_ttl=0`
  when the normalized scene contains an obvious email, phone-number, or
  national-id-like value
- `input.site_url=untrailingslashit(home_url('/'))`
- `input.platform_kind=wordpress`
- `input.connector_id=npcink-cloud-addon`
- `input.connector_version=<active addon version>`
- `input.suggestion_only=true`
- `input.operation_contract.contract_version=wordpress_operation.v1`

Provider fallback posture is owned by the selected Cloud profile/runtime. The
Addon does not send a local `policy.allow_fallback` override for this connector.
The personal-data check is a lightweight transport backstop aligned with the
Cloud runtime guard, not a general DLP classifier or a new local content policy
surface.

The nested operation contract has exactly `contract_version`, `task`, and
`request`. Platform identity stays in the connector envelope; native text uses `task=text_generation` with one `source_text`, optional
`system_instruction`, and bounded output schema, MIME, token and temperature
settings. WordPress owns normalization and scene instructions. Retired
per-feature tasks and context fields are rejected; there is no fallback to an
old contract. Other capabilities keep their own request shapes.

For `text_generation` the Addon omits missing or blank `profile_id` instead of
inventing `text.ai`. Cloud `0410e88e` resolves the operation to `wp-ai.short-text`
with or without that hint. Explicit caller values still travel as before; they
do not override Cloud routing. Other operations retain their defaults. If a
supported server rejects omission, compare Addon `992c9cc` request guards and
retest signed dispatch and receipt recovery before restoring the default.

The method rejects generic chat or provider-control fields such as `messages`,
`conversation_id`, `session_id`, `thread_id`, `tools`, `tool_calls`,
`functions`, `function_call`, `stream`, credentials, cookies, nonces, and signed
headers. It also bounds source/prompt/body size and clamps timeout to 60
seconds, retention, and retry values.

Source-text tasks now accept 50,000 Unicode characters including markup, with
an independent 12,000-character system-instruction cap and a 512 KiB caller
UTF-8 JSON envelope; the fixed normalized identity wrapper adds bounded overhead. The signature covers the exact transmitted body; Chinese is not
expanded into JSON Unicode escapes. Non-source prompt/ALT and image character limits,
output budgets and the maximum 60-second text timeout are unchanged. Model
context capacity is checked separately in Cloud and may reject smaller inputs.
No automatic truncation or multi-call chunking is introduced. See the Cloud
[long-text contract](https://github.com/npcink/npcink-ai-cloud/blob/master/docs/wordpress-text-input-limits-v1.md)
for cross-repository rollout and regression requirements.

Text and alt-text consumers accept one result shape only:
`response.data.result.contract_version=cloud_connector_result.v1`,
`suggestion_only=true`, `connector_id=npcink-cloud-addon`, and an
`operation_contract` whose `contract_version=wordpress_operation.v1` and task
matches the current request. Only then is output read from
`response.data.result.output.output_text`. Legacy result layouts are not read.

When Cloud projects provider-call metering onto the same envelope, optional
`response.data.result.usage` may appear beside `output` with integer
`tokens_in`, `tokens_out`, and `total_tokens` (sum of all provider calls for the
run; cost is omitted). The WordPress AI request-log bridge maps `tokens_in` →
`tokens_input` and `tokens_out` → `tokens_output` when that object is present,
and leaves TOKEN empty when Cloud omits `usage`.

Native text does not accept a Site Knowledge style hint. The explicit
registered Ability path continues to carry required `site_factual_evidence`
for a factual consumer such as Toolbox `site_answer`; it cannot be downgraded
to style. See the [retirement record](wordpress-ai-standard-connector-contract-v1.md#retirement-record).

Image generation input must use
`contract_version=image_generation_request.v1`, `task=image_generation`, and a
single text prompt. The addon projects accepted requests into Cloud's existing
`npcink-cloud/generate-image` runtime ability with
`execution_kind=image_generation`, `channel=wordpress_ai_connector`,
`storage_mode=result_only`, and `policy.allow_fallback=false`. The addon does
not choose provider keys or expose model routing; Cloud owns image-generation
provider/profile selection. The image generation seam rejects generic chat,
tool, stream, and credential fields, clamps image count to 1-4, clamps timeout
to 90 seconds, and does not support reference-image refinement.

Toolbox image generation input uses the same `image_generation_request.v1`
contract and `task=image_generation`, but the addon projects it as
`channel=toolbox_image_generation` with one allowlisted `source_surface` such
as `toolbox_featured_image`. It returns only the Cloud runtime response;
Toolbox must still normalize generated assets into `image_candidate.v1`, and
any media import or featured-image adoption remains with the local
Core/Adapter/Abilities path.

The optional PHP AI Client provider may call this helper only when the current
call stack originates from a known WordPress AI plugin Ability class and maps to
one of the supported task surfaces. Direct free-form `wp_ai_client_prompt()`
calls, chat history, tools, and web search are rejected before a Cloud request is
made.

For structured WordPress AI scenes, the addon sends only a shallow
`response_format` hint such as `json` or `text`. It must not forward the AI
Client's full `output_schema` into Cloud public runtime input; schema ownership
and response parsing remain with the WordPress AI ability surface.

## Boundary

The client must not add workflow repair, workflow/task queue operations,
scheduler truth, approval operations, billing mutation, prompt mutation, router
mutation, preset mutation, or WordPress write methods.

The private request helper must reject any signed path outside the endpoint
mapping above. In particular, it must reject workflow runtime, generic artifact,
support-bundle, generic file-upload, database-export, raw-payload, approval,
proposal, billing-mutation, prompt, router, preset, and WordPress write
endpoints. The sole upload exception is the named, image-only, short-TTL
`upload_wordpress_ai_alt_text_source()` method above; it must not be widened
into a caller-selected endpoint, media kind, retention policy, or registry.

## Media Derivative Transport

`Npcink_Cloud_Media_Derivative_Transport` is a bounded host-facing helper
for the local ability `npcink-abilities-toolkit/build-media-derivative-cloud-request`.

It may:

- validate the read-only ability output;
- reject payloads that include credentials, Authorization data, or signed
  headers;
- reject unverified Cloud credentials before dispatch;
- attach a host-supplied source upload or short TTL source artifact id;
- attach an optional host-supplied watermark upload or short TTL watermark
  artifact id when the ability response includes a watermark plan;
- upload bounded source bytes through `POST /v1/runtime/media/uploads` and
  dispatch the artifact-referenced job through `POST /v1/runtime/media/jobs`;
- pull one non-expired derivative artifact through
  `pull_media_artifact(string $artifact_id, string $trace_id = '')` and the
  explicit signed `GET /v1/runtime/media/artifacts/{artifact_id}/download`
  endpoint, verify its bytes and decoded image, and only then call
  `acknowledge_media_artifact_delivery()` through the independent
  `POST /v1/runtime/media/artifacts/{artifact_id}/delivery-ack` resource;
- convert a Cloud derivative artifact descriptor into a Core-ready local
  proposal payload.

The upload response must be the exact 11-field `media_upload_result.v1`
artifact: `artifact_id`, `media_kind`, `status`, `content_type`, `format`,
`width`, `height`, `filesize_bytes`, `checksum`, `expires_at`, and `purged_at`.
An upload accepted for a new media job must report `status=available` and
`purged_at=null`; the former exact 10-field shape, lifecycle aliases, and
additional fields fail closed.

It must not:

- call the ability itself;
- upload or download bytes through undocumented or generic Cloud endpoints;
- own a source media registry or logo registry;
- persist proposals;
- approve proposals;
- replace attachment main files;
- update `_wp_attachment_metadata`;
- perform any WordPress write.

The proposal payload generated by this helper always reports
`final_write_owner=local_wordpress_host` and `default_action=preview_only`.
Dispatch and run-status reads return the exact eight-field public projection
`run_id`, `status`, `job_type`, `created_at`, `updated_at`, `artifact`,
`warnings`, and `error`. Status projections always set `artifact=[]`, including
for `succeeded`, `failed`, and `canceled`; terminal error facts remain bounded
inside `error`. Only the separate run-result read may populate `artifact`.
The final Cloud result is accepted only as the exact
`media_derivative_result.v1` envelope with
`artifact_type`, `contract_version`, `workflow_metadata`, and `artifact`.
Its artifact is the exact 12-field Cloud descriptor: `artifact_id`,
`artifact_reference`, `expires_at`, `suggested_filename`, `filename_basis`,
`mime_type`, `format`, `width`, `height`, `filesize_bytes`, `checksum`, and
`processing_warnings`. Image facts are rejected when either axis exceeds 8192
pixels or total area exceeds 16777216 pixels. The Addon projects that once into the exact local
11-field proposal descriptor by removing `artifact_reference` and replacing
the prefixed checksum with lowercase bare `sha256`.

`npcink_cloud_addon_receive_media_derivative_artifact()` accepts only that
exact local 11-field descriptor and returns exactly `artifact_id`, `contents`,
`mime_type`, `width`, `height`, `filesize_bytes`, `sha256`, `expires_at`,
`transfer_evidence`, and `delivery_ack`. Every media POST and signed pull uses
a fresh nonce independent from trace and idempotency. The ACK uses its own
idempotency key, has scope `verified_transfer_only`, and must return
`artifact_expires_at` exactly equal to the reviewed local 11-field descriptor
expiry. It may neither shorten nor extend that expiry, including when the
preserved artifact lifetime exceeds six minutes after acknowledgement.

## Article review check selection (2026-11-01)

The existing fixed `npcink_cloud_addon_execute_toolbox_article_review_runtime`
facade accepts the nonempty unique ordered subset `language,logic,content_risk`
in `checks`. The canonical snapshot SHA binds this selection. Old language-only
requests remain unchanged; malformed order/duplicates/unknown checks fail before
signing. Same inline pii/no_store/retry-zero/fallback-disabled runtime.
Cloud owns analysis, Toolbox validates/display only, authors manually edit.
No prompt, policy, registry, write or model selection moves into Addon.
New combined clients need a compatible Cloud runtime; no automatic retry/fallback
or Addon version gate is added.

### Single-image preview purpose — 2026-11-12

`npcink_cloud_addon_dispatch_media_derivative_cloud_request` accepts an optional
final `processing_purpose` argument, `save_as_new.v1`. It is transported on the
existing media job contract only for manual, preserve-dimensions single-image
compression/conversion or watermark previews, with a 30-minute result TTL.
Crop and auto-safe remain paused. Batch and governance submission transports and the inspection retry method have been removed.
The complete predicate is checked before uploads and before signing; missing or
unknown purposes do not unpause anything. Historical artifact delivery remains
available. Core approval and Toolkit new-attachment writes stay in WordPress.

### Localized input budget correction — 2026-11-17

Other text tasks keep 12,000 prompt characters with a 128 KiB caller envelope;
ALT keeps its 24,000-byte envelope and 500 prompt characters. Both image surfaces
keep 4,000 prompt characters with a 64 KiB caller envelope. Article review keeps
its 120,000-byte envelope and existing UTF-16/block/raw-byte bounds. These three
transports measure and transmit Unicode as UTF-8 JSON, signing the exact final
body. Schema projection likewise matches Cloud's 12,000 UTF-8-byte budget.
Bounded text no longer falls through from a successful character check to an
accidental byte cut. Tests include Chinese and supplementary Unicode with and
without mbstring. See the Cloud
[limit audit](https://github.com/npcink/npcink-ai-cloud/blob/master/docs/wordpress-input-limit-audit-2026-11-17.md)
for confirmed reproductions and separate unresolved Toolbox findings.

## Approved text-budget follow-through — 2026-11-17

Development candidate, not a production release. Formatting facade now accepts
up to 50,000 Unicode code points including HTML and 256 KiB UTF-8 source bytes;
exact source/hash/contract checks remain. Cloud/PHP/browser output consumers cap
formatting candidates at 512 KiB UTF-8. No prompt or WordPress write ownership
moves into Addon. Whole-text WordPress transformations now surface structured
`provider.output_incomplete` / `provider.output_too_large` errors with localized
next steps; partial results are not adopted and upstream usage remains recorded.
The default output token budget is owned by Cloud; title/summary/ALT remain short.

Current budgets and layered evidence supersede the preceding 12k output-clipping
checkpoint; see [Cloud's authoritative contract](https://github.com/npcink/npcink-ai-cloud/blob/master/docs/wordpress-text-budget-followthrough-2026-11-17.md)
and compatibility matrix. Existing pauses and reviewed write ownership remain.

## Smart Ask WebP preview pilot (1–5 images)

`Npcink_Cloud_Media_Batch_Transport` is a server-side PHP integration seam,
not a REST endpoint or registry. It requires
`NPCINK_CLOUD_ADDON_MEDIA_PREVIEW_BATCH_PILOT === true` and a `local` or `development`
WordPress environment, plus an existing verified connection. The matching
Cloud development pilot must also be enabled. No setting or production
support is introduced, and the older media execution pause stays in force.

1. Call `upload_source($file, $upload_key, $trace_id)` for each previously
   authorized JPEG/PNG. This uses the existing signed upload and local checksum
   verification, returning only `artifact_id` and `sha256`. Complete all
   uploads before taking an activity slot. This PHP method is not an authority
   to choose or disclose a site's media; the host must enforce that boundary.
2. Persist the site/operator/conversation binding, the ordered source manifest,
   and a stable key **before** calling `submit($sources, $key, $quality, $trace_id)`.
   Use 1–128 ASCII letters, digits, dots, underscores or hyphens (except `.` and `..`).
   Colons would be encoded outside the lookup allowlist and are rejected before POST.
   It sends one signed POST for 1–5 distinct ordered sources with one WebP
   quality setting (default 82), and preserves the returned run identifier.
3. `status($run_id, $trace_id)` reads that run; if its admission response is
   uncertain, `recover($key, $trace_id)` uses the same unmodified key on the
   signed run lookup, checks the returned kind and key, then reads batch
   status. Both methods are strictly GET-only. A missing receipt does not prove
   that a concurrent admission failed and never triggers a replacement POST.
   Never source either identifier directly from model output or an unbound
   browser parameter. A locally invalid or unavailable response is not a new
   authorization to run the task.

The transport returns a bounded receipt (`run_id`, `status`, `outcome`, counts,
ordered items and `idempotent_replay`), not raw Cloud run fields. Use `outcome`,
not parent `status`, to distinguish complete and partial processing. Match
item positions to the persisted source order. A successful item can be
unavailable after artifact expiry; nothing downloads, regenerates, or adopts
artifacts on a status read. The receipt is not an approval or a write plan.

## Smart Ask 双图预览（2026-12-21，开发候选）

基线 `1c8bb43`。Toolbox `5950f6d6` 的 `Smart_Ask_Media_Batch_Preview` 仍需要双图提交和只读找回；旧 `23e9e43` 的 `/media/batches` 包含已退役的执行标识，保持拒绝。仅复用签名传输、按键找回及产物校验，绑定新 `/v1/runtime/media/preview-batches` 及其精确 run ID 查询，拒绝历史回执。仅显式开发试点，不触发规划、审批、写入、逐张回退或自动重发。验证默认关闭、签名、错误响应、跨任务混淆及恢复；回退关闭试点，保留记录。

验证基线已快进至 `95f2ad4`，实现 `8e45c99`。独立开发常量 `NPCINK_CLOUD_ADDON_MEDIA_PREVIEW_BATCH_PILOT` 默认未开启，旧常量不能启用新请求。只接收 `media_preview_batch` 和 `media_preview_batch_result.v1`。`php tests/run.php` 与 PHPStan 通过；隔离 Cloud `5b8610a1` 真实双图 JSON 回放通过，HTTP 为替身，非共享站点或上线证明。未执行生产调用、站点写入或发包。

复审 F1：仅首个按键查询的 `404 / runtime.run_not_found` 表示键未命中。已确认任务后状态读取 404 返回 `cloud_media_batch_status_unavailable`，不再返回可触发首次提交的错误组合。HTTP 替身回归先复现再通过：状态缺失仅两次 GET；全套 `tests/run.php` 和 PHPStan 通过。此修复不改变计费或站点授权。

P14（基线 `93257f48`，Toolbox `0ec5c5f`）：同一签名试点由固定双图调整为 1～5 个唯一有序源。提交回执与原数量一致，查回由持有原始清单的 Toolbox 核对；保留逐项位置、状态合计、摘要和非生产开关。不拆批、不写站点。用本地 HTTP 替身验证尺寸边界与错单，回退时先停新增数量并查完在途任务。

本地验证：批次 HTTP 替身用例、`php tests/run.php` 与 PHPStan 通过。未连接真实站点。

## 2026-12-23 文章审阅 v2：职责调整归档（实施前）

基线 Cloud 6aa041fd、Addon dc9911a、Toolbox 2e068de5。原发布前检查由
Rest_Editor_Content_Support 经 Addon normalize_toolbox_article_review_request
签名到 `/v1/runtime/execute`，Cloud `article_review/contract.py` v1 持有两份提示词，
按 kind 分类、审核跨度、生成严重度与操作策略，Toolbox 又按原文、类别和跨度复核。
无外部用户，决定删除重复实现而非停用审阅。通用文本调用不能替代现有的快照定位和隔离策略。

计划：Toolbox PHP 固定生成指令（非 REST 入参），Addon 校验、签名，不解释业务。
`article_review_cloud_request.v2` 哈希绑定 [版本,语言,checks,instruction,块三元组列表]，
指令最多 4096 UTF-8 字节。扩展模型输出每条声明 check，纯语言保持原模型格式。
Cloud 保留严格 JSON、所选类别覆盖、UTF-16 引文定位和资源限制；
`article_review_cloud_result.v2` 不再赋予 id、严重度、不确定性或操作权限。
Toolbox 判定类别、语境和证据充分性并生成原只读报告；不搜索、改稿、保存或发布。
保持 wp-ai.editorial、pii/no_store、30 秒、零重试、禁回退和既有预算计费。

验证计划：离线三仓往返、单项和组合、错版/伪造/拒绝、无写入与脱敏测试。
经另行授权后同窗按 Cloud → Addon → Toolbox 切换，错版仅审阅不可用，本地检查继续；
不做双读。若错判、外发或计费异常，停用调用并反序整组还原上述基线对应变更，
仅凭真实任务失败或上游协议变化重开，不从历史 v1 文档复原第二份提示词。

### v2 本地实施回填（归档 fcc8b78 后）

签名前已强制 v2，拒绝错版、空白、非字符串、超长或哈希不匹配的指令。
本机 test:all、PHPStan、wporg、POT、打包复验、Playground 和三仓六例离线往返通过；
保持 30 秒模型预算及 40 秒 HTTP 等待，不表示共享环境或真实模型验收。

## Managed-agent HTTP harness (candidate only, 2026-12-30)

`tests/managed-agent-harness.php` is a CLI fixture, not a plugin entry point. This test-only change does not ship the managed-agent runtime. Use the paired Cloud `test_managed_agent_shared.py` on trusted **candidate** checkouts with PHP cURL, the Addon managed-agent filter/client and endpoint policy, Toolbox Smart Ask managed entry and Toolkit public article projection. A standalone checkout without the Addon candidate must fail before any request. Do not register this fixture in the release manifest.

The `--shared` loopback case uses synthetic settings, a WordPress HTTP test callback and the signed Addon body. Only the two fixture paths on the local Cloud test port may receive it; no proxy, redirect, live provider or real credentials. Check both normal delivery and the emergency-stop 403. The fixture does not establish native WordPress HTTP delivery, actual Zhipu charges or WordPress review and adoption. Keep the offline guard and prior hosts until those contracts and pending receipts are verified. Rollback removes only the fixture and this note.

### G1: signed WordPress HTTP API, simulated Cloud only

The preceding test-only note describes #462. This Addon candidate supplies the `npcink_managed_agent_step` filter. It rejects requests unless the development pilot is explicitly enabled, WordPress is local/development, the user is an administrator with `manage_options`, and the verified connection has Site Knowledge consent. Caller inputs are `task_id`, `action` (`start` or `poll`) and `task` on start only. Only the Addon constructs tool submissions. A late `pre_http_request` guard rejects unhandled requests; this is not live dispatch. A transport failure with unconfirmed dispatch returns `managed_agent_receipt_unknown`, not a successful or empty result. Do not retry start or resubmit tools; poll the original task while local state is available. Revocation blocks delivery.

For `search_articles` only, `waiting.calls[]` must carry a Cloud-issued `search_key` (`managed-search-` plus 32 lowercase hex digits). During that one synchronous Toolbox lookup the Addon uses it as the signed `/v1/runtime/execute` idempotency key. A successful response supplies `data.run_id`, returned as `results[].search_run_id` beside `id` and `data`, never in the provider tool data or article reads. Missing keys block execution; missing receipts, changed visibility/order or revoked consent block submission. An empty successful search still requires a receipt. The request-local slot is cleared even on failure. Ordinary searches retain their existing key generation. Only Cloud can verify ownership and persist the parent/child link. Older unkeyed simulations are not a fallback.

`php tests/managed-agent-harness.php --g2` exercises the signed fixture; append a trusted Toolbox checkout path to use its native article search instead. Neither mode opens a live Cloud connection.

With the repository Playground CLI and WordPress cache available, `bash tests/playground/managed-agent.sh` boots disposable WordPress 7.0.4 / PHP 8.2 and mocks Cloud at the Core HTTP filter. It checks signatures, default denial, HTTP 403, lost receipt, poll-only recovery, unkeyed rejection, one signed search and receipt, replay rejection and in-request revocation. No actual Cloud, provider, billing, persistent parent linkage or editor adoption is tested. To withdraw, stop new starts, reconcile pending receipts and revert this candidate; keep the prior hosts and tests.

### 2026-12-31 Smart Ask fixture transition

At `ce5333f` only the `--shared` CLI fixture emulates the separate Toolbox dialog's WP request and task ticket. Toolbox `817a0c93` is the rollback pair. The approved single Smart Ask entry replaces that dialog; call its internal validated step in the fixture, keeping the real Addon filter, signed requests, consent, replay checks and no live HTTP. Verify browser authorization separately at `/smart-ask`; never replay outstanding tasks. Restore the fixture only with the earlier transport if a genuine caller requires it.

The consolidated candidate reuses `fa91a4c` search-key binding and the G2 delivery patch. `search_articles` requires the task-scoped `search_key`; the signed native lookup returns the matching `search_run_id`. A requested delivery acknowledgement is internal to Addon and binds the exact answer digest; it does not prove browser display, user adoption or a production charge. `--shared` now passes a request array and independent task ticket to Toolbox; a mismatched ticket still fails before transport. Offline checks with Cloud `7596a83a`: answer, no matches, revoked consent, lost receipt and signed delivery passed. No live route enabled.

### Signed development transport decision (before implementation, 4ccfd0f)

`Npcink_Cloud_Managed_Agent::step` currently blocks every unhandled HTTP request, including the signed client and Toolkit public body read. The loopback fixture injects responses and cannot show that this guard permits delivery. Retain offline mode and pending receipts. For a separately approved development host only, bind transport to the verified connection, blog, user and question. Allow only the signed runtime calls and the anonymous current article projection, not arbitrary HTTP. No browser grant, retry, credential copy or new registry. Check a mismatched grant, normal delivery, separate ledger entries and stop behavior. Remove the host grant to stop; revert to this baseline if any scope leaks. Reconsider wider access only with actual integration evidence and authorization.

Local candidate after `5de6fb7`: default offline behavior above remains. Only a trusted development host may define `NPCINK_MANAGED_AGENT_HTTP_GRANT` as SHA-256 of the existing actor digest, a colon and the exact approved UTF-8 task. This is not a provider credential or cost authorization. The transient binds that digest to the task; a changed grant cannot continue it. Keep the existing outbound policy, signed POSTs and Toolkit's anonymous public post projection. Reconcile pending receipts before changing the grant. Cloud separately binds a single task ID. The paired `dispatch_http` case uses PHP cURL after the guard, without a response-injecting filter. Wrong question and unrelated public read blocked; synthetic delivery and separate billing passed. Native WordPress networking and paid calls remain unverified.

Review follow-up: grant a single POST only while the matching signed client call is in progress, with the exact path and encoded body (including the task and action), and the reserved idempotency key for search. The direct loopback rejects a different task, unrelated execute, changed search key and second send. Only a refusal before starting may mark `not_started`; generic denial after dispatch must preserve the caller's receipt.

### 开发站管理员限时问答

逐题授权保留。仅 development 受信宿主可为指定站点、连接和管理员创建至多一小时的随机临时委托，Cloud 另由私有控制连接限制任务数和期限。页面只展示原费用提示；实际请求限定登录管理员、已授权的 Toolbox Smart Ask POST 和原费用凭证，继续按次核验文章共享、身份与签名。工具另计、签收 5 积分；过期或撤销后不重启未知请求。删除对应临时委托并关闭控制连接即可停止；不删除历史回执。没有浏览器发放接口或生产开关。离线验证见 `tests/managed-agent-harness.php --browser`。

### 2027-01-01｜日常智能提问（改动前归档）

Addon `c4509526` 的 `browser_scope` 依赖开发宿主发放的小时 transient；Toolbox `3f986842` 普通问题自动携带旧费率 nonce，提示固定检索费。119 已成功签收，但授权过期后不能自行再问。计划改用原页面主动选择、当前登录和共享权限，Cloud 复核站点、签名键、管理员与账户预算。完整签收 5 分，独立检索按统一标准用量计费。原 REST、回执、同源、正文公开性和撤权检查不变；不把旧凭证升级为新授权。验证未选、旧页、重放、撤权及续查，排空旧任务后切换。回退先停新请求、核账并恢复匹配费率的三仓版本，只有真实误用证据才重开临时委托。

本地候选：删除浏览器临时授权 transient 的读取，日常 actor 使用单独的 `daily-actor:v4:` 域，登录会话只绑定本地费用证明及在途回执，不复用旧 CLI 试验身份。离线 `--browser` 验证普通问题不激活、缺证明、跨站、撤权及续查；CLI 合成夹具保留。仅开发环境，未切换共享服务。

### 2027-01-01 智能提问直接发送（变更前归档）

恢复点 Cloud a35706299、Addon 6540985、Toolbox c4afef23。此前 Smart Ask 逐题勾选，Addon 验证页面条款后直送，Cloud ManagedBinding 指定单个 actor。用户确认这两项人为选择不适合日常使用。拟移除个人白名单和勾选控件，沿用原提问入口、页面费用说明、现有模型分类和签名任务；只有本站文章路由使用托管执行，不在失败后再跑传统问答。其他入口和离线回放不新增授权。

保留开发环境限制、站点与密钥、管理员及共享权限、会话和任务所有者、在途回执、积分和供应商预算。上线前验证普通问题、跨人拒绝、旧页面、撤权、重复提交及签收；不迁移历史账目。有在途先排空，异常停用并成组恢复上述版本。只有真实权限或计费证据表明需要逐人限制时重开。此处不是部署或实测记录。

本地候选核验：站点和签名密钥保持固定，两位管理员各自重复启动仅创建各一个模拟会话，交叉查询拒绝。原勾选入口移除，旧 `agent_fee` 仅用于拒绝旧页面。普通问题和文章任务各分类一次，后者不再调用传统问答，失败不回落，未决重提只轮询。离线 CLI 真实 HTTP 限回环测试，仍保留签名；未扩大站点共享范围。两插件 `composer test:all`、智谱跨仓模拟 17 项通过。119 普通分类仍依赖一次性许可，未改该网关、未验证真实费用或生产，不代表普通安装已能自助。

### 119 普通首问分类（2027-01-02）

5a5fafa 的浏览器入口已验证共享与登录，但智能提问在付费分类之前还需重验，且原 smart_ask_ 请求的 10 秒传输余量未覆盖 smart_ask_direct_。沿用签名客户端、同一页面告知证明和当前站点/用户/会话，不继承其他入口许可；只补原分类的 HTTP 等待时间，不延长模型 15 秒预算或重试。以浏览器模拟撤权零发送、作用域切换、原超时回执和其他入口不变验证。配套回退到上述版本和 Toolbox b05ac0b5，先排空在途请求。

### Smart Ask: cold article status (119)

At `2af6d1a` a signed first question classified once, started a task and reserved a search call, but the missing site status stopped it before search HTTP. This is not a zero-hit result. Before starting an eligible browser article task, reuse the existing locked status read on absent/stale cache only. Keep the existing Cloud grant, scope, session, sharing and per-search checks. Refresh the projection only: no binding changes, capture resolution, refresh hooks, indexing or task replay. Denial or read failure must stop before start. Verify signed cold/warm paths, denial and revocation separately from live acceptance. Revert the paired bridge changes together if the status projection affects delivery; never resubmit an unknown task.

### Managed Smart Ask public references (before implementation)

At `5e9e210` the local browser bridge returns only answer text, so Toolbox cannot distinguish IDs in model prose from actual reads. Reuse the task transient, existing visibility check and successful receipt. Mark only completed public body reads, never reserved calls or title hits. Return local ID and title only to the same browser actor on success after rechecking visibility. No extra body read, Cloud field, session, fee or stored title. Test hidden posts, unknown outcomes and forged IDs. Roll back this optional projection independently; older tasks without markers remain text-only.

Local result: after a confirmed body submission the existing reservation carries a read marker. The signed browser fixture read two bodies once each, then hid one draft; only the remaining public article was returned. Search hits alone and Cloud-supplied references produced no links. Browser, G2 and PHPStan passed. No live task or shared-site change.

### Smart Ask admission errors (before change)

`b65e0ee` strips Cloud codes in exchange. Only an explicit start budget or commercial quota refusal proves non-admission. Map exact HTTP/code pairs locally, not messages. Other service errors, tool submission, delivery and lost responses cannot release the task. Test signed responses and unknown outcomes. Revert the mapping independently if the envelope changes.

Local verification: signed start fixtures distinguished budget, quota, generic denial and mismatched status. Poll did not release a receipt on the same budget code. No live dispatch or configuration change.

An exact browser start 429 commercial.concurrency_exceeded is also a confirmed refusal before run creation. Generic 429 and later steps retain the receipt.
