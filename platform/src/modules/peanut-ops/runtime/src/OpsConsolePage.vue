<script setup lang="ts">
  import {
    EmptyState,
    ForbiddenState,
    ModuleUnavailableState,
    PageHeader,
    PageToolbar,
    SessionExpiredState,
  } from '@peanut-admin/ui-vue';
  import { ElButton, ElCard, ElDatePicker, ElInput, ElOption, ElSelect, ElTag } from 'element-plus';
  import { computed, onMounted, ref } from 'vue';
  import type { OpsConsoleSection } from './runtime';
  import { LOG_SEVERITIES } from './contracts';
  import type {
    HealthStatus,
    LogSeverity,
    MaintenanceState,
    OpsTaskStatus,
    UpgradeState,
  } from './contracts';
  import { useOpsConsoleRuntime } from './runtime';

  const props = withDefaults(
    defineProps<{
      section?: OpsConsoleSection;
      sourceIdentityKnown?: boolean;
    }>(),
    { section: 'all', sourceIdentityKnown: undefined },
  );
  const runtime = useOpsConsoleRuntime();
  const includesSection = (section: OpsConsoleSection) =>
    props.section === 'all' || props.section === section;
  const sectionTitles: Record<OpsConsoleSection, string> = {
    all: '运维控制台',
    overview: '运行状态与维护',
    maintenance: '维护窗口',
    backups: '备份与恢复',
    upgrades: '应用版本升级',
    diagnostics: '运行日志与诊断',
    providers: '外部服务资格',
  };
  const sectionDescriptions: Record<OpsConsoleSection, string> = {
    all: '检查实例运行状态并按需处理维护、备份和升级任务。',
    overview: '查看实例健康、当前版本，并按需安排或关闭全局维护窗口。',
    maintenance: '查看实例维护状态并安排维护窗口。',
    backups: '查看备份记录、备份提供者与恢复条件，并在指定目标上核验恢复。',
    upgrades: '查看当前应用版本、升级准备状态和任务进度；单个业务模块请前往模块安装与更新。',
    diagnostics: '按来源和级别筛选实例运行日志，或下载最近 1 小时的脱敏诊断包。',
    providers: '查看短信、支付、存储与回调等外部服务的配置状态及生产准入资格。',
  };
  const sourceIdentityKnown = computed(
    () => props.sourceIdentityKnown ?? !!runtime.state.overview?.version.commit,
  );
  const reload = async () => {
    if (props.section === 'maintenance') {
      await runtime.load('maintenance');
      return;
    }
    if (props.section === 'diagnostics') {
      await runtime.loadLogs();
      return;
    }
    if (props.section === 'all' || props.section === 'overview') {
      await runtime.load('all');
    }
  };
  const state = runtime.state;
  const providerKey = ref(runtime.providers[0]?.key ?? '');
  const backupReferenceKey = ref('');
  const restoreTargetKey = ref('');
  const reasonKey = ref(runtime.maintenanceReasons[0] ?? '');
  const startsAt = ref<Date | null>(null);
  const endsAt = ref<Date | null>(null);
  const timeZone = Intl.DateTimeFormat().resolvedOptions().timeZone;
  const draftLogSource = ref(state.logSource);
  const draftLogSeverity = ref(state.logSeverity);
  const healthLabels: Record<HealthStatus, string> = {
    healthy: '健康',
    degraded: '降级',
    unhealthy: '异常',
  };
  const upgradeLabels: Record<UpgradeState, string> = {
    configuration_required: '需要配置',
    blocked: '已阻断',
    ready: '就绪',
    running: '运行中',
    succeeded: '成功',
    failed: '失败',
  };
  const taskLabels: Record<OpsTaskStatus, string> = {
    queued: '排队中',
    running: '运行中',
    succeeded: '成功',
    dead: '失败终止',
    cancelled: '已取消',
  };
  const maintenanceLabels: Record<MaintenanceState, string> = {
    scheduled: '已安排',
    active: '进行中',
    closed: '已关闭',
  };
  const severityLabels: Record<LogSeverity, string> = {
    info: '信息',
    warning: '警告',
    error: '错误',
    critical: '严重',
  };
  const targets = computed(
    () =>
      runtime.providers.find((provider) => provider.key === providerKey.value)
        ?.restoreTargets ?? [],
  );
  const activeMaintenance = computed(
    () => state.maintenance !== null && state.maintenance.state !== 'closed',
  );
  const chooseProvider = (): void => {
    restoreTargetKey.value = targets.value[0] ?? '';
  };
  const maintenanceTimeError = computed(() => {
    if (startsAt.value === null || endsAt.value === null) return '';
    const duration = endsAt.value.getTime() - startsAt.value.getTime();
    if (duration <= 0) return '结束时间必须晚于开始时间。';
    return duration > 86_400_000 ? '维护窗口不能超过 24 小时。' : '';
  });
  const schedule = (): Promise<void> => {
    if (
      activeMaintenance.value ||
      startsAt.value === null ||
      endsAt.value === null ||
      maintenanceTimeError.value
    )
      return Promise.resolve();
    return runtime.scheduleMaintenance({
      reasonKey: reasonKey.value,
      startsAt: startsAt.value.toISOString(),
      endsAt: endsAt.value.toISOString(),
    });
  };
  const applyLogFilter = (): Promise<void> =>
    runtime.setLogFilter(draftLogSource.value, draftLogSeverity.value);

  onMounted(async () => {
    chooseProvider();
    if (
      props.section === 'all' &&
      runtime.canReadLogs() &&
      runtime.logSources.length > 0
    )
      await runtime.loadLogs();
  });
