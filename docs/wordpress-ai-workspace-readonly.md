# WordPress AI 1.6.0 工作区：函数调用与只读验证

## 开发站只读候选（119 官方消息接口已完成一次问答）

119 的 WordPress 环境为 `development`，旧版只接受 `local` 探针。Addon 基线 `cc1ec80`、Toolkit 基线 `801bae7`。只扩展已有 `workspace_readonly` 接入，不修改 Cloud 合同、路由、正式环境或现有本机探针。原探针仍有隔离验证用途，开发站不会读取其凭据或在失败时切换到它。

- 默认关闭。仅经单独授权在开发站开启 `NPCINK_WORKSPACE_READONLY_PILOT`。需要已验证并开启的 WordPress AI 连接、可用文本权益、`manage_options` 和官方工作区访问权限。模型发现不代表远端支持工具调用；现有 Cloud 主候选需支持 Responses。只在官方 `POST /ai/v1/workspace/messages` 本轮使用站点签名连接，保留官方连接器批准和 Cloud 执行检查。
- Toolkit 沿用三个只读工具；公开搜索和正文另需 `NPCINK_WORKSPACE_PUBLIC_READS` 与有效的 Toolkit 公开读取策略。不要把有权查看的非公开内容放进问题或编辑器上下文。只读限制针对本连接器返回的工具，不接管官方插件或其他模型的操作。不要用真实旧会话验证。
- 2026-12-24：两个插件本地 `composer test:all`、PHPStan 通过。119 五个运行文件与上述基线逐一比对后增量同步并校验，两个开关已开启，未开启历史问题。临时管理员浏览器工作区 HTTP 200、输入框可用，同身份发现只读模型、函数调用与公开读取策略；临时编辑 HTTP 404，三项均不可用。未合并、未做 CI 或生产部署。
- 用临时管理员在 WP-CLI 内经 `rest_do_request` 调用官方 `POST /ai/v1/workspace/messages`，新会话要求搜索 WordPress 文章、概括正文并给出标题与链接。仅本次脚本限 3 次、每次请求体 48 KiB、输出 2048 token。首个 7503 字节请求返回 HTTP 403，工作区返回 500 `prompt_builder_error`，即停。无 run_id，核对当时 Flash 调用记录为零，模型费 0 元。未验证搜索、正文回传、答案、来源或成功计费。已核实清理本次临时私有测试对话和账号。
- 119 WP edge 的 `articles.gate` 对 `/v1/runtime/execute` 仅放行 knowledge、selector、review。这是接入前的状态，后续验证见下。试点可通过撤回上述两个开关关闭；需恢复文件时先复核现场摘要，再按各 Git 基线还原。

### 2026-12-24 复验：搜索、阅读、回答

119 WP edge `7f8757cf` 复用一次性许可，规则见 Cloud `docs/engineering/wp119-edge.md`。浏览器临时管理员打开页面后，使用同身份经 WP-CLI 调用官方 REST 消息回调。新会话返回 HTTP 200、`complete`，依次观察到搜索和正文回传，最终 285 字符，标题与公开文章《Query Monitor – WordPress 的开发人员工具面板》及链接 `/22055` 匹配。未人工核对摘要准确度，未验浏览器输入到渲染的完整交互。临时账号和测试聊天清理完成。日/月核销为同笔，以下仅计一次。

| DeepSeek Flash 运行 | 输入/输出 token | 人民币 |
| --- | ---: | ---: |
| `run_8ede512194a348028e039ecffce80091` | 1795/61 | 0.00282360 |
| `run_2a0aa03829254ed5915fd337020fc28b` | 2295/65 | 0.00159768 |
| `run_c48a3daae52f4b9f980f7512d0cf421e` | 3123/149 | 0.00292216 |

合计 0.00734344 元，重试和备用调用均为零。许可已撤回，管理员日常直接发问仍受网关限制。后续本机先运行 `wp119-workspace` 免费预检。

