# 官方模块增量发行

官方作者仓为 `peanut-opensource/peanut-module-code`。模块应用是基于 Scaffold 的作者工作台，用于开发和运行验证。消费者从官方目录选择独立的 `peanut.*` 模块包，在自己的应用内采用。应用自有 `custom.*` 按所属应用的渠道交付。模块业务版本、目录 Tag、宿主脚手架和 CLI 版本各自管理。模块实际交付内容变化时，才按模块更新业务版本。

## 单一入口及执行顺序

现有 `.github/workflows/module-release.yml` 是正式流程：固定来源 → 自动比较公开目录 → 冻结变更计划 → 按需准备工具 → 只打包变化模块 → 验证受影响依赖 → 审计历史不可变身份 → 保存原件 → 经明确批准发布原件。它不安装或升级业务应用，也不声称已经完成数据库/E2E 验收。

普通构建不必先人工运行另一份检查脚本。工作流在 PHP/Composer 准备之前自动调用同一原生生产者进行比较；`plan_only=true` 只生成计划。零变化返回 `no_module_release_needed`，依赖安装、模块打包、Tag 和发布均跳过。计划中的目录 Tag 不是模块版本。

本地只读计划仅需 Python、Git 和已授权的官方目录读取，不要求 PHP、Node、数据库或开发机资源登记：

```sh
python3 scripts/build-module-release-index --plan-only \
  --source-root "$PWD" --source-commit "$(git rev-parse HEAD)" \
  --channel prerelease --report "$PWD/.local/module-release-plan.json"
```

默认从指定渠道的公开目录自动发现一次基线，也可提供 `--baseline-release vX.Y.Z-rc.N`。离线基线必须同时提供 `--baseline-index` 与从独立可信来源取得的 `--baseline-sha256`；本地重新计算一个值不能证明来源可信。共享的 `module-release-catalog.py` 负责目录格式、官方来源、原始附件和不可变身份验证，不是第二套安装器。

所有本地路径（包括 `--source-root`、`--baseline-index`、`--plan-file`、`--report`、`--output` 和 `--github-output`）都相对**调用命令时的工作目录**解析，也继续接受绝对路径；不会隐式改为 `--source-root`。从子目录调用时按该子目录写相对路径，包含空格的路径应加引号。输出目录保留原文件系统写入语义，同时对词法绝对路径和链接解析后的路径执行归属检查：只允许源码树之外或源码的 `release/` 内；`..` 或链接不能绕过该限制。报告继续原子替换目标文件或叶子链接，不覆盖该链接指向的文件。离线基线、冻结计划和归档摘要仍独立校验。失败后可用指向同一原输出目录的相对或绝对路径加 `--resume` 续接，不另建输出目录逃避原状态。

## 比较与版本规则

生产者对固定 Git 提交中的模块后端及声明的全部前端贡献根，按排序后的路径、模式和 blob 身份生成 `source_sha256`。不含绝对工作目录和时间，因此同一源码换目录不会被误判变更。链接、不安全路径、脏源码及来源漂移拒绝；历史应用 baseline 文件保留其既有例外，不进入模块载荷。

计划区分 `unchanged`、`new`、`changed`、`version_bump_required`、移除待审及降级。已经发布的同一 `key@version` 不允许源码、内容或元数据变化。只提高目录 Tag 不会绕过这一规则。版本比较按严格 SemVer，不按文件时间或 Release 的创建顺序。

变化模块及其反向依赖闭包进入验证范围。未变化的依赖模块只在必要时下载原包并执行原生 check，不重打包。契约、Edition 和依赖约束仍由原 `PackageCheck`、模块边界检查及原生装配负责，不在发行器另写业务依赖求解器。

## 本地开发候选与官方目录

