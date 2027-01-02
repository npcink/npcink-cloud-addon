# Agent Notes

完成启动检查后、动手前，先读 Toolbox 的[AI 产品核心开发原则（12 条）](https://github.com/npcink/npcink-workflow-toolbox/blob/master/docs/development-workflow.md#ai-产品核心开发原则)。
本地优先查 `npcink-workflow-toolbox/docs/development-workflow.md` 同名章节；本仓权限、冻结和发布要求不变。

This repository is the standalone `npcink-cloud-addon` WordPress plugin.

Cross-project platform coordination starts from
`docs/platform/README.md` in the `npcink-workflow-toolbox` repository. This
repository remains the Cloud Addon transport owner; do not expand platform,
Core governance, Toolkit ability, Adapter channel, product-surface, billing, or
runtime truth rules here beyond addon-owned connector contracts.

跨仓版本兼容以 Cloud [`docs/compatibility-matrix.md`](https://github.com/npcink/npcink-ai-cloud/blob/master/docs/compatibility-matrix.md) 为准；本仓发版后应请更新该表推荐下限。不做 `version_compare` 运行时硬拒。

## Boundaries

- Keep this addon a Cloud connector. It also owns direct use of Cloud article and image description search in native WordPress lists, including local verification. No workflow UI or orchestration. See docs/native-media-search.md.
- Do not add router, prompt, preset, approval, proposal, workflow/task queue,
  scheduler truth, workflow engine, billing truth, or WordPress write ownership.
- Bounded observability buffering and WP-Cron flushing are allowed only for
  opt-in, verified, metadata-only plugin monitoring uploads.
- Bounded Site Knowledge change buffering, WP-Cron flushing (including the
  hourly reconciliation cursor scan that replays missed public content
  deliveries), local delivery consent, and explicit administrator delivery
  intents for Cloud-owned index operations are allowed only for public content
  delivery to Cloud Site Knowledge; Cloud owns index execution, lifecycle, and
  freshness policy.
- Do not reintroduce `/v1/runtime/workflows/runs`.
- Do not expose split credential fields in the UI.
- Do not print or log the stored `secret`.
- Do not make the settings page a second control plane.
- Before changing the settings page or Site Knowledge operator surface, read
  `docs/admin-simplification-and-delivery-engineering-standard-2026-08-25.md`
  and `docs/admin-surface-standard.md` (status card = one sentence + one primary
  action; Overview usage = 本期已用 only, never 「约可再生成」; consent ask-once;
  commercial.* vs provider.* errors; self-check layout before handoff). Keep
  healthy automatic behavior quiet, expose recovery only after a real failure,
  and keep Runtime Runs and index lifecycle detail in Cloud.
- Read `docs/cloud-addon-complexity-budget.md` before expanding addon scope;
  keep security/boundary checks, but do not add product-control complexity.
- For WordPress AI plugin zh_CN compatibility strings, follow
  `docs/ai-plugin-localization-maintenance.md`; do not translate dynamic
  ability metadata in this addon.

## AI Development Rules

- New work branches must start from the latest `master`; never branch off an
  unmerged branch. Keep at most 1 unmerged branch per repo (exception: changes
  with zero file overlap may each branch from `master`).
- Start AI-assisted work with `git status --short --branch` and a compact
  change envelope: target repositories, focused module, intended change,
  explicit non-goals, public contracts touched, expected files, files or areas
  that must not change, required gates, cross-repo matrix requirement, and
  rollback plan.
- Before staging, inspect `git status --short --branch` and `git diff --stat`.
  Stage only files changed for the current task. Do not use `git add -A` in a
  mixed worktree.
- Do not run `git reset --hard`, `git checkout -- .`, or equivalent destructive
  cleanup unless the user explicitly asks for that exact operation.
- Before committing, verify `git diff --cached --stat` and
  `git diff --cached --name-only`; after committing, verify
  `git show --name-status --stat HEAD`.
- Publish pull requests with `.github/pull_request_template.md` as the body
  contract. For non-interactive AI work, prepare a completed body file and run
  `composer pr:publish -- --title "<title>" --body-file <path>`. Do not replace
  the template with an ad hoc `gh pr create --body` that omits `Scope`,
  `Boundary`, `Verification`, or `Risk`.
- `composer pr:publish` may push only the current clean topic branch, creates
  the PR, and requests squash auto-merge after required checks. It deliberately
  does not delete local or remote branches because this repository commonly
  uses multiple worktrees.
- After auto-merge is requested, inspect the complete check rollup. A merged PR
  is not sufficient evidence when a scope-relevant optional check failed. If a
  file included in `release-manifest.txt` is added, renamed, or removed, run
  both `composer run package:release` and `composer run package:verify` before
  publication and require the Release static gates result to be green.
- The cross-repository contract is
  `docs/platform/pr-publishing-standard-v1.md` in the `npcink-workflow-toolbox` repository.
- For multi-repo milestones, run the central matrix from a checkout of
  `npcink-workflow-toolbox` (or `$NPCINK_WORKFLOW_TOOLBOX`) instead of
  copying the script into this addon: `composer quality:matrix` for status
  and `composer quality:matrix:run` before cross-repo closeout.

## Current Cloud Runtime Contract

联调排障优先保留/查找 Cloud 回包中的 `run_id`；本地可读 trace 与 Cloud hex 可能不一致。

Allowed runtime/read endpoints:

- `POST /v1/runtime/execute`
- `POST /v1/runtime/media/uploads` for bounded image source uploads only
- `POST /v1/runtime/media/jobs`
- Development preview only: `POST /v1/runtime/media/preview-batches` and `GET /v1/runtime/media/preview-batches/{run_id}` (signed, disabled by default).
- `GET /v1/runs/by-idempotency/{key}` for read-only receipt recovery
- `GET /v1/runs/{run_id}`
- `GET /v1/runs/{run_id}/result`
- `GET /v1/runtime/media/artifacts/{artifact_id}/download` for bounded verified delivery
- `POST /v1/runtime/media/artifacts/{artifact_id}/delivery-ack` after byte and image verification only
- `GET /v1/entitlements/current`
- `POST /v1/observability/plugin-events`
- `GET /v1/observability/plugin-summary`
- `POST /v1/agent-feedback/events`
- `GET /v1/agent-feedback/summary`
- `POST /v1/customer-journey/events`
- `GET /v1/customer-journey/summary`
- `GET /health/live` for unsigned liveness

Connection lifecycle endpoint (outside the runtime contract, unsigned and
bounded by the outbound policy):

- `POST {base_url}/portal/v1/addon-connections/exchange` exchanges a
  short-lived portal authorization code for the wrapped Cloud API key during
  administrator connection setup. The portal `connect` redirect is a
  display-only browser link; no other portal path may be requested by code.

## Local Verification

There are two verification tiers. Do not treat the local fast gate as the
full PR gate, and do not claim CI cannot catch regressions that the PR/full
gate already covers.

Local fast gate (default handoff, `composer run test:all`): PHP lint,
`php tests/run.php` contract and behavior tests, publisher-commit tests, and
`check:boundary`. This path does not run JavaScript tests, PHPStan,
packaging, Playground, or WordPress AI compatibility lanes.

```bash
composer run test:all
git diff --check
```

PR / full gate: CI already runs the PHP contracts matrix, Release static
gates (`composer run check:js`, POT freshness, package build/verify, Playground
activation, and native MySQL reconciliation), the separate PHPStan workflow, WordPress AI
compatibility lanes, and the PR body contract. PHPStan is not part of
`test:all`; run `composer run stan` locally as described below. A closer
local pre-publish equivalent is `composer run release:verify` (the fast gate
plus JS, i18n, WordPress.org review, packaging, and plugin-check), plus
`composer run stan` and, when the change touches bootstrap or compatibility,
`composer run smoke:playground`.

For AI-plugin localization changes or an installed AI-plugin update, run
`composer run ai:i18n:check` and `composer run check:js`, inspect every audit
review group for misclassified UI copy, and verify the affected browser UI.
A dictionary entry or a domain-less/literal rescue is not runtime coverage.
Resolve the site's mounted addon path before claiming browser acceptance.
`release:verify` includes the strict UI audit; dynamic ability metadata stays
outside its fixed-UI gate and outside this addon's translation ownership.

Evidence tier requirements per change type, evidence freshness limits, and
the per-release non-AI evidence anchor are defined in
`docs/verification-evidence-standard.md`.

`test:all` includes `check:boundary`, which fails when any PHP file outside
`build/` matches the forbidden boundary pattern
`/v1/runtime/workflows/runs|\b(?:wp_insert_post|wp_update_post|wp_insert_attachment|wp_update_attachment_metadata|update_post_meta|wp_set_post_terms|set_post_thumbnail|media_handle_sideload)\s*\(`.

This is a lexical tripwire, not a complete WordPress write barrier. Keep it
fast; use code review and behavior tests for the relevant integration path.

Advisory AI review gate (run before `composer pr:publish`):

```bash
ocr review --from origin/master --to HEAD
```

Treat findings as a second opinion: fix real defects or record why they are
acceptable. Follows AI Code Review Standard v1 in `npcink-workflow-toolbox`
`docs/platform/ai-code-review-standard-v1.md`; the CI workflow posting the same
review on pull requests is advisory and never a required check.

Static analysis gate:

```bash
composer run stan
```

PHPStan level 5 analyzes first-party connector code against the PHP 8.0 support
floor, independently of the PHP version that runs the analyzer. The
`phpstan.yml` workflow fails on new findings; this policy does not change GitHub
branch protection. Shrink `phpstan-baseline.neon` rather than raising the
`test:all` limits of 38 entries and 42 suppressed occurrences.

Also run `composer run smoke:playground` when a change affects plugin bootstrap,
activation, the public connector API, the default credential/connector state,
or the supported WordPress/PHP compatibility baseline. It is a disposable
SQLite/WASM compatibility gate, not a replacement for Local MySQL, Cloud,
browser, or production evidence. For an unrelated change, state why this gate
is not applicable in the handoff or PR verification record.

WordPress AI compatibility CI lanes use the following stability policy:

- A verified documentation-only PR skips the compatibility matrix, not its
  aggregator or Release static gates. Push, nightly, mixed and
  undetermined changes still run the matrix.
- A blocking lane that runs out of its 120-second probe budget while the
  Playground CLI stays alive and never accepts a connection is retried once.
  A second identical timeout is annotated as a bootstrap incident, not a proven
  product regression. The stable-lane aggregator still fails because
  compatibility was not verified; investigate repeated incidents as CI
  infrastructure work.
- CLI exits, HTTP/response failures, archive and fixture errors, and failed
  compatibility assertions remain blocking in stable lanes. Do not extend
  the deadline or admin-merge around these checks. Release static still
  runs its independent Playground activation smoke.

The aggregator enforces the stable lanes within CI. GitHub only enforces
the configured required checks at merge time, so inspect the complete PR
check rollup before declaring compatibility verified, even on a merged PR.

Documentation may mention forbidden concepts only to describe what this addon must not own.

简化遵循「先归档、再移除、后验证」：先独立保存原实现、移除依据、替代与保留范围、回退和重开条件，移除后回填验证结果。示例：[插件事件](docs/plugin-event-retirement.md)。
