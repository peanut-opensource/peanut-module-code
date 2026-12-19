# Peanut Module Code 应用自有开发规则

## 开发网站登录

按全局 Chrome 登录规则使用 CaddyUI 登记的 HTTPS 入口。平台 `platform.mt.module.peanut.test` 用 `platform`，租户 A `tenant-a.mt.module.peanut.test` 用 `admin`。凭据见应用根目录下的 `server/private/credentials/initial-administrators.json`，读取对应角色的 `email` 和 `password`。租户 B `tenant-b.mt.module.peanut.test` 按独立登记读取 `server/private/credentials/module-standard-tenant-b-owner.json`（`owner.email / owner.password`）。

**最高研发基准条款：Core 提供底层依赖、Scaffold 提供通用底座、Module 应用开发并发行共用能力、业务应用基于脚手架安装模块后实现业务。**

本仓是共用/官方 Module 的**唯一正式作者应用**，负责对应模块源码、数据/权限/接口/前端组件与独立版本发行；仅在底座机制确有变化时采用新的 Scaffold，不能因为业务场景或单模块修复重复改 Code/Core。业务应用由 Scaffold 创建，按需安装 Module 并以其自有业务模块实现行业逻辑；本文后续规则与本条抵触时以本条为准。安全、实例授权及发行审批独立保持。

本应用是可复用业务 Module 的默认开发环境。本文件由应用自行维护，与可升级的脚手架通用 Agent 规则分离。

- **共用能力模块**：本仓维护的每个正式 Module 独立拥有其公开合同、数据、迁移、服务、接口、权限、菜单、客户端贡献及生命周期；能力源码位于 `server/app/modules/<vendor>/<module>` 而非宿主 `app/common`。实际行业业务由下游业务应用**自己的业务模块**实现和持有；不把所有客户专属业务并入本仓官方模块。
- **依赖和通用技术**：先用 ThinkPHP/ThinkORM、PHP Core、Web Core 和现有模块公共合同。模块间仅通过显式 `contracts.exports` 或允许的稳定 DTO、公开服务调用；不复制宿主或其他模块的内部实现。
- **宿主边界**：仅在证明缺少启动、装配、安装、升级或原生适配时变更脚手架。技术共用能力进入合适 Core，完整可复用业务能力进入 Module，避免双套框架与无效兼容。
- **源码与发布**：保护本应用所有现有 WIP。源码开发、依赖包升级、模块正式发布、下游安装/运行产物和真实业务验收须分开确认；未授权时不自动发行或升级消费者。
- **官方模块许可与制品**：现有声明 Apache-2.0 的官方 `peanut.*` Module 在下一次实际版本发行时，在该 Module 自己的 backend 根保留完整 `LICENSE`（与现有官方 Settings/Integration/ReferenceCodes 的标准 Apache-2.0 文本一致）及该模块的 `NOTICE`（真实归属、许可、适用第三方声明）。原生 release plan 与新 TAR 校验缺失或不合格时拒绝发行；未变化的历史制品沿原 digest/reference 复用，不改旧版本内容，不为补文本重发其他模块，不改变私有 APP 根或自有业务模块的许可。第三方组件许可按实际来源记录，不能将所有未知 SPDX 许可证改写成 Apache-2.0。
- **按变化的模块交付顺序**：当 Scaffold 通用底座/兼容合同确有变化时，本仓才按原生升级计划采用对应底座；只有共用 Module 变化时，直接在本仓定向修改、验证并固定**受影响的模块**版本、锁和制品，不重发无关 Core/Scaffold。下游业务应用只在其实际依赖变化时升级所需 Module（必要时先采用兼容 Scaffold），保留自身业务模块与数据，完成实际消费和验收。源码、制品、实例安装和业务成功分开确认；上游退役合同在下游正式采用后有界退出。

## 现行运行实例与开发 / 升级双轨约束

- **唯一实例与专库**：日常开发持续复用本仓 `dev` 主目录、`127.0.0.1:5020` 服务（经 Peanut Service Manager 托管）与已登记的独立开发库 `peanut_dev_module`（mac-14 MySQL 8.4）。禁止为普通迭代新建实例、复制业务库或伪造安装账本。
- **安装与授权严格分离**：`modules.lock` 与 `pa_module_installation` 为 `active` 仅证明模块代码与目录已安装，不代表全部租户拥有套餐许可或全部成员拥有业务权限；业务菜单与 API 权限始终受套餐、租户入口与角色授权约束。
- **模块安装状态复验**：原生协调后若安装清单与数据库已一致，而租户会话仍报 `MODULE_INSTALLATION_MISMATCH`，从本应用 `server/` 使用原生 `php think clear --cache` 清理授权缓存，再从 Vite 入口重新登录。
- **本地从源码启动前端**：日常开发和浏览器验收使用 Platform、Web 的 Vite 开发入口以及 PC 的 Nuxt/Vite 原生开发入口。PHP 公共目录下的前端构建产物只用于正式制品验收或定位构建专有问题。本开发应用包含 Platform、Web 和 PC 客户端。
- **验收使用标准入口和账号**：模块平台使用 `https://platform.mt.module.peanut.test/`。租户 A `https://tenant-a.mt.module.peanut.test/` 绑定标准 `default`，租户 B `https://tenant-b.mt.module.peanut.test/` 绑定独立租户 `tenant-b`。Caddy 保留 Host 经 Vite 转发至 PHP，浏览器按资源登记使用标准身份。
- **移动客户端范围**：模块开发应用保留 uni-app x 客户端。采用新脚手架时核对移动端受管源码和模块贡献，按实际登记启动 H5 开发服务。
- **开发态与升级态双轨边界**：
  - **本仓开发模块源码**：日常修改单个模块源码时，以最小受影响范围验证；待底座补齐本地 `module-dev` 源码直连机制（见 Project `S-OPT-03`）后，日常迭代无需反复走 `pack → lock → composer update → reconcile`；仅在模块收敛交付制品前恢复严格锁并执行一次原生 `pack / lock / reconcile`。
  - **Scaffold 日常开发与采用**：归属明确的共用宿主改动直接进入 `peanut-admin-code`。双向试接口或特定组合需在本应用临时试改时，经验证后当批回流获准的共用净差异，记录清单内改动和清单外新增补丁，正式采用后逐项核销。用户明确授权发行后由脚手架仓发行固定模板，本仓再用 `peanut upgrade` 采用并确认版本对齐。模块专属代码继续留在本仓。
  - **Core 变更与下游采用**：Core 源码改动进入对应 Core 仓。本应用日常使用固定发行版 PHP Core 和 Web Core。改 Core 时按批使用 `scripts/core-dev` 显式链接受影响依赖，使用 Node 22，前端按实际客户端选择；批次结束核对 PHP 与每个前端的实际来源。正式采用按固定 Core 包、固定脚手架模板与 `peanut upgrade` 的顺序执行。
- **历史回执归口**：本文件仅维护当前有效规则，不堆叠分日验收流水账；各批次安装版本、真实 HTTP/浏览器验收与未闭合阻断统一查阅 Project 仓的 `TASKS/plan/results/industrial-scaffold-gap-20261122.md` 与 `docs/architecture/scaffold-optimization-from-module-app-perspective-20261127.md`。
