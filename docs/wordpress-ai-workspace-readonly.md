# WordPress AI 1.6.0 工作区：函数调用与只读验证

## 给接手 AI 的结论

- `#406`（64806a5）更新的是固定界面的简体中文。`magick-ai.local/wp-admin/options-general.php?page=ai-wp-admin` 显示“已配置的 AI 连接器未提供支持函数调用的模型”不是漏译，也不等于 API 密钥错误。先核对站点插件软链接，仓库改动不会自动替换本地挂载包。
- 官方 `includes/Experiments/AI_Workspace/Function_Calling_Support.php` 遍历已认证连接器的模型选项，寻找 `functionDeclarations`。这是任一模型可用的检测，不保证选中了 Npcink。`REST/Turn_Controller.php` 在有工具但不支持时返回 `no_function_calling`。不要改上游、隐藏提示或用 `wpai_has_function_calling_support` 假报。
- Addon 的 `class-cloud-wordpress-ai-text-model.php` 要求受支持的单次 ability 上下文，拒绝多消息、函数声明和网页搜索。`class-cloud-runtime-request-guards.php` 与 Cloud `app/domain/wordpress_ai_connector/contracts.py` 都禁止通用聊天/工具透传。底层 Provider 接受 tools 不等于连接器支持。不得放宽现有 text_generation 或把工具 JSON 塞进提示词绕过检查。

## 实施顺序与停止条件

1. 用临时只读能力和随机结果验证：官方模型客户端构造声明 → Addon DTO 转换 → Cloud Provider → 结构化调用 → WordPress 检查权限并执行 → 同一调用 ID 回传 → 最终答案。只用合成数据；最多两轮，无远端费用。拒绝未声明能力、错误参数、ID 不匹配、多余调用、截断和伪文本调用。不要记录正文或密钥。
2. 上一步通过后才接正式签名 `/v1/runtime/execute`：独立且有界的操作合同、模型能力与授权检查、幂等、用量及失败回执。Cloud 只推理，Addon 只运输，工作区管理历史、工具与确认。验证真实 run_id、拒绝与超时路径、浏览器选中目标连接器，再声明模型能力。脚本、模拟和其他连接器的成功不可替代这一步。
3. 官方只读闭环通过后才抽取少量 Toolkit 只读能力，逐项核对权限、暴露范围、返回字段与大小。相同自然语言任务、模型及预算对照 Smart Ask，记录完成率、耗时、调用数与失败原因；不复制编排、不按题硬编码、不预设替代结论。
4. 写操作另用隔离夹具验证预览、明确确认、权限复核、取消、重放和回滚。未确认不写入，最终保存归 WordPress。不得在用户文章或生产环境试验。

任何阶段失败只报告已证实的层级，不继续扩大权限。回滚开发验证只需停掉本地模型服务、移除探针，不切换站点包。跨仓收尾在 Toolbox 运行 `composer quality:matrix` 和 `composer quality:matrix:run`。

## 2026-12-18 本地验证记录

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

### 下一步的最小验收用例

保持现有标准文本正反例不变。新增只读回合合同前先明确由 WordPress 约束本轮声明和可回传字段，不能依赖模型自称只读。对未知工具、未授权请求、错配 ID、重复回传和超限内容验证零额外调用。只有新合同经真实签名、模型选择、预算与回执验证，才在隔离站点检查官方工作区的能力检测和真实操作。正式上线前还需独立验证部署版本与完整 CI，不得把本页当作上线记录。
