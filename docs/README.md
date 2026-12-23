# Documentation Index

Navigation for `docs/`. Two conventions keep this directory findable:

- Index every top-level Markdown document in the same change that adds it.
  Put dated closeouts, retrospectives, and session notes under **History**;
  living rules and contracts go in their respective sections.
- The **History** list is archival evidence: it explains why the addon looks
  the way it does, but the **Standards** and **Contracts** entries are the
  living rules. When a dated document states a rule that later changed, the
  standard or ADR wins.

## Start Here (required by AGENTS.md)

- `cloud-addon-boundary.md` — what the addon owns and must never own.
- `cloud-addon-complexity-budget.md` — which complexity may stay, the size
  ratchet, and where tests belong. Read before expanding addon scope.
- `admin-surface-standard.md` and
  `admin-simplification-and-delivery-engineering-standard-2026-08-25.md` —
  read both before changing the settings page or any operator surface.

## Standards

- `admin-surface-standard.md` — settings-page and operator-surface rules.
- `admin-simplification-and-delivery-engineering-standard-2026-08-25.md` —
  quiet automatic behavior, recovery surfaced only after real failures.
- `runtime-seam-closeout-and-engineering-standard-2026-08-13.md` — runtime
  seam rules (dated document kept as a standard reference).
- `ux-history-and-engineering-standard-2026-08-13.md` — user-facing error
  and UX surfacing rules.
- `wordpress-ai-acceptance-standard-v1.md` — WordPress AI acceptance gates.
- `verification-evidence-standard.md` — which evidence tier each change type
  owes, when evidence expires, and the per-release non-AI evidence anchor.
- [WordPress AI Workspace 只读验证](wordpress-ai-workspace-readonly.md) — 1.6.0 函数调用提示、探针和接入条件。
- [工作区追问与公开阅读交接](wordpress-ai-workspace-followup-plan-2026-12-19.md) — 候选审查、离线复验和回退。
- `ai-plugin-localization-maintenance.md` — zh_CN compatibility-string rules.
- `public-cloud-onboarding-checklist.md` — public onboarding prerequisites.

## Contracts

- `cloud-runtime-client-contract.md` — signed transport client contract.
- [WordPress AI standard connector](wordpress-ai-standard-connector-contract-v1.md) — local default, retired implementations and recovery.
- `ai-task-runtime-contract-v1.md` — AI task runtime payload contract.
- `customer-journey-transport-v1.md` — retired journey transport archive.
- `editor-assist-quality-correlation-v1.md` — retired quality correlation archive.
- [Editor native feedback](editor-native-feedback-v1.md) — retired native feedback archive.
- `site-knowledge-vector-operations.md` — Site Knowledge vector operations.
- [Native media search: development transport](native-media-search.md)
- [Native media inventory: paging and full grant checks](media-inventory-scale.md)
- `site-knowledge-full-index-delivery.md` — full-index delivery flow.
- [Native article incremental delivery](native-article-incremental-delivery.md) — opt-in development connector.
- `site-knowledge-recommendation-connector-record-v1.md` — recommendation
  connector record.
- `adapter-integration-seam.md` — Adapter channel integration seam.
- `cloud-bulk-article-run-seam.md` — bulk article run seam.
- `cloud-site-connection-flow-history.md` — connection flow evolution.
- `reversible-feature-pauses-v1.md` — pause inventory, cross-repo对照 (Cloud / Addon / Toolbox), error codes, release order, smoke matrix row map; links Cloud `docs/compatibility-matrix.md` for three-repo version compatibility (docs-only, no runtime hard-reject).
- `seo-specialist-pause-v1.md` — SEO/AEO/GEO specialist transport pause detail.

## Guides

- `local-test-guide.md` — local verification workflows, including the
  `scripts/wp-cli-local.sh` environment resolution order.
- [Mechanical split playbook](mechanical-split-playbook-2026-10-06.md) — checklist for behavior-preserving code moves.
- `local-wordpress-acceptance-runbook.md` — Local MySQL/Cloud acceptance.
- `media-continuation-migration-runbook.md` — media continuation migration.
- `wordpress-org-release-gate.md` — WordPress.org release gate.
- `wordpress-org-release-and-translation-log.md` — release/translation log.
- `wordpress-ai-compatibility-stability-ledger-v1.md` — compatibility
  stability ledger.
- `local-business-validation-plan-v1.md` and
  `local-business-validation-evidence-2026-09-20.md` — business validation.

## Decisions

- `decisions/001-remove-concrete-runtime-client-seam.md`
- `decisions/002-production-monitoring-consent-and-package-handoff.md`
- `decisions/003-media-continuation-handoff-and-addon-boundary.md`

## History (dated closeouts, retrospectives, handoffs)

- `admin-simplification-closeout-2026-12-23.md` — current-stage closeout, evidence tiers, GROK version discipline, 119 sync rules, remaining merge/cleanup conditions, and reopen criteria.

- `admin-simplification-removal-2026-12-21.md` — records the single-Overview change and the removal of the Addon-owned AI generation test surface, including alternatives, rollback, and reopen conditions.

- [站点知识库：降低决策成本与资源占用](site-knowledge-retrospective-2026-12-21.md) — 十二条经验、问题去向与重开条件。

- [Workspace 与 Smart Ask 的 Flash 评估](wordpress-ai-workspace-flash-evaluation.md) — 合成任务、真实推理与验收边界。
- [WordPress AI native image-generation acceptance](history/wordpress-ai-image-generation-native-acceptance-2026-12-10.md) — official browser preview, Cloud run and Provider receipts, DNS failure and bounded recovery.
- [Overview recovery audit follow-up](admin-overview-recovery-followup-2026-12-03.md) —
  QA-01 through QA-06, local browser evidence, deferred items, and merge handoff.