### 后续浏览器与知识检索试用

`wp119-workspace-trial` 临时模式按管理员和窗口授权。仅 `development` 的官方消息请求、管理员和成功的搜索结果允许通过 `npcink_workspace_search_candidates` 补充候选。仍交给同一 Toolkit 策略复查公开性和本轮引用。未挂载试用代码时原搜索不变。119 已通过浏览器输入、点击发送、核对答案里的原文地址与标题；MCP Adapter 默认服务器 stdio 独立验证了五项公开候选，未验 TRAE 界面。回执和重开条件见 Toolbox `docs/platform/workspace-knowledge-p1.md`。关闭窗口即可撤销临时接线，网关仍默认拒绝无许可请求。

## 原有 local 探针范围

**当前试用合同：默认四项，公开读取另行开启。** 本地模型只检查联通，效果用 DeepSeek Flash；[评估及历史记录](wordpress-ai-workspace-flash-evaluation.md)。保留 Smart Ask 对照。以下旧挂载记录不是当前外发许可。

- 默认范围：`ai/get-site-info` 仅有效时区和获准读取的版本号，Toolkit 的 `list-posts`、`check-post`、`list-terms` 需站点启用。后台页面发现、写入和任意工具不开放。
- 在 local 管理员试用中，除 Addon 本机连接开关外，同时开启 `NPCINK_WORKSPACE_READONLY_PILOT` 和 `NPCINK_WORKSPACE_PUBLIC_READS`，并由 Toolkit 提供 `npcink_workspace_public_read_policy`，才允许额外声明 `ai/search-content` 与 `ai/read-content-bodies`。关掉公开读取开关即可撤回这两项。
- 搜索仅限公开、无密码文章和页面，默认五条、按需每页最多二十条 ID、标题和链接。正文只读本次提问中查到的 ID，每次最多五个不同 ID，返回可安全投影的静态纯文本，标明是否截断。权限和重新核实公开性归 WordPress；不直接转发原生渲染正文。新问题不重放旧回答、正文或工具链。默认只发当前轮；显式启用 `NPCINK_WORKSPACE_PREVIOUS_QUESTION` 后，最多附上一个旧问题（上一条用户单段文本，不超过 1024 字节）。宿主需只对已获授权的新对话提供足够回放窗口。不会从更早的问题补位；上轮引用失效，按需重新检索。指代不清时请带关键词。
- 公开不代表无个人信息。请新开会话，只提交适合外发的内容。`no_store` 不阻止 WordPress 本地保存聊天和工具结果。回退时先关闭本机试用，再恢复配套插件；旧挂载不可直连外部模型。

**用户习惯在哪里使用 AI，我们的能力就尽可能在哪里发挥作用。** 见 Toolbox `docs/platform/README.md` 的 AI 入口优先原则。优先让用户留在原工作区；新增独立界面要有真实任务差异作为依据。

### P2–P3：正文可读性与搜索

- 两个入口通过 Toolkit 的 `Public_Static_Text` 共用源大小、数字引用/数字数组判断和旧文章卡片省略。不能以短代码“当前未注册”为由发送它的属性或内部内容；不执行短代码。含隐藏内容、下载、未知标签或无法判断边界的正文仍可能不可读。
- 省略卡片后保留周围可见文字并设置 `truncated`。Smart Ask 不报告完整字数；没有 `next_offset` 的部分正文不是可续读的尾部。不能把未读部分当作不存在。两个入口仍各自校验权限和输出，Smart Ask 继续检查敏感信息，Workspace 不转发原生渲染 HTML。
- 回归时比较同一语料上两个入口各自的非空数、旧样本退化数和私密反例，不用搜索命中数冒充正文覆盖。模型对照只发合成样本。扩大搜索候选不改变每批五篇、当前轮授权或请求总预算。

### P1 限制核对（2026-12-19）

