<script setup lang="ts">
  import { ArrowDown } from '@element-plus/icons-vue';
  import {
    EmptyState,
    ForbiddenState,
    ModuleUnavailableState,
    PageContent,
    PageHeader,
    PageToolbar,
    SessionExpiredState,
  } from '@peanut-admin/ui-vue';
  import {
    ElAlert,
    ElButton,
    ElCard,
    ElDropdown,
    ElDropdownItem,
    ElDropdownMenu,
    ElIcon,
    ElPagination,
    ElPopconfirm,
  } from 'element-plus';
  import { computed, onMounted } from 'vue';
  import { useI18n } from 'vue-i18n';
  import { useTaskJobRuntime } from './runtime';

  const runtime = useTaskJobRuntime();
  const { t } = useI18n();
  const { state } = runtime;

  const errorMessage = computed(() =>
    state.error?.messageKey
      ? t(state.error.messageKey, { status: state.error.status ?? '' })
      : state.error?.message ?? ''
  );
  const actionMessage = computed(() => {
    const feedback = state.actionFeedback;
    if (!feedback) return '';
    if (feedback.kind === 'success')
      return t(
        feedback.operation === 'cancel'
          ? 'taskJobs.feedback.cancelled'
          : 'taskJobs.feedback.retried'
      );
    return feedback.error?.messageKey
      ? t(feedback.error.messageKey, { status: feedback.error.status ?? '' })
      : feedback.error?.message ?? '';
  });
  const actionNeedsReload = (jobKey: string): boolean =>
    state.actionFeedback?.jobKey === jobKey &&
    (state.actionFeedback.kind === 'error' ||
      state.actionFeedback.refreshFailed);
  const statusLabel = (status: string): string =>
    t(`taskJobs.status.${status}`);
  const statuses = [
    'queued',
    'running',
    'succeeded',
    'dead',
    'cancelled',
  ] as const;

  onMounted(runtime.load);
</script>

