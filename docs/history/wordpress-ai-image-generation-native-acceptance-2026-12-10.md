# WordPress AI native image-generation acceptance (2026-12-10)

Status: local development evidence only. This record does not authorize a
production release, a new M4 deployment, media import, or WordPress content
publication.

## Scope

The test covers the official WordPress AI image-generation Ability and the
existing Addon model path:

`ai/image-generation -> WordPress AI image model -> signed Cloud runtime ->
image provider -> verified local preview candidate`

Image editing, media-library import, attachment adoption, and final WordPress
writes remain out of scope.

## Original CLI evidence (`2026-12-10` UTC / `2026-12-11` Asia/Shanghai)

- Site: `magick-ai.local`.
- Ability: `ai/image-generation`.
- Contract: `image_generation_request.v1`.
- Contract source: `wordpress_ai_client_model`.
- Runtime task: `image_generation`.
- Cloud destination was the already-running M4 preview endpoint; the health
  response reported revision `628747e474ba`, `source_dirty=false`.
- Entitlement preflight: available (`ai_credits`).
- Runtime submissions: `1`.
- HTTP status: `200`.
- Native WordPress output shape: valid and non-empty.
- Decoded preview bytes: `1628523` for a decoded `1024×1024` PNG; checksum recorded in the acceptance
  report as `sha256:7ffe343899a134fc31a9411cf6c63145fc8f8b27d84a7ccf69446b15a0a4b778`.
- WordPress content state: unchanged; no post, post-meta, comment, comment-meta,
  media import, or publication was performed by the acceptance runner.
- Acceptance result: `local_verified`, `quality_status=passed`.

The acceptance runner did not expose the upstream Provider run ID or the exact
Provider/model selection in its bounded report (`provider_run_id=null`). Those are
separate Cloud-side receipts and must not be inferred from the native WordPress
result metadata. This verified the preview bytes, not browser rendering. See
the follow-up below for the matched Provider receipt and browser rendering.

## Failure found and correction

The first real run executed successfully but was incorrectly reported as
`image_generation_contract_invalid`. The runner was checking the Cloud
`image_generation_result.v1` artifact envelope at the official WordPress
Ability boundary. WordPress AI intentionally converts the verified Cloud
artifact into its native result shape (`image.data`) before returning it to the
Ability caller.

The acceptance helper now:

1. accepts the native WordPress image result for the official Ability path;
2. keeps the Cloud artifact envelope check for lower-level fixtures;
3. validates that native image data is non-empty and valid base64;
4. records byte length and SHA-256 evidence instead of emitting image bytes;
5. keeps the report bounded and prevents a multi-megabyte base64 image from
   being printed to logs.

The regression tests cover native success, invalid native image data, bounded
quality context, output sanitization, and the existing artifact contract.

## Verification commands

```bash
php -l scripts/smoke-wordpress-ai-provider-acceptance.php
php -l scripts/wordpress-ai-provider-acceptance-functions.php
php -l tests/behavior-wordpress-ai-provider-acceptance.php
php tests/run.php

WP_PATH="$HOME/Local Sites/magick-ai/app/public" \
WP_DB_SOCKET="$HOME/Library/Application Support/Local/run/<local-site-id>/mysql/mysqld.sock" \
WP_CLI_PHP="$HOME/Library/Application Support/Local/lightning-services/<php-version>/bin/<arch>/bin/php" \
WP_AI_ACCEPTANCE_USER=1 \
WP_AI_ACCEPTANCE_MAX_CALLS=1 \
WP_AI_ACCEPTANCE_ABILITIES=ai/image-generation \
WP_AI_ACCEPTANCE_IMAGE_GENERATION=1 \
composer run acceptance:wp-ai-provider
```

In the recorded run, the full Addon behavior suite completed with `5237` passing assertions and no
failed assertions in this run. The final real bounded acceptance completed with one passed case and zero failed
cases; the native output was a decodable `image/png` preview and WordPress
content remained unchanged.

## Follow-up verification — 2026-12-11

The evidence gap from the original run was closed by correlating the bounded
preview checksum and execution window with the Cloud read-only run ledger. This
is still local development evidence using the existing M4 Preview runtime; it
is not a new M4 deployment, a merge, or production evidence.

| Request | Cloud run | Status | Provider | Model | Fallback | Artifact / delivery |
| --- | --- | --- | --- | --- | --- | --- |
| Previous bounded acceptance, `2026-12-10T17:53:04Z` | `run_67227c2cbdc74f76bbc499659a5b3127` | succeeded | `siliconflow` | `siliconflow/Kwai-Kolors/Kolors` | no | 1,628,523-byte 1024×1024 PNG; delivery ACK and byte verification true |
| Official page retry, `2026-12-11T01:15:06Z` | `run_addc5ba3f76542d18f3819a25cc1e062` | succeeded | `siliconflow` | `siliconflow/Kwai-Kolors/Kolors` | no | 1,366,767-byte 1024×1024 PNG; delivery ACK and byte verification true |

The official WordPress page was used for the retry with a non-sensitive test
prompt. The image was visibly rendered in the local preview and the separate
`Save to Media Library` action was not clicked. No WordPress post, attachment,
metadata or publication write was performed by this verification.

One preceding page request (`run_5b9a0ca45b85429184a6b7761d25bbc3`,
`2026-12-11T01:13:09Z`) reached the same Provider/model but failed at
`image_generation.artifact_materialization_failed`. Cloud logs recorded
`host_resolution_failed` for `s3.siliconflow.cn`; this was an infrastructure
fetch failure after Provider execution, not a model-selection or fallback
failure. A single retry succeeded, and no configuration or security allowlist
was relaxed.

The machine-readable acceptance helper was tightened so malformed native image
results and raw Cloud image envelopes are never serialized into the report;
only bounded image metadata (format, dimensions, byte length and SHA-256) is
retained. Addon `composer run test:all` passed after this change. An actual local WP-CLI dry run with a zero call
budget skipped the quota request, submitted zero runtime calls and reported
no WordPress content changes. Avoid manufacturing another provider run just
to verify report formatting.

The loaded site used the pre-existing Addon 0.4.5 acceptance snapshot, not this
source checkout. The installed image model matched the candidate file exactly;
the broader request guard and signed client files did not. The follow-up proves
the installed browser path, while the revised runner is separately covered by
the local suite. The preview checksum and bounded execution window identify a matching run;
the fetch diagnostic needs only the hostname and reason code. In either case, do not retain the Base64 bytes, signed upstream URL, or headers.
