# Cloud Addon Overview recovery audit follow-up

Date: 2026-12-03. Scope: QA-01 through QA-06 from the
[hosted visual audit](https://npcink-cloud-addon-v4tg.pages.grok.bot/).
This records the local follow-up to [the November visual audit](admin-visual-audit-followup-2026-11-27.md),
not a release. Base: `dae28b2` (merged 0.4.5 candidate). At this checkpoint,
the new fixes are uncommitted and are not part of Addon PRs #388 or #389.

## Disposition

| Finding | Decision and reason |
| --- | --- |
| QA-01: Account-credit read failure | Fixed locally. Use a labeled credit-read retry instead of an icon-only action or a connection link. Keep and label the last valid reading, including zero, but do not fill a missing value. Success removes recovery feedback. |
| QA-02: Expired evidence and competing actions | Fixed locally. Put the expired-read reminder below the tabs, keep the Cloud exit secondary, and let credit-read recovery take over after a failed refresh without asking the user to reverify the site. The Checks and Connection flows remain available. |
| QA-03: Site Knowledge delivery warning | Fixed locally. Overview explains that new content may be missing from AI references. Checks retains the delivery diagnostic code; loading Site Knowledge usage keeps its own recovery and diagnostics. A credit or usage read does not recover delivery. |
| QA-04: Manual troubleshooting on an unverified site | Keep the folded fallback. The audit opened the disclosure before capturing the view; the screenshot does not establish that it was exposed by default. No route change. |
| QA-05: Legacy `tab=status` after disconnect | Deferred. The route resolves to the intended unverified view; the old parameter is a URL cleanup, not a disconnect failure. |
| QA-06: Privacy save-feedback alignment | Confirmed and deferred as a separate low-priority visual polish item. |

## Evidence and remaining checks

- Local `test:all`, PHPStan, `check:js` (42 tests), POT freshness, `check:wporg`,
  release package build/verification (60 files), and `git diff --check` passed.
- An isolated WordPress Playground with the local candidate mounted produced
  16 browser captures at 390 and 1440 px in `zh_CN` with no recorded script
  errors. States: healthy, low, exhausted, missing, stale before refresh, stale
  after failure, success after retry, and a Site Knowledge delivery failure.
  Raw evidence is retained outside the worktree as `browser-results.json` and
  captures in the 2026-12-03 Codex visualization output.
- Cloud traffic in this run was stubbed; the successful retry used a simulated
  response. No signed live Cloud recovery, real AI capability run, production
  acceptance, or final PR check rollup was verified. Real keyboard Escape
  behavior was not tested in this follow-up. The source of the repeated 503s
  from the audit remains unverified; the fixtures do not diagnose an outage.
- No bootstrap, public connector API, credentials, Cloud contract, or owner
  changed. The observed WordPress browser run is not a substitute for the PR
  compatibility lanes. No Cloud compatibility-matrix update is needed for
  this UI change; formal release is separate.

## Reuse and handoff

- Match recovery to the operation that actually failed. Test both valid cached
  data and absent data; check that success clears only the warning it resolves.
- When reviewing an external screenshot, first establish the actual connected
  state and folded defaults. When reviewing asynchronous UI, capture initial,
  failure, and recovery states, and identify any response injected by the browser.
- Living rules are in the [admin surface standard](admin-surface-standard.md)
  and [verification evidence standard](verification-evidence-standard.md).
  Before archiving, verify the exact PR check rollup and merged contents, then
  remove only the merged task's branches and worktree. Keep other tasks and
  their locked or dirty worktrees untouched.
