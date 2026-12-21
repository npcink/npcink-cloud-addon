# V20 外部插件上报精简 · 2026-12-21 实施前归档

基线 `607e20e`。`includes/class-cloud-observability-collector.php` 监听通用、Toolkit、Governance、Adapter 动作，经 capture_event 规范化、请求结束二次授权入队、flush_buffer 签名分批发送，附独立小时开关状态。以前成功回调、目录变化、提案审批与预检也进入队列。这些是本地行为，不代表 Cloud 运行；同样一次失败在 Cloud 旧算法下只因减少成功样本就能从 85 分变成 50 分。先采用 Cloud `docs/paused-capabilities/plugin-event-facts.md` 的事实汇总，再切换采集。

只保留这三个来源新报的 error/failed 排障元数据，正常权限拒绝和预检不转发。原动作、本地审批与审计、通用其他来源、授权撤回、状态投影、旧缓冲重试和独立反馈保持不变。诊断走 Cloud 插件记录或只读 CLI，不能把收到的异常当成服务中断。验证四种连接与授权组合、普通成功和拒绝、异常脱敏、缓冲重试、状态单发及完整行为套件。回退仅撤销采集过滤，不补发本地行为。只有可复现的排障证据缺口且授权范围明确，才讨论新增事件。