本地模块候选复用 Code 的[本地模块候选合同](https://github.com/peanut-business/peanut-admin-code/blob/dev/docs/public/module-development.md#本地模块候选)。作者应用先原生采用提供该能力的宿主版本，再通过现有 pack 的显式候选准备入口同步选中模块、Composer 和已声明客户端的版本；准备、原生锁与依赖更新、固定源码打包及消费者运行采用分别记录。普通 pack 不自动升版，已固定的同版本归档不覆盖；源码继续变化时使用后继 RC，不用文件名或 build metadata 冒充可升级版本。

`custom.*` 可以按该合同准备私有本地候选，但不进入本工具的官方目录或正式发行工作流。`peanut.*` 的官方目录比较、稳定/预发行选择和不可变原件仍只由本页既有流程负责。本地候选 ready 不等于正式发行或下游已采用；开发候选与正式发行后的消费者交接按 Code 的[发行生产者约定](https://github.com/peanut-business/peanut-admin-code/blob/dev/docs/maintenance/release-producers.md)分别执行，不为通知新增发布器或自动升级。

## 消费者入口与归属

已创建的应用可用 `peanut module updates --root <APP>` 查询锁内模块的候选版本。新增模块用 `peanut module install peanut.<key>`，升级已安装模块用 `peanut module upgrade peanut.<key>`。可先指定 `--version` 和 `--dry-run`，由应用的原生入口预检。稳定渠道为默认，预发行须显式选择 `--channel prerelease`。新建应用可沿 `peanut create --module-release <tag>` 的组合流程固定目录和依赖闭包。

CLI 发现结果中的 `installed_version` 来自 `modules.lock`。实例的实际安装状态以生命周期记录为准。开发者中心复用官方 Release 做发现和取包，并由平台权限、拟用制品确认和原生任务控制写入。

| 对象 | 维护者与记录 |
| --- | --- |
| 模块版本和权限声明 | 模块作者维护 `module.json`、依赖和各端贡献，以及权限、菜单和迁移声明 |
| 发行目录和归档 | 作者仓的 GitHub Releases 发布 `module-release-index.json`。每个 TAR 从其 `artifact_tag` 所指的 Release 获取，索引和原件分别校验 |
| 应用依赖和运行状态 | 消费应用的原生采用入口生成 `modules.lock`。实例生命周期记录实际安装、启用或停用状态，应用继续负责租户开通与角色授权 |

交付中心通过现有 `delivery.catalog` 消费作者发布的事实。官方目录导入和运行实例接入尚待实现，接入按以下交接约定验收。

1. **作者发布。** 上游输入为作者仓已发布的 Release。目录记录固定 repository、Tag、commit、索引摘要和渠道。版本记录固定 key、version、artifact_tag、资产名、整包摘要、大小、许可、Edition、Kernel 和依赖。下载时使用原件 Release 的资产，按 GitHub API 摘要和索引记录分别核验。
2. **交付中心读取。** 目录保存原件引用和来源；重复导入同一记录应保持幂等。同一 key 与 version 的原件身份冲突时阻塞推荐。推荐使用获授权实例的实际安装观测，显示观测时间、当前版本、固定目标和受阻原因。发现上游撤回时停止推荐该版本，并保留过去的发行和实例观测。
3. **消费应用执行。** 交付中心给出固定目录、模块版本和摘要。消费应用复用原生安装或升级预检核对 Edition、依赖、迁移、源码和目标路径。涉及宿主升级时，先用数量有限的代表性应用验证脚手架文件边界。应用的 PHP 配置覆盖写入采用模板声明为 app-owned 的路径，以 `server/config/local/peanut.php` 为新版入口；通用默认值由 Scaffold 管理。安装、启停、租户开通及角色授权分别由消费应用记录。

首批验收复用同一个正式官方模块及其原件，覆盖重复导入、同版异源拒绝、未安装状态、稳定渠道过滤和原生只读预检。交付中心的人工登记、实例上报和已核验的官方来源各保留来源标识。

## v2 目录与两种摘要

新目录使用 `schema_version=2` / `peanut.module-release-index.v2`，保留 v1 的读取与不可变身份规则。每条记录仍包含 key、独立版本、资产名、包 SHA-256、大小、许可、Edition、Kernel 约束和依赖，并增加：

| 字段 | 含义 |
| --- | --- |
| `source_sha256` | 固定源码的规范化模块输入指纹，用于决定是否需要打包 |
| `artifact_tag` | 该 TAR 原件实际所在的不可变官方 Release，不是当前目录 Tag 的别名 |
| `payload_sha256` | 可用时记录 TAR 内规范化文件内容清单摘要 |
| `sha256` | 实际 TAR 的整包字节摘要，用于下载校验与不可变版本对账 |

变化模块只生产一次确定性 TAR，并保留原 `META-INF/files.sha256`。未变化模块直接引用其原始不可变 Release，当前 Release 只上传新 TAR 与完整新目录，不上传旧包的副本。引用必须直接指向拥有原件的 Release；不接受引用链、可变 Release、丢失附件或目录与原件元数据不一致。

目录自身和 TAR 都必须匹配 GitHub Release API 的独立 `assets[].digest`、官方 URL 和长度。目录里自述的 SHA 不是唯一信任依据。原有稳定/RC opt-in、单模块 TAR、普通文件类型、路径隔离、大小上限、秘密文件拒绝及 Apache-2.0 许可检查保持不变；重新压缩或改写旧包来“对齐摘要”被禁止。

v2 是消费者协议变化：CLI、脚手架原生 source-adoption 和开发者后台均须采用支持 v2 的实现。正式发布 v2 目录前应先交付相应消费者版本；未发行 dev 源码不能写成已安装的公共 CLI 能力。旧 v1 已发布目录和原件无需重发。

## v3 累积撤回策略

v3 在 v2 的不可变包及来源校验上增加必填 `withdrawn` 数组。作者仓在固定来源提交中维护可选 `scripts/module-release-withdrawals.json`，内容直接为 `[{"key":"peanut.example","version":"1.2.3","reason":"已确认的问题及替代版本"}]`；空数组表示明确提供尚无撤回项的策略。文件不存在时仍生成 v2，不能将旧目录解释为已检查当前撤回状态。此文件由作者审核并随源码提交，不能在构建阶段临时改写。

每项严格绑定模块键、版本和非空原因，原因最多 240 个 UTF-8 字节；重复、控制字符和非法版本拒绝。名单累积保留历史条目及原因，后继目录不能删除或改写既有撤回事实。仅策略变化也能形成新的目录，不重打未变模块包；原包和 `key@version` 身份不变。

在线发现和精确版本获取都使用全渠道最新已发布目录的撤回策略，候选版本仍遵守所选 stable/prerelease 渠道。最新目录无效直接失败，不回退旧目录绕过策略；原生依赖闭包中的被撤回版本也拒绝采用。显式离线固定目录显示 `online-not-verified`，只能验证该固定原件包含的政策；它不能证明当前在线状态。v1/v2 显示 `legacy-index`，不把没有名单当作已验证未撤回。

撤回阻止新的在线采用和升级选择，已运行的模块不因此自动停用或卸载。消费者应先交付支持 v3 的 CLI、宿主和原生采用实现，再启用 v3 发布；开发源码、局部测试与正式目录启用分别记录。开发者中心共用原生安装/升级预检和 Ops 任务，不另建安装器；源码采用、运行安装、租户开通与成员授权保持独立。

## 固定计划执行与续接

实际构建使用已保存的计划和摘要，不再查询“最新基线”：

```sh
python3 scripts/build-module-release-index \
  --source-root "$PWD" --source-commit FULL_40_HEX_SOURCE \
  --tag vX.Y.Z-rc.N --channel prerelease --output /absolute/module-release \
  --plan-file /absolute/module-release-plan.json --plan-sha256 EXACT_PLAN_SHA256
```

同一原目录已知失败时增加 `--resume`。状态绑定源码、计划、生产者、实际工具/依赖身份及输出摘要。已完成 pack 但 check 失败时保留 TAR，再次执行只补 check；环境变化只重新验证，不能把旧环境 PASS 当成新环境 PASS。已完成包损坏、同版本不同字节、未知在途 pack 或并发 writer 均停止并保留原现场，不重开任务或静默覆盖。

GitHub 工作流使用 `resume_run_id` 恢复先前已结束 run 的固定计划与部分原件；重试原 run 时按原 attempt 查找。不能恢复仍在执行或来源不一致的 run。每次保留的 artifact 名包含 run ID 和 attempt，避免错误拼接。默认生产流程不再安装未使用的全局 CLI/Node。

## 正式发布与故障恢复

`scripts/publish-module-release` 是唯一发布器，`--mode audit` 只审计，正式 `--mode publish` 仅允许注册的 main workflow、原成功构建 run、原完整目录摘要和仓库不可变发布批准。受保护 PR 合并可形成 M；脚本按实际 PR、来源 S 和同树关系核验，自动创建或复用指向 S 的注释 Tag，不移动错误或已发布 Tag。

发布始终消费原 CI 资产。已存在草稿逐个核对已有资产，只上传缺失原件；已有正式 Release 完全一致则只回读验证，不重复发布。外部状态未知先对账原 run、draft、Tag，不默认重发。最终检查完整附件集合、官方 URL、大小、GitHub API digest、实际下载字节和 `immutable=true`。

输出明确记录 packaged/reused/checked 模块、计划与目录摘要、源码以及发布状态；源码检查/打包成功不能冒充安装、权限、租户隔离或业务验证。模块作者应用升级和后续 ST/MT 消费者验收是独立的下一阶段。
