# WordPress AI standard text connector

Use WordPress **Settings → Connectors** (`wp-admin/options-connectors.php`) to
find the existing Npcink Cloud connector card. Connection data stays in Cloud
Addon; the Connectors page is not a model API endpoint. No new UI or duplicated
editor button is needed.

This is the default native text path in the local development source. Use a
matched Cloud build that understands `text_generation`. There is no pilot switch
or automatic retry through the old path. This is not a release announcement.

For a validated native `ai/` text Ability, Addon keeps host authorization and
transports one user prompt, system instruction, JSON output configuration and
bounded model options as `wordpress_operation.v1` / `text_generation`. It does
not send the Ability-to-task mapping, per-scene attributes, or style controls.
Cloud returns a suggestion; the official editor retains interpretation,
review and all WordPress writes. If a native function needs a different model
capability, this text path does not make it compatible by itself.

- Meta description and paused specialist aliases are blocked before transport.
  Editorial Notes remains on its legacy path so that both its review-type and
  returned-suggestion guards remain intact. ALT and images keep their existing
  model paths. Third-party namespace, chat history and tools are out of scope.
- Toolbox registered task callers and their `ai_task_contract.v1` are unchanged.
- Standard text generalizes the old title receipt recovery, using the same
  signed receipt and result reads, regardless of the native Ability. For an
  authenticated user, the matching connection, Ability, validated input and
  model request identify a 15-minute window. WordPress stores a keyed
  fingerprint and the original idempotency key, not the prompt or result.
  A repeated matching action checks the existing run without sending a second
  execution. Missing receipts stay pending; omitted or expired results are
  reported as unavailable. This is post-failure recovery, not a simultaneous
  request lock or a guarantee beyond the transient window.
- See the [retirement record](#retirement-record) for old implementations and
  when to revisit them.

`composer run test:contracts` covers the default path and receipt recovery with
fixture HTTP. Earlier isolated checks used synthetic replies. On 2026-12-09,
WordPress 7.1.4 / AI 1.5.0 used the official editor buttons for title, excerpt,
body summary and ALT with real local model replies through signed Addon HTTP.
The three text buttons all sent `text_generation`; ALT used `vision.ai`.
The title stayed in the review dialog; WordPress applied the excerpt and body
summary to the draft. The ALT suggestion populated the media form but was not
saved. The image-generation screen reported no capable connector; no image
model was called. See the Cloud history record
`docs/history/engineering/2026/wordpress-ai-standard-connector-local-2026-12-09.md`
for the run IDs and limitations. This was not a Portal connect, billing, M4,
production or human adoption check.

## Retirement record

The prior implementation is recoverable at Addon Git revision
`8417ed184b4a45dac42c47d1334e228fc3e7920b`, principally
`includes/class-cloud-wordpress-ai-text-model.php`, with the old tests in
`tests/behavior-wordpress-ai-connector-result.php` and
`tests/behavior-wordpress-ai-title-recovery.php`.

| Disposition | Old entry and implementation | Why and what replaces it |
| --- | --- | --- |
| Deleted from the native text model | Editor Ability → `Npcink_Cloud_WordPress_AI_Text_Model` → `npcink_cloud_addon_project_ai_task_contract()` → scene fields and the registered-task helper. This rebuilt excerpt/meta source from validated input or `get_post()` for older AI, added existing titles, rewrite actions, target language, taxonomy constraints and note instructions. | The host already owns the prompt and output configuration. Forward them once. Meta description remains paused; Editorial Notes retains its task, JSON format and pause guards. |
| Deleted style injection and old caller compatibility | Native title/summary attached `site_title_style` / `site_summary_style` hints when Site Knowledge delivery and generation-reference permissions allowed them. Cloud resolved and applied eligible references. The Composer A/B evaluator temporarily varied that permission and compared output on published posts. | Standard text does not add a second prompt or look up style. Retired task IDs fail before HTTP even with a projection; no compatibility switch is needed in development. Public Site Knowledge sync and required factual evidence for explicitly registered callers remain distinct and supported. |
| Deleted native per-feature output overrides | `valid_editor_output()` rejected generic, multiline or marked-up block labels, and checked revision summaries for typed `summary`/`changes`, leaving revision IDs to the host. | The native result parser owns interpretation and sanitization; Cloud still validates the supplied text/JSON contract. |
| Replaced title-only receipt path; deleted the temporary switch | `execute_title_runtime()` keyed the ambiguous dispatch to draft and user; the isolated pilot introduced a separate flag in `wp-config.php`. | Shared text receipt recovery keeps the signed read-only lookup. No switch, second dispatch, result storage or schema migration. |

The Addon’s last bundled migration table and the removed A/B evaluator can
be recovered at `a34bae256b1f4987890051419496fd057d90bf5d`:
`includes/class-cloud-ai-task-contract.php`,
`includes/class-cloud-runtime-request-guards.php`, and
`scripts/eval-wordpress-ai-generation-reference.php`. The old table is not
needed by native text or by Toolbox Site Content Answer: the latter declares
a registered task with `site_knowledge_evidence` in its own Ability metadata.
Keep the explicit Editorial Notes and ALT projections; the retired ID list
is only a rejection guard and must not redispatch. Site Knowledge sync and
consent remain; only the obsolete native writing-style permission is removed.

The live CLI smoke reads the host registry and response schema and records an
observed Cloud `run_id`; it no longer infers a Cloud task from the Ability name.
Its `wordpress_ai_host_ability_smoke.v1` receipt is separate from the historical
Eval Lab scene report. Replay legacy reports offline only. For native image
previews retain only format, dimensions, byte length and SHA-256; keep the
[payload-free image receipt](history/wordpress-ai-image-generation-native-acceptance-2026-12-10.md)
and use the persisted Cloud run ID for cross-system diagnosis.

For local investigation, mount the old Addon revision in a disposable WordPress
site with a matching Cloud build. Do not re-enable paused tasks or replay an
unknown run. Revisit a narrow enhancement only after repeated native failures
on the supported WordPress/AI combination, with paired evidence that it reduces
editor correction or improves adoption. Prefer solving prompts and result
handling in WordPress instead of reviving the whole scene layer. For an older
AI release whose excerpt prompt omits its source, reproduce that case before
considering a narrowly scoped host-side fix.

### Editorial Notes prompt ownership (2026-12-21)

WordPress AI 1.6.0 builds and filters the prompt including block content and review types before passing it to the model. Never append the original block from the Ability context after that filter. Send only the supplied prompt, with the separate review-type guard, native system instruction and registered contract. The provider schema needs priority while the public Ability output schema omits it; standard text alone does not enforce the same review subset. Keep the dedicated route until output, routing and cost parity are demonstrated. Regression: `tests/behavior-wordpress-ai-standard-text.php`; rollback reference `8b9541c2` (do not reintroduce raw content on filter mismatch).