</script>

<template>
    <PageHeader>
      <h1>{{ sectionTitles[section] }}</h1>
      <p class="pa-page-header__description">{{
        sectionDescriptions[section]
      }}</p>
      <template #actions>
        <slot name="refresh">
          <ElButton
            v-if="
              ['all', 'overview', 'maintenance', 'diagnostics'].includes(
                section,
              )
            "
            :loading="state.loading"
            :disabled="state.mutating"
            @click="reload"
          >
            重新加载
          </ElButton>
        </slot>
      </template>
    </PageHeader>

    <SessionExpiredState
      v-if="state.error?.status === 401"
      :message="state.error.message"
    />
    <ForbiddenState
      v-else-if="state.error?.status === 403 && state.overview === null"
      :message="state.error.message"
    />
    <ModuleUnavailableState
      v-else-if="state.error?.status === 503 && state.overview === null"
      :message="state.error.message"
      @action="reload"
    />
    <section
      v-else-if="state.error && state.overview === null"
      role="alert"
      class="ops-state"
    >
      <h2>无法加载运维信息</h2><p>{{ state.error.message }}</p
      ><p v-if="state.error.requestId">
        请求编号：{{ state.error.requestId }}
      </p>
    </section>
    <div
      v-else-if="state.loading && state.overview === null"
      class="ops-state"
      role="status"
    >
      正在加载运维信息…
    </div>

    <div class="ops-console-page pa-page-stack">
      <template v-if="includesSection('overview')">
        <ElCard v-if="state.overview">
          <template #header><h2 class="ops-card-heading">运行状态</h2></template>
          <dl class="ops-facts ops-health-facts">
            <div
              ><dt>健康状态</dt
              ><dd>
                <ElTag :type="state.overview.health.status === 'healthy' ? 'success' : state.overview.health.status === 'degraded' ? 'warning' : 'danger'">
                  {{ healthLabels[state.overview.health.status] }}
                </ElTag>
              </dd></div
            >
            <div>
              <dt>提交</dt
              ><dd :title="state.overview.version.commit ?? undefined">
                <code v-if="state.overview.version.commit">{{ state.overview.version.commit.slice(0, 12) }}</code>
                <span v-else>源码运行</span>
              </dd>
            </div>
            <div>
              <dt>源码树</dt
              ><dd :title="state.overview.version.tree ?? undefined">
                <code v-if="state.overview.version.tree">{{ state.overview.version.tree.slice(0, 12) }}</code>
                <span v-else>源码运行</span>
              </dd>
            </div>
            <div
              ><dt>构建时间</dt
              ><dd>{{ state.overview.version.builtAt }}</dd></div
            >
            <div
              ><dt>迁移</dt
              ><dd
                >{{ state.overview.migrations.applied }} /
                {{ state.overview.migrations.target }}</dd
              ></div
            >
            <div>
              <dt>升级</dt>
              <dd :title="state.overview.upgrade.code">
                {{ upgradeLabels[state.overview.upgrade.state] }}
              </dd>
            </div>
          </dl>
          <div
            class="table-wrap"
            tabindex="0"
            role="region"
            aria-label="健康检查表，可左右滚动查看全部列"
          >
            <table class="pa-page-table">
              <thead
                ><tr
                  ><th>检查项</th><th>状态</th><th>关键项</th><th>耗时</th></tr
                ></thead
              >
              <tbody>
                <tr
                  v-for="check in state.overview.health.checks"
                  :key="check.key"
                >
                  <td>{{ check.key }}</td><td>{{
                    check.status === 'up' ? '正常' : '异常'
                  }}</td
                  ><td>{{ check.critical ? '是' : '否' }}</td
                  ><td>{{ check.latencyMs }} ms</td>
                </tr>
              </tbody>
            </table>
          </div>
        </ElCard>
      </template>

      <template v-if="includesSection('backups')">
        <slot name="backup" />
        <ElCard>
          <template #header><h2 class="ops-card-heading">备份与恢复验证</h2></template>
          <p v-if="!sourceIdentityKnown" class="ops-notice"
            >当前源码发行身份未知。历史记录可查看，创建备份及恢复验证需先满足来源资格。</p
          >
          <p v-if="runtime.providers.length" class="ops-notice">
            已登记备份适配器：{{
              runtime.providers
                .map(
                  (item) =>
                    `${item.key}（${[
                      item.backup ? '备份' : '',
                      item.restoreTargets.length ? '隔离恢复验证' : '',
                    ]
                      .filter(Boolean)
                      .join(' / ')}）`,
                )
                .join('、')
            }}
          </p>
          <div class="ops-controls">
            <label
              >服务提供者<ElSelect
                v-model="providerKey" aria-label="服务提供者"
                :disabled="state.mutating"
                @change="chooseProvider"
                ><ElOption v-for="provider in runtime.providers" :key="provider.key" :value="provider.key" :label="provider.key" /></ElSelect
              ></label
            >
            <ElButton
              type="primary"
              :disabled="
                !sourceIdentityKnown ||
                !runtime.canBackup() ||
                state.mutating ||
                !runtime.providers.find(
                  (provider) => provider.key === providerKey,
                )?.backup
              "
              @click="runtime.submitBackup(providerKey)"
            >
              创建备份
            </ElButton>
          </div>
          <div class="ops-controls">
            <label
              >备份引用<ElInput
                v-model="backupReferenceKey"
                :disabled="state.mutating"
            /></label>
            <label
              >新目标<ElSelect
                v-model="restoreTargetKey" aria-label="新目标"
                :disabled="state.mutating"
                ><ElOption v-for="target in targets" :key="target" :value="target" :label="target" /></ElSelect
              ></label
            >
            <ElButton
              :disabled="
                !sourceIdentityKnown ||
                !runtime.canRestore() ||
                state.mutating ||
                restoreTargetKey === ''
              "
              @click="
                runtime.submitRestore(
                  providerKey,
                  backupReferenceKey,
                  restoreTargetKey,
                )
              "
            >
              恢复并验证
            </ElButton>
          </div>
          <section v-if="state.error" role="alert" class="inline-error">
            <p>{{ state.error.message }}</p><p v-if="state.error.requestId">
              请求编号：{{ state.error.requestId }}
            </p>
          </section>
          <EmptyState
            v-if="state.tasks.length === 0"
            title="暂无运维任务"
            message="本次会话尚未提交备份或恢复验证任务。"
          />
          <div
            v-else
            class="table-wrap"
            tabindex="0"
            role="region"
            aria-label="运维任务表，可左右滚动查看全部列"
          >
            <table class="pa-page-table">
              <thead
                ><tr
                  ><th>类型</th><th>状态</th><th>尝试次数</th><th>更新时间</th
                  ><th>操作</th></tr
                ></thead
              >
              <tbody>
                <tr v-for="task in state.tasks" :key="task.taskKey">
                  <td>{{
                    task.taskType === 'ops.backup.create'
                      ? '创建备份'
                      : '恢复验证'
                  }}</td><td>{{ taskLabels[task.status] }}</td
                  ><td>{{ task.attemptCount }} / {{ task.maxAttempts }}</td
                  ><td>{{ task.updatedAt }}</td
                  ><td>
                    <ElButton
                      v-if="runtime.canReadTask()"
                      text
                      @click="runtime.refreshTask(task)"
                    >
                      刷新
                    </ElButton>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </ElCard>
      </template>

      <template v-if="includesSection('upgrades')"
        ><slot name="upgrade"
      /></template>
      <template
        v-if="
          (includesSection('overview') || includesSection('maintenance')) &&
          (runtime.canReadMaintenance() ||
            runtime.canMaintain() ||
            runtime.canCloseMaintenance())
        "
      >
        <ElCard>
          <template #header><h2 class="ops-card-heading">维护窗口控制</h2></template>
          <p class="ops-notice"
            >窗口生效期间，后端拒绝维护控制接口以外的 HTTP 写入并留存审计（适用于计划升级、数据库维护或安全应急维护）。</p
          >
          <p class="ops-notice">
            按本地时区 {{ timeZone }} 选择时间，提交时转换为
            UTC；已有窗口时间以 UTC 显示。窗口最长 24 小时。
          </p>
          <p v-if="state.maintenanceError" class="inline-error">{{
            state.maintenanceError.message
          }}</p>
          <dl v-if="runtime.canReadMaintenance() && state.maintenanceLoaded && state.maintenance" class="ops-facts">
            <div
              ><dt>状态</dt
              ><dd>{{ maintenanceLabels[state.maintenance.state] }}</dd></div
            ><div
              ><dt>原因</dt><dd>{{ state.maintenance.reasonKey }}</dd></div
            ><div
              ><dt>开始时间</dt><dd>{{ state.maintenance.startsAt }}</dd></div
            ><div
              ><dt>结束时间</dt><dd>{{ state.maintenance.endsAt }}</dd></div
            ><div
              ><dt>版本</dt><dd>{{ state.maintenance.revision }}</dd></div
            >
          </dl>
          <p v-else-if="runtime.canReadMaintenance() && state.maintenanceLoaded && !state.maintenanceError" class="ops-notice ops-maintenance-idle">
            <ElTag type="success" size="small">正常对外服务</ElTag>
            <span>当前无进行中或已安排的维护窗口。</span>
          </p>
          <p v-if="activeMaintenance" class="ops-notice">已有维护窗口，请先关闭，再安排新的窗口。</p>
          <div class="ops-controls">
            <label
              >原因<ElSelect v-model="reasonKey" aria-label="原因" :disabled="state.mutating"
                ><ElOption v-for="reason in runtime.maintenanceReasons" :key="reason" :value="reason" :label="reason" /></ElSelect
              ></label
            >
            <label
              >开始时间<ElDatePicker
                v-model="startsAt"
                type="datetime"
                :disabled="state.mutating"
            /></label>
            <label
              >结束时间<ElDatePicker
                v-model="endsAt"
                type="datetime"
                :disabled="state.mutating"
            /></label>
            <ElButton
              type="primary"
              :disabled="
                !runtime.canMaintain() ||
                state.mutating ||
                activeMaintenance ||
                reasonKey === '' ||
                startsAt === null ||
                endsAt === null ||
                maintenanceTimeError !== ''
              "
              @click="schedule"
            >
              安排维护
            </ElButton>
            <ElButton
              :disabled="
                !runtime.canCloseMaintenance() ||
                state.mutating ||
                !activeMaintenance
              "
              @click="runtime.closeMaintenance"
            >
              关闭维护窗口
            </ElButton>
          </div>
          <p v-if="maintenanceTimeError" role="alert" class="inline-error">
            {{ maintenanceTimeError }}
          </p>
        </ElCard>
      </template>

      <template v-if="includesSection('diagnostics')">
        <ElCard>
          <template #header><h2 class="ops-card-heading">结构化运行事件</h2></template>
          <p class="ops-notice"
            >最近 24 小时的脱敏摘要，最多 100
            个聚合组；按级别筛选后分页，不是完整审计记录。数据变化时请重新应用筛选。</p
          >
          <slot name="diagnostics" />
          <ForbiddenState
            v-if="!runtime.canReadLogs()"
            message="无权读取运行事件。"
          />
          <template v-else>
            <PageToolbar class="ops-controls pa-page-query" label="运行事件筛选">
              <label
                >来源<ElSelect v-model="draftLogSource" aria-label="来源"
                  ><ElOption v-for="source in runtime.logSources" :key="source" :value="source" :label="source" /></ElSelect
                ></label
              ><label
                >级别<ElSelect v-model="draftLogSeverity" aria-label="级别"
                  ><ElOption v-for="severity in LOG_SEVERITIES" :key="severity" :value="severity" :label="severityLabels[severity]" /></ElSelect
                ></label
              ><ElButton :loading="state.logsLoading" @click="applyLogFilter">
                应用
              </ElButton>
            </PageToolbar>
            <section v-if="state.logsError" role="alert" class="inline-error">
              <p>{{ state.logsError.message }}</p><p
                v-if="state.logsError.requestId"
              >
                请求编号：{{ state.logsError.requestId }}
              </p>
            </section>
            <EmptyState
              v-else-if="state.logs.length === 0 && !state.logsLoading"
              title="暂无运行事件"
              message="没有符合当前筛选条件的结构化事件。"
            />
            <div
              v-else
              class="table-wrap"
              tabindex="0"
              role="region"
              aria-label="运行事件表，可左右滚动查看全部列"
            >
              <table class="pa-page-table">
                <thead
                  ><tr
                    ><th>时间</th><th>级别</th><th>组件</th><th>事件</th
                    ><th>出现次数</th></tr
                  ></thead
                ><tbody>
                  <tr
                    v-for="entry in state.logs"
                    :key="`${entry.eventKey}-${entry.occurredAt}`"
                  >
                    <td>{{ entry.occurredAt }}</td><td>{{
                      severityLabels[entry.severity]
                    }}</td
                    ><td>{{ entry.componentKey }}</td
                    ><td>{{ entry.message }}</td
                    ><td>{{ entry.occurrences }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div class="pa-page-results-actions">
              <ElButton
                v-if="state.logCursor"
                :loading="state.logsLoading"
                @click="runtime.loadLogs(true)"
                >返回第一页</ElButton
              >
              <ElButton
                v-if="state.logNextCursor"
                :loading="state.logsLoading"
                @click="runtime.loadLogs(false)"
              >
                下一页
              </ElButton>
            </div>
          </template>
        </ElCard>
      </template>
      <template v-if="includesSection('providers')"
        ><slot name="providers"
      /></template>
    </div>
</template>

<style scoped>
  .ops-notice {
    color: var(--el-text-color-secondary);
    line-height: 1.7;
    margin: 12px 0 20px;
  }
  .ops-maintenance-idle {
    display: flex;
    align-items: center;
    gap: 8px;
  }
  .ops-state {
    padding: var(--pa-space-md) 0;
  }
  .ops-card-heading {
    margin: 0;
    font-size: var(--el-font-size-medium);
  }
  .ops-facts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 152px), 1fr));
    gap: var(--pa-space-md) var(--pa-space-lg);
    margin: 0 0 var(--pa-space-md);
  }
  .ops-facts div {
    min-width: 0;
  }
  .ops-facts dt {
    color: var(--el-text-color-secondary);
    font-size: 13px;
  }
  .ops-facts dd {
    margin: 4px 0 0;
    overflow-wrap: break-word;
  }
  .ops-health-facts dd {
    line-height: 24px;
  }
  .ops-controls {
    display: flex;
    align-items: end;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 20px;
  }
  .ops-controls label {
    display: grid;
    min-width: 180px;
    gap: 6px;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }
  .inline-error {
    padding: 12px 0;
    color: var(--el-color-danger);
  }
  .inline-error p {
    margin: 0 0 4px;
  }
  .table-wrap {
    width: 100%;
    overflow-x: auto;
    margin-bottom: 16px;
  }
  .table-wrap:focus-visible {
    outline: 2px solid var(--el-color-primary);
    outline-offset: -2px;
  }
  .mono {
    font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  }
  @media (max-width: 640px) {
    .ops-controls {
      align-items: stretch;
      flex-direction: column;
    }
    .ops-controls label {
      width: 100%;
    }
    .ops-controls :deep(.el-button) {
      width: 100%;
    }
  }
</style>