按用途核对限制，不按数字去重。先升级 Addon 再升级 Toolkit；回退顺序相反。旧 Toolkit 未提供 `max_posts()` 时仍声明正文两篇。不要把本机的试用范围当作官方限制。

| 层 | 决策与理由 |
| --- | --- |
| AI 1.6.0 | `Read_Content_Bodies` 一次最多五个不同 ID，无 3000 字规则，也无正文续读偏移。`Search_Content` 原生每页最多 20；本机默认 5，显式最多 20，可翻页。搜索窗口和正文批量独立。 |
| Toolkit | 公开读取策略提供当前窗口，Addon 声明取策略与原生上限较小者。执行前核实本轮搜索授权、投影时复查公开性。每篇源标记超过 120000 字节时跳过，防止过大解析；这不是字符数，也不能将跳过解释成空文。Smart Ask 独立投影、可续读，不叠加在 Workspace 上。 |
| Addon | 移除每篇 3000 字试点限制。按整个连接器请求的实际 JSON（含工具和历史，不含后加的站点信封）共用 128 KiB；超限才保全短文、长文均分余量，按 UTF-8 边界截断并置 `truncated=true`。已有部分标记不可清除。非正文过大仍报错，不裁问题或指令。此值不是 token 或费用上限。 |
| Cloud | 公共 HTTP 请求体 1 MiB 是另一层保护。两端均检查每批最多 2 个工具调用、24 条消息、7 个工具和 16384 输出 token，分别用于本地提前失败与服务端独立校验。2 个调用不是 2 篇文章。标准文本 50000 字限制不适用于本路径。 |
| 本机宿主 | 回放窗口和上一问题大小只约束会话上下文，不增加正文限制；不将之前回答或工具结果授权给下一轮。 |

回归：离线模拟模型，真实 WordPress 搜索并读取五篇；检查长文末尾、混合转义、超额标记、重复及第六个 ID、密码保护。评估质量另行使用获准模型，不以联通代替效果。

### 历史：旧挂载联通

在 `magick-ai.local/wp-admin/admin.php?page=ai-workspace` 验证了官方会话 → `npcink-cloud-workspace-readonly` → 签名 `/v1/runtime/execute` → 本机 Cloud 测试实例 → Ollama `qwen2.5:3b` → WordPress 执行工具 → 回传回答。站点实际为 WordPress 7.2、AI 1.6.0，网页 PHP 8.5.13（不要用 CLI PHP 版本替代）。这是本机测试路由，不是托管模型、正式计费或发布验收。

- 仅限 `local` 环境、显式开关和本机回环配置。独立 `workspace_readonly` 合同不改变标准文本合同。只取官方声明与 `ai/get-site-info`、`ai/search-content`、`ai/read-content-bodies`、`ai/find-admin-screens` 的交集。只有前两项有本次浏览器调用证据。未接入 Toolkit，未测试写入。
- Cloud 推理不等于授权。权限检查和执行归 WordPress；`no_store` 约束推理结果，不代表 WordPress 不保存会话或 Cloud 不记录用量。不要向本机试用会话提交敏感资料。若模型不可用，检查挂载路径、本地开关、服务与模型缓存，不要改官方检测结果。

### 本机联通记录（不参与效果、速度或产品优劣判断）

| 按顺序输入 | AI 工作区 | Smart Ask |
| --- | --- | --- |
| 当前 PHP 版本是多少？ | 8.5.13，1.20 秒 | 8.5.13，2.16 秒 |
| 那本站的 WordPress 版本呢？ | 7.2，0.56 秒；复用上轮信息 | 7.2，2.00 秒 |
| 帮我在本站搜索 Query Monitor，列出最相关的一篇已发布文章的标题和链接。 | 成功，4.48 秒 | HTTP 200 但没有答案，4.54 秒 |
| 新会话单独问同一搜索题 | 成功，6.15 秒；链接与 WordPress 固定链接一致 | 成功，5.96 秒；显示标题链接及 4 项只读查询 |

