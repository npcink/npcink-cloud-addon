# Site Knowledge Recommendation Connector Record v1

Status: active connector record.

This document records the WordPress-side lessons for article-index coverage
and Cloud-backed related-article recommendations. Cloud owns vector/index
truth; WordPress owns content display and editor actions.

## Connector Rules

- Send only public published posts/pages through the existing signed runtime
  transport.
- Reuse one local article snapshot for both the request manifest and display
  rows so titles, URLs, and statuses cannot drift between renders.
- Require `indexed_post_ids_requested` to equal the local manifest count before
  showing article-level `not_indexed` rows.
- Keep missing evidence fail-closed and explain it as unavailable/incomplete,
  not as an empty index.
- Keep manual refresh and single-article refresh capability/nonce protected.
- Do not expose embedding provider, collection, rerank, or vector database
  controls in the Addon page.

## UI And Debugging Lessons

The article coverage action must bind even when the page has no usage-quota
nodes. Initialization should be gated on the coverage surface itself, not only
on unrelated detail elements.

The default `Not indexed` view is intentionally action-oriented. When the
count is zero, its empty state is correct; operators can choose `All` or
`Indexed` to inspect the confirmed comparison. A successful summary with an
empty default list is not by itself a rendering bug.

The coverage surface is accepted only when the browser confirms:

- the summary count equals the confirmed comparison count;
- `All`, `Not indexed`, and `Indexed` filters preserve state;
- 50-row pagination works;
- no horizontal overflow or console/network failure is introduced;
- technical delivery details stay collapsed by default;
- the page remains fully localized.

## Troubleshooting Order

1. Confirm Addon credentials and Site Knowledge delivery consent.
2. Inspect the local public manifest count.
3. Send a small status request, then the full bounded manifest.
4. If the small request succeeds and the full request fails, inspect the outer
   Cloud runtime shape limit before investigating embeddings.
5. Confirm the Cloud requested-count evidence.
6. Only then inspect Cloud index membership or article display projection.

See [Site Knowledge Vector Operations](site-knowledge-vector-operations.md)
for the active connector contract and ownership rules.

## Reading-task abstention v2 compatibility

The existing metadata-only feedback transport accepts `internal_links.v2` and
`related_content.v2` alongside the frozen v1 values. A healthy empty Cloud
recommendation is not an unavailable index or a connector failure. Its
impression may carry `retrieval_source=no_evidence` and omit candidate rank.
Addon does not choose thresholds, judge tasks, backfill results or send raw
query, title, URL, anchor or score in feedback. Cloud owns the rule; Toolbox
projects the returned version and respects an explicit healthy abstention.

## Local coverage selection before consolidation

Addon `caa1736` selects the latest 1,001 published posts/pages in `local_public_post_ids()` without explicitly excluding passwords. Toolbox `c098701c` selects 1,000 without passwords but cannot detect truncation. Both can mistake database errors for no posts. Plan: share the Addon selection when installed, exclude passwords before limiting, preserve the 1,000-ID transport bound, and stop before dispatch on local failure. Keep host permissions, lock release, in-flight receipts and cache ownership unchanged. Verify empty, failure, password, overflow and call counts. Roll back Toolbox first, then Addon; suspend affected refreshes on scope drift. No index mutation or delivery replay.

### 2027-01-02 读取归属（变更前）

基线 Addon `340105b`、Toolbox `b1c2e900`。复用未合并的 `2698541` / `1d3ce00` 清单改动，原工作树不动。原生文章、覆盖查询和 Toolbox 分别组装 inline 请求，图片候选和识别服务分别解释同一份状态。计划由现有 Runtime Bridge 统一构建只读请求、核对已有视觉证据和最新替换来源。Toolbox 保留意图、入口授权、宿主过滤器、展示、主动识别和在途续跑；Addon 不新增路由、许可、缓存、调度、识别或写入。验证原生/组合检索不重试、失败与空集、撤权、覆盖截断、替换与人工复核。先升级 Addon；异常停止新投递，确认原 run_id 后先回退 Toolbox 再回退 Addon。只有新的实际调用缺口才扩展。

本地验证：`f8ea4b7` 和本节同提交的 `existing_visual_evidence()` 已接替上述读取。跨仓替身对 7 次清单读取发出 3 次状态查询，4 次异常零派发；图片命中一次搜索、一次状态读取，缓存再次使用零新增上传和识别。状态总体同步进度独立于媒体列表；缺失、越界或重复回执不是未命中。替换仅认最新来源和变换事实，不能降低人工复核要求。Addon 测试、静态检查、打包和 Playground 激活与游标通过。未验证真实站点、费用或生产，回退顺序不变。

复审回归：元数据也先核对指纹；仅声明 ready、内容空白或类型不符均返回未知，标签可单独构成证据。异常元数据和空壳证据在真实插件联测中均零上传、零识别。覆盖回执数量不再宽松转换。

### 托管媒体状态的环境归属（变更前）

119 的同组 9 ID 状态已通过 Cloud #1725 返回 200，但 Toolbox `8fbe5fe9` 的 `Provider_Site_Knowledge_Service` 只接受 production，丢弃合法开发回执，且未校验站点。Addon `97a8b4a` 的 `media_grant` 已校验本机环境、绑定站点、契约、代际和布尔标志。计划只暴露布尔判定，Toolbox 删除重复判断；不传出清单，不把匹配当用户授权。客户站直连正式 Cloud，无 119 依赖。Cloud 的账户、环境、代际和预算校验不变。

验证同环境两种回执、跨站/跨环境、旧 Addon、异常与空列表、在途续跑及重复收费风险。无托管字段的原有读取保留；字段异常或判定不可用必须按未知处理，不授权识别。先更新 Addon 再更新 Toolbox，回退相反；只有正式契约变化或真实失败才重开。不得以重放、篡改环境或启动识别验证。

配对验证：Addon `matches_media_delivery()` 只返回原 `media_grant` 判定，Toolbox 对显式 null 及缺少校验器均拒绝。真实两插件 PHP 测试使用模拟回执：开发空列表可读、生产同指纹命中一次，错误站点、环境不符和异常零上传零识别；后台在途续查不重投。非生产实测。
