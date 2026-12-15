# peanut-module-code

**层级定位（官方 Module 开发与联调应用）**：本应用用于开发、验证并独立发行官方共用 Module，同时承担脚手架宿主联调；PHP/Web 技术内核归 Core，通用宿主源码归 `peanut-admin-code`，行业业务归各自业务应用。仅 Module 改动不触发 Core/Scaffold 改版。

## 开发边界与原生入口

- **源码归属与日常提交**：官方模块改动直接在本仓完成；Core 改动在对应 Core 源码仓完成（跨层验证通过 `scripts/core-dev` 本地链接）；通用宿主改动归 `peanut-admin-code`，日常开发默认不制包、不升级。日常 `dev` 仅提交源码，不顺手提交 `server/public/{admin,platform,pc,mobile}/` 构建产物；单任务串行用主目录 `dev`，多任务并行写用独立 worktree。
- **Edition、首装前置与原生入口**：首装前按 [安装规范](docs/public/installation.md) 完成固定模块组合与源码采用，保持模板、staged APP 与模块声明的 Composer editions 一致，拒绝不兼容模块；缺少必选模块源码时先补齐安装前置条件，不直接执行数据库安装，不从其他应用拷贝作者源码树或 `vendor/`。首次安装准备使用原生入口 `scripts/deploy-update.sh --prepare-first-install`（无需 Git），数据库安装与运行验收分开处理。
- **正式交付与凭据**：仅在明确正式发版时遵循所在工作区的发行规则执行跨层锁版、原生升级与模块独立制包，不覆盖已发行制品版本。安装、升级或生成部分失败时先核对已完成写入与原生恢复入口，不盲目重跑。开发实例平台创建人与默认租户所有人的凭据统一通过 `server/private/credentials/initial-administrators.json` 登记，其他测试角色凭据独立保管；模块包和作者源码不携带实例凭据。

## 项目文档入口

动手前按需阅读 [项目文档索引](docs/README.md) 及（如存在）[应用自有规则](docs/project-rules.md)，只加载与当前任务相关的主题。文档入口不授予测试、发行、部署或数据操作权限。