时间从提交至接口响应体结束，不含页面渲染。工作区连续三题对应本机 Cloud 5 次成功推理（2、1、2）；Smart Ask 的查询项数不是模型调用数。两端不是受控的同模型、同预算实验，不能做速度、成本或总体胜率排名。Smart Ask 连续搜索失败 `run_6ae4778032304b119d15d8a3ef31d569`，新会话成功 `run_6b17827eedf14784b164d440daedb796`。先查这两次资料选择和回答阶段的差异，不按题加规则，不把相关性当因果。

**决策**：通用站点问答和搜索先用官方入口试用；保留 Smart Ask 作对照，下一轮选择官方没有、能验证用户价值的只读任务，再决定是否接入现有能力。不要因一次样本移除 Smart Ask 或复制整套编排。

### 固定候选复验与交接

早期运行进程一度与磁盘源码不一致，不能以原进程健康代替恢复验收。恢复后另起 18764 实例，补齐本机 `wp-ai.short-text` 测试路由，先做签名两轮检查，再把测试站点切到已校验的 Addon 包和独立 Cloud 源码快照。未更改站点原有 Cloud 凭据。工作区的 Git 改动不会自动同步到该候选。

- 挂载后连续三题均成功，接口响应耗时约 2.74、0.61、4.28 秒，Cloud 产生五条成功记录。再次重启该实例后独立搜索成功，页面锚点与已发布文章固定链接相同；对应 `run_9ba5e1dc850040f5beca14bd0bc809a8` 和 `run_5739704a4c87460f993621293843ca2d`。
- 本机以 `magick-ai/app/public/wp-content/plugins/npcink-cloud-addon` 实际软链接的目标目录为准，目标的上级目录有 `README.md`、`restart-cloud.sh` 和带路径检查的 `switch.py`。旧 18763 仅用于临时回退；本次验证的是手工重启，不保证重启电脑后自动恢复。
- 该候选仍是开发用测试实例。不要把本机已验证解读为 GitHub exact-SHA CI、真实供应商计费、人工确认或发布。

## 原始提示与基线诊断

- `#406`（64806a5）更新的是固定界面的简体中文。`magick-ai.local/wp-admin/options-general.php?page=ai-wp-admin` 显示“已配置的 AI 连接器未提供支持函数调用的模型”不是漏译，也不等于 API 密钥错误。先核对站点插件软链接，仓库改动不会自动替换本地挂载包。
- 官方 `includes/Experiments/AI_Workspace/Function_Calling_Support.php` 遍历已认证连接器的模型选项，寻找 `functionDeclarations`。这是任一模型可用的检测，不保证选中了 Npcink。`REST/Turn_Controller.php` 在有工具但不支持时返回 `no_function_calling`。不要改上游、隐藏提示或用 `wpai_has_function_calling_support` 假报。
- Addon 的 `class-cloud-wordpress-ai-text-model.php` 要求受支持的单次 ability 上下文，拒绝多消息、函数声明和网页搜索。`class-cloud-runtime-request-guards.php` 与 Cloud `app/domain/wordpress_ai_connector/contracts.py` 都禁止通用聊天/工具透传。底层 Provider 接受 tools 不等于连接器支持。不得放宽现有 text_generation 或把工具 JSON 塞进提示词绕过检查。

## 实施顺序与停止条件

