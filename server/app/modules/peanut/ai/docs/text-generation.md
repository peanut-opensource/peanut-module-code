# 即时文字生成

三个生成入口共用租户目录和目标选择。管理端请求使用现有租户会话（`Authorization: Bearer <token>` 或 `token` 请求头），所需权限为 `peanut.ai.use`。官方模块须已安装并对当前租户启用。

| 方法 | 路径 | 结果 |
| --- | --- | --- |
| POST | `/adminapi/v1/ai/catalog/generate-text` | 标准 JSON 回执，完整文字在 `data.result.text` |
| POST | `/adminapi/v1/ai/catalog/stream-text` | `text/event-stream`，通过 POST fetch 读取 |
| POST | `/adminapi/v1/ai/catalog/generate` | 后台任务的 `data.task_id`，支持文字、图片和视频 |
| GET | `/adminapi/v1/ai/catalog/request-status` | 按 `request_key` 或 `task_id` 查询当前成员的回执 |

两个即时入口接受同一组 JSON 字段：`prompt`、稳定的 `request_key`、可选 `provider`、`model`、`credential`、`parameters.max_output_tokens`，以及可省略的 `capability: "text"`。后台入口仍须传入 `capability`。

SSE 使用 `delta`（`{"text":"…"}`）、`done`（`task_id`、`request_key`、`capability`、`provider_key`、`model_key`、`credential_key`、`status` 及上游提供时的 `usage`）和 `error`（`{"message":"…"}`）。空闲时发送 SSE 注释。授权、参数、凭据、目标和占位冲突在 SSE 开始前以标准 JSON 错误返回。只有收到 `done` 才表示生成成功。

同一租户及成员对一次生成意图使用同一个请求标识。请求模式计入即时请求摘要，复用标识跨模式或更改入参会返回 409。相同的一次性请求可以读取已保存的成功回执。流式重连、处理中或结果未确认时，用原标识查询状态。服务端只保存完整成功结果，不保存部分文字。浏览器可用 AbortController 中断读取，PHP 在检测到下游断开后停止上游连接。上游可能已接收请求，断开后状态可能为未确认。

API Key 接入支持 `openai_text`（Chat Completions）、`openai_responses`（Responses）、`anthropic_messages`（Messages）的即时生成和原生流式协议。兼容端点须实现其登记协议的 SSE 帧及终止事件。目录中的 `models[].supports_streaming` 按启用的接入项、协议和匹配的 API Key 凭据派生。设备订阅使用后台文字任务。

PHP 模块使用 `Ai::generateText(...)` 获取完整回执，使用 `Ai::streamText(prompt, requestKey, onDelta, ...)` 消费文字片段并取得完整回执，可传 `continue` 回调取消。使用 `Ai::submitText(...)` 显式提交后台任务并取得任务 ID。图片和视频沿用原有后台接口。

实例用 `AI_ALLOWED_ORIGINS` 配置官方模块允许的 HTTPS origin，以逗号分隔，API 前缀单独登记。并行的 `custom.ai-access` 继续读 `AI_ACCESS_ALLOWED_ORIGINS`。即时文字使用模块声明的 PHP cURL 扩展，复用宿主已有的执行上下文入口。

SSE 响应带 `X-Accel-Buffering: no` 和 `Cache-Control: no-store, no-transform`。部署时确认每层反向代理、FastCGI 网关及 CDN 对流式路由即时转发，关闭该路由的响应缓冲、缓存和可能聚合片段的压缩，保留浏览器断开向 PHP 的传播。给代理和 PHP 留出超过上游 90 秒的请求窗口。默认 PHP 输出缓冲可由流式响应解除，基础设施的强制缓冲须在对应层配置。