<template>
  <PageContent class="pa-list-page">
    <PageHeader>
      <h1>{{ $t('taskJobs.title') }}</h1>
      <p class="pa-page-header__description">{{ $t('taskJobs.description') }}</p>
    </PageHeader>
    <ElCard class="general-card" shadow="never">
      <PageToolbar
        class="pa-page-query"
        :label="$t('taskJobs.filter.status')"
      >
        <ElButton
          v-for="status in statuses"
          :key="status"
          :type="state.status === status ? 'primary' : 'default'"
          :aria-label="
            $t('taskJobs.aria.filterStatus', { status: statusLabel(status) })
          "
          :aria-pressed="state.status === status"
          :disabled="state.mutating"
          @click="runtime.setStatus(status)"
        >
          {{ statusLabel(status) }}
        </ElButton>
      </PageToolbar>
      <div class="pa-page-results-toolbar pa-page-results-toolbar--standalone">
        <div class="pa-page-results-actions pa-page-results-actions--right">
          <ElDropdown trigger="click">
            <ElButton>
              {{ $t('taskJobs.listActions') }}
              <ElIcon class="el-icon--right"><ArrowDown /></ElIcon>
            </ElButton>
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem
                  :disabled="state.loading || state.mutating"
                  @click="runtime.load"
                >
                  {{ $t('taskJobs.action.reload') }}
                </ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
        </div>
      </div>
      <section
        v-if="state.actionFeedback"
        class="task-action-feedback"
        :role="state.actionFeedback.kind === 'error' ? 'alert' : 'status'"
        aria-live="polite"
      >
        <ElAlert
          :title="actionMessage"
          :type="state.actionFeedback.kind === 'success' ? 'success' : 'error'"
          :closable="false"
          show-icon
        />
        <p v-if="state.actionFeedback.requestId">
          {{ $t('taskJobs.error.requestId') }}:
          {{ state.actionFeedback.requestId }}
        </p>
        <p v-if="state.actionFeedback.refreshFailed">
          {{ $t('taskJobs.feedback.refreshFailed') }}
        </p>
      </section>

      <SessionExpiredState
        v-if="state.error?.status === 401"
        :message="errorMessage"
      />
      <ForbiddenState
        v-else-if="state.error?.status === 403"
        :message="errorMessage"
      />
      <ModuleUnavailableState
        v-else-if="state.error?.status === 503"
        :message="errorMessage"
        @action="runtime.load"
      />
      <section v-else-if="state.error" role="alert" class="task-state">
        <h2>{{ $t('taskJobs.error.title') }}</h2>
        <p>{{ errorMessage }}</p>
        <p v-if="state.error.requestId">
          {{ $t('taskJobs.error.requestId') }}: {{ state.error.requestId }}
        </p>
      </section>
      <div v-else-if="state.loading" class="task-state" role="status">
        {{ $t('taskJobs.loading') }}
      </div>
      <EmptyState
        v-else-if="state.items.length === 0"
        :title="$t('taskJobs.empty.title')"
        :message="$t('taskJobs.empty.message')"
      />
      <div v-else class="task-table-wrap">
        <table class="task-table" :aria-label="$t('taskJobs.table.label')">
          <thead
            ><tr
              ><th>{{ $t('taskJobs.column.type') }}</th
              ><th>{{ $t('taskJobs.column.status') }}</th
              ><th>{{ $t('taskJobs.column.attempts') }}</th
              ><th>{{ $t('taskJobs.column.error') }}</th
              ><th>{{ $t('taskJobs.column.updated') }}</th
              ><th>{{ $t('taskJobs.column.actions') }}</th></tr
            ></thead
          >
          <tbody>
            <tr v-for="job in state.items" :key="job.jobKey">
              <td>{{ job.taskType }}</td
              ><td>{{ statusLabel(job.status) }}</td>
              <td>{{ job.attemptCount }} / {{ job.maxAttempts }}</td>
              <td>{{ job.lastErrorCode ?? '-' }}</td
              ><td>{{ job.updatedAt }}</td>
              <td>
                <ElPopconfirm
                  v-if="job.status === 'queued'"
                  :title="$t('taskJobs.confirm.cancel')"
                  :confirm-button-text="$t('taskJobs.action.confirm')"
                  :cancel-button-text="$t('taskJobs.action.keep')"
                  @confirm="runtime.cancel(job)"
                >
                  <template #reference>
                    <ElButton
                      text
                      :aria-label="
                        $t('taskJobs.aria.cancel', { name: job.taskType })
                      "
                      :disabled="
                        !runtime.canManage('cancel') ||
                        state.mutating ||
                        actionNeedsReload(job.jobKey)
                      "
                    >
                      {{ $t('taskJobs.action.cancel') }}
                    </ElButton>
                  </template>
                </ElPopconfirm>
                <ElPopconfirm
                  v-if="job.status === 'dead'"
                  :title="$t('taskJobs.confirm.retry')"
                  :confirm-button-text="$t('taskJobs.action.confirm')"
                  :cancel-button-text="$t('taskJobs.action.keep')"
                  @confirm="runtime.retry(job)"
                >
                  <template #reference>
                    <ElButton
                      text
                      :aria-label="
                        $t('taskJobs.aria.retry', { name: job.taskType })
                      "
                      :disabled="
                        !runtime.canManage('retry') ||
                        state.mutating ||
                        actionNeedsReload(job.jobKey)
                      "
                    >
                      {{ $t('taskJobs.action.retry') }}
                    </ElButton>
                  </template>
                </ElPopconfirm>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <ElPagination
        v-if="!state.error && state.total > 0"
        class="task-pagination"
        :current-page="state.page"
        :page-size="state.pageSize"
        :total="state.total"
        :disabled="state.loading || state.mutating"
        :aria-label="$t('taskJobs.pagination.label')"
        layout="total, prev, pager, next"
        @current-change="runtime.setPage"
      />
    </ElCard>
  </PageContent>
</template>

<style scoped>
  .task-state {
    padding: 24px 0;
  }
  .task-action-feedback {
    margin: 12px 0;
  }
  .task-action-feedback p {
    margin: 6px 0 0;
    color: var(--el-text-color-secondary);
  }
  .task-table-wrap {
    overflow-x: auto;
  }
  .task-pagination {
    margin-top: 16px;
    justify-content: flex-end;
  }
  .task-table {
    width: 100%;
    border-collapse: collapse;
  }
  .task-table th,
  .task-table td {
    padding: 10px 8px;
    border-bottom: 1px solid var(--el-border-color);
    text-align: left;
  }
</style>