1. 用临时只读能力和随机结果验证：官方模型客户端构造声明 → Addon DTO 转换 → Cloud Provider → 结构化调用 → WordPress 检查权限并执行 → 同一调用 ID 回传 → 最终答案。只用合成数据；最多两轮，无远端费用。拒绝未声明能力、错误参数、ID 不匹配、多余调用、截断和伪文本调用。不要记录正文或密钥。
2. 上一步通过后才接正式签名 `/v1/runtime/execute`：独立且有界的操作合同、模型能力与授权检查、幂等、用量及失败回执。Cloud 只推理，Addon 只运输，工作区管理历史、工具与确认。验证真实 run_id、拒绝与超时路径、浏览器选中目标连接器，再声明模型能力。脚本、模拟和其他连接器的成功不可替代这一步。
3. 官方只读闭环通过后才抽取少量 Toolkit 只读能力，逐项核对权限、暴露范围、返回字段与大小。相同自然语言任务、模型及预算对照 Smart Ask，记录完成率、耗时、调用数与失败原因；不复制编排、不按题硬编码、不预设替代结论。
4. 写操作另用隔离夹具验证预览、明确确认、权限复核、取消、重放和回滚。未确认不写入，最终保存归 WordPress。不得在用户文章或生产环境试验。

任何阶段失败只报告已证实的层级，不继续扩大权限。下方 CLI 探针的停止方法不适用于已挂载的工作区版本。跨仓收尾在 Toolbox 运行 `composer quality:matrix` 和 `composer quality:matrix:run`。

## 早期 CLI 探针记录（接入前，非当前状态）

基线：WordPress 7.1.4、AI 1.6.0、Addon 64806a5、Cloud 74492f61。**第一步的本机 Provider 验证通过，第二步的正式连接器尚未实现。** 两仓开发分支 `codex/workspace-readonly-probe`。历史调查可参考 Cloud 主工作区的 `docs/wordpress-ai-workspace-inventory-2026-12-18.md`（本地调查稿，非接口合同）。

- Addon `scripts/workspace-readonly-probe.php` 仅在 WP-CLI 注册进程内测试模型，继承 Addon 的 Scene Model，显式注入官方 `Prompt_Model_Client`。官方 builder 根据临时能力生成函数声明，Core resolver 对空名单返回 `ability_not_allowed`，对允许名单只执行一次。第二轮按同一 ID 回传 `FunctionResponse`。没有经过真实连接器发现、Tool Selector、REST 会话或真实用户权限路径。
- Cloud `scripts/workspace_readonly_probe.py` 从标准输入接收单轮夹具，调用现有 `OpenAIProviderAdapter`，仅允许一次向回环端口发送 Responses POST，不使用样例回退。真实模型为本机 `qwen2.5:3b`。四次独立试验共八次本机请求。前两次未通过纯数字断言，其中一次确认是正确值外带说明语。随后把输出格式写入用户问题，连续两次严格匹配随机值（每次两轮输入/输出 token 为 168/21、217/7）。这是单一夹具，不能外推通用任务成功率。
- 正式路径反例：Addon 现有请求守卫返回 `cloud_wp_ai_connector_text_fields_forbidden`。Cloud `tests/api/test_wordpress_ai_connector_runtime.py` 的签名测试验证 tools、tool_calls、function_call 均为 HTTP 400 且零 Provider 请求；既有标准文本正例和通用聊天拒绝也通过。`runtime.py::prepare_provider_output` 还会把标准文本的 `tool_calls` 结束原因判为未完成。因此仅开放入参或元数据都不够。没有正式工具调用 run_id、托管账单或浏览器验收证据。
- 本地检查：Addon `composer run test:all`、`composer run stan`；Cloud Provider 20 项、签名接口 5 项及 Ruff。Toolbox 矩阵六项通过；Cloud 指向有其他未提交改动的主工作区，结果为 `needs_validation`，不代替独立分支 CI。探针不进入发布包，没有改引导、公开接口、默认连接器或兼容下限，故未运行 Playground。

### 复现（仅开发机）

确认本机已有模型、11489 端口空闲、WP-CLI 可连接测试站点。不要用线上站点。第一终端运行 `OLLAMA_HOST=127.0.0.1:11489 OLLAMA_NO_CLOUD=1 ollama serve`。在第二终端进入 Addon 仓库，替换以下路径后运行：