- [Admin visual audit follow-up](admin-visual-audit-followup-2026-11-27.md) —
  responsive setup, usage-read recovery and monitoring consent; local evidence and pending integration.
- [Cloud Addon audit closeout](cloud-addon-audit-closeout-2026-11-26.md) —
  disposition of H1–H2, M1–M12, and L1–L6; verification limits and lessons.
- [WordPress AI 1.5 media safety follow-up](wordpress-ai-media-safety-followup-2026-11-17.md)
- [WordPress AI image editing next-stage plan](wordpress-ai-next-stage-image-editing-plan-2026-11-17.md)
- [WordPress AI 1.5 connector verification](wordpress-ai-15-connector-verification-2026-11-16.md)
- [Site Knowledge receipt recovery retrospective](site-knowledge-receipt-recovery-retrospective-2026-11-16.md)
- [Editor error guidance audit](editor-error-guidance-audit-2026-11-16.md)
- [Inactive-site connection acceptance](inactive-site-connection-acceptance-2026-11-12.md)
- [Media source sync retrospective](media-source-sync-retrospective-2026-11-12.md)
- [Admin focus review](admin-focus-review-2026-11-04.md)
- [0.4.4 release record](043-release-0.4.4-2026-10-20.md)
- [Paired release readiness](042-paired-release-readiness-2026-10-17.md)
- [Production acceptance follow-up](production-acceptance-follow-up-2026-10-17.md)
- [Refresh status closeout](refresh-status-closeout-2026-10-14.md)
- [Site Knowledge recovery closeout](site-knowledge-recovery-closeout-2026-10-13.md)
- [Admin feedback audit](admin-feedback-audit-2026-10-13.md)
- [Session handoff, October 12](next-session-handoff-2026-10-12.md)
- [Security and performance audit closeout](security-performance-audit-closeout-2026-10-11.md)

- [Reconciliation 复盘与会话交接 — 2026-10-17](site-knowledge-reconciliation-retrospective-and-handoff-2026-10-17.md) —
  自然运行后仍缺失的证据、游标/容量修复、开发经验和 Git 清理交接；真实恢复与三项独立后续仍开放。
- [状态核对与交接草案（历史）— 2026-10-16](current-state-truth-draft-2026-10-16.md) —
  记录当时的工作区与待办；当前规则见上方 Standards 和 Contracts，11 月审计处置见 [审计收口](cloud-addon-audit-closeout-2026-11-26.md)。
- [Cloud owner 决策包（草案）— 2026-10-16](cloud-owner-decision-package-draft-2026-10-16.md) —
  历史记录、状态投影和开发配额待决问题，含 owner 回填、执行前置与验收要求；未批准操作。
- `site-knowledge-quota-recovery-closeout-2026-10-15.md` — recovered public
  coverage and retrieval evidence, historical-record/quota-scope diagnosis,
  and the latest 0.4.1 package recheck.
- `041-final-release-record-2026-10-14.md` — 0.4.1 candidate baseline and
  package evidence; later publication and language-pack results are in
  `wordpress-org-release-and-translation-log.md`.

- `security-performance-closeout-2026-06-27.md`
- `runtime-boundary-pr16-closeout-2026-07-01.md`
- `public-cloud-readiness-closeout-2026-07-02.md`
- `cloud-addon-admin-ui-simplification-2026-07-02.md`
- `cloud-addon-admin-surface-closeout-2026-07-03.md`
- `cloud-addon-diagnostics-closeout-2026-06-30.md`
- `site-knowledge-index-management-closeout-2026-06-30.md`
- `cloud-addon-reference-notes-2026-07.md`
- `cloud-addon-contract-reuse-readiness-2026-07-08.md`
- `connect-ui-and-zh-cn-localization-closeout-2026-07-09.md`
- `manual-readiness-result-closeout-2026-07-09.md`
- `admin-overview-and-release-retrospective-2026-07-13.md`
- `local-wordpress-ai-localization-closeout-2026-07-27.md`
- `cloud-site-capacity-and-cross-repo-release-retrospective-2026-08-08.md`
- `development-experience-and-methodology-2026-08-08.md`
- `next-session-handoff-2026-08-08.md`
- `production-monitoring-development-retrospective-2026-08-19.md`
- `wordpress-ai-acceptance-and-release-handoff-2026-09-08.md`
- `wordpress-ai-request-log-compatibility-2026-09-08.md`
- `observability-producer-handoff-2026-09-11.md`
- `admin-ui-cloudflare-alignment-retrospective-2026-09-22.md`
- `local-security-gate-and-ai-i18n-session-notes-2026-09-22.md`
- `test-suite-vacuity-retrospective-2026-09-23.md`
- `image-context-evidence-integration-summary.md`
- `user-facing-error-surfacing-closeout-2026-10-02.md`
- `static-analysis-and-local-tooling-closeout-2026-10-04.md`
- `branch-and-dependabot-maintenance-closeout-2026-10-05.md`
- `solo-ai-development-review-closeout-2026-10-07.md`
- `performance-paydown-closeout-2026-10-10.md`
- `user-facing-ux-paydown-closeout-2026-10-12.md`
- `next-session-handoff-2026-10-13.md`
- `next-session-handoff-2026-10-16.md` — 引用会话的历史归纳、当前落点与下一阶段交接。
- `cloud-preflight-and-release-readiness-2026-10-16.md` — live M4 quota, historical-record reconciliation, status-projection interpretation and 0.4.1 preparation gate.

- [夜间巡检额度与周扫候选桥退役](inspection-retirement-2026-12-23.md)
- [插件事件精简：保留异常与授权状态](plugin-event-retirement.md)

- [知识库按站保护与主动补录](knowledge-index-budget.md)