```sh
export PROBE_ADDON="$PWD"
export PROBE_CLOUD=/path/to/isolated/npcink-ai-cloud
export PROBE_PYTHON=/path/to/cloud/.venv/bin/python
wp --path=/path/to/wordpress --skip-plugins --skip-themes eval-file "$PROBE_ADDON/scripts/workspace-readonly-probe.php"
```

验收需同时看到 `tool_calls`、`stop` 和 `Success`；失败不自动重试。结束后仅停止自己启动的服务。主工作区和独立工作区不要混用：Python 解释器可复用，但模块从 `PROBE_CLOUD` 加载。不要把脚本中的临时模型和测试能力注册到站点。

### 生产前仍需满足的验收条件

保持现有标准文本正反例不变。只读回合须明确由 WordPress 约束本轮声明和可回传字段，不能依赖模型自称只读。对未知工具、未授权请求、错配 ID、重复回传和超限内容验证零额外调用。只有新合同经真实签名、模型选择、预算与回执验证，才在隔离站点检查官方工作区的能力检测和真实操作。正式上线前还需独立验证部署版本与完整 CI，不得把本页当作上线记录。

## 双入口评估后的执行顺序与交接条件

1. **P0 数据边界**。第 19 题证明只读不等于可外发。按工具、字段和历史回传验证，不靠提示词或问题关键词。用合成草稿、私密、密码保护、用户字段、正文标记做负例；检查真正送往模型的请求。先缩小工具集合，无法证明安全就拒绝，不能仅靠管理员权限或 no_store。
2. **P0 三仓候选**。Toolkit 负责本地权限与最少字段，Addon 约束传输，Cloud 校验调用和预算，不代理执行。分别记录提交、审查、测试和精确提交 CI，再跑 Toolbox 中央矩阵；本地通过不等于合并或发布。
3. **P0 官方入口试用**。前置条件通过后，用新会话在 magick-ai.local 核对浏览器回答、实际模型、工具往返、用量及 run_id。只用现有预算的 DeepSeek Flash 评效果；失败即停，不切共享路由、不降级到本地模型。关闭试验开关并还原挂载可回退。
4. **P1 按任务筛选**。第 10、12、16 题支持优先复验手写摘要与缺图比较。媒体治理、内链、诊断各先收集可复现失败和最小返回字段；现有能力能完成就不新增。官方入口优先通用交互，Smart Ask 保留有差异的结构化与批量任务，不以不同工具集的单轮结果淘汰入口。
5. **P2 只做隔离提案模拟**。预览绑定用户、目标、版本与变更，明确确认后复核权限；取消、过期、重放、目标变化均不得应用。仅使用虚构对象和内存执行器，不向模型授予写权限，不改文章。

### 119 P2.2 开发候选

开发站的只读工作区沿用 `npcink_workspace_search_candidates` 与原公开性投影。`npcink_workspace_search_status` 只接受 available、degraded、unavailable 对应的固定状态说明，不接收任意提示词；检索失败不能视作无匹配。检索由 Toolbox 发起，Addon 不另查、不重试、不持有授权。`php tests/run.php` 通过，未验真实模型对状态说明的呈现。

2026-12-24 119 切换回执：edge `9512643c`，已授权管理员的 Workspace REST 新会话完成，3 次文本和 2 次检索；MCP stdio 1 次检索。六次运行已核销，共 ¥0.01023363。详见 Toolbox `docs/platform/workspace-knowledge-p1.md`。未发生产。

## P3 轮次收尾（2026-12-24，本地候选）

仅在开发站配套 Toolbox 提供 `npcink_workspace_round_limit` 时启用。按当前轮次窗口模型消息数计已用轮数，末轮在原请求附加 `final_answer: true`，必须由支持该字段的 Cloud API 和 edge 先行接收；保留历史工具声明用于校验，拒绝末轮继续调工具。缺省不发标志。回退先撤 Toolbox 过滤器。Addon 测试通过；真实模型复验范围见 Toolbox `docs/platform/workspace-knowledge-p1.md` P3。
