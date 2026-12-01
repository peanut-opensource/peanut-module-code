<script setup lang="ts">
  import { ArrowDown } from '@element-plus/icons-vue';
  import {
    ElAlert,
    ElButton,
    ElCard,
    ElCollapse,
    ElCollapseItem,
    ElForm,
    ElFormItem,
    ElIcon,
    ElSelect,
    ElOption,
    ElTable,
    ElTableColumn,
    ElProgress,
    ElTag,
    ElDropdown,
    ElDropdownMenu,
    ElDropdownItem,
    ElCheckbox,
    ElEmpty,
    ElInput,
    ElPagination,
    ElDialog,
  } from 'element-plus';
  import { PageContent, PageHeader, PageToolbar } from '@peanut-admin/ui-vue';
  import { useMediaQuery } from '@vueuse/core';
  import { computed, onMounted, ref } from 'vue';
  import { useI18n } from 'vue-i18n';
  import { useImportExportRuntime } from './runtime';

  const { t } = useI18n();
  const runtime = useImportExportRuntime();
  const { state } = runtime;
  const providerKey = ref('');
  const inputFileKey = ref('');
  const mappingJson = ref('{}');
  const formError = ref('');
  const errorPreviewVisible = ref(false);
  const openErrorPreview = async (fileKey: string) => {
    errorPreviewVisible.value = false;
    await runtime.previewErrors(fileKey);
    errorPreviewVisible.value = state.errorPreview?.fileKey === fileKey;
  };
  const narrow = useMediaQuery('(max-width: 768px)');
  const visibleColumns = ref(['direction', 'progress', 'rows', 'expires']);
  const optionalColumns = ['direction', 'progress', 'rows', 'expires'];
  const toggleColumn = (column: string) => {
    visibleColumns.value = visibleColumns.value.includes(column)
      ? visibleColumns.value.filter((item) => item !== column)
      : [...visibleColumns.value, column];
  };
  const selectFile = (fileKey: string) => {
    inputFileKey.value = fileKey;
  };
  const busy = computed(() => state.loading || state.mutating);
  const mutationLocked = computed(
    () =>
      state.actionFeedback?.kind === 'unknown' ||
      state.actionFeedback?.refreshFailed === true
  );
  const feedbackMessage = computed(() =>
    state.actionFeedback?.kind === 'unknown'
      ? t('importExport.actionUnknown')
      : t('importExport.actionAccepted')
  );
  const errorMessage = computed(() => {
    const messages: Record<number, string> = {
      401: 'importExport.error401',
      403: 'importExport.error403',
      404: 'importExport.error404',
      409: 'importExport.error409',
      422: 'importExport.error422',
      503: 'importExport.error503',
    };
    return t(messages[state.error?.status ?? 0] ?? 'importExport.error');
  });
  const changePage = (page: number): Promise<void> => {
    state.page = page;
    return runtime.load();
  };
  const cancelOperation = (operationKey: string) => {
    const operation = state.items.find(
      (item) => item.operationKey === operationKey
    );
    if (operation) return runtime.cancel(operation);
    return Promise.resolve();
  };
  const canImport = computed(() => runtime.canCreate('import'));
  const canExport = computed(() => runtime.canCreate('export'));
  const canCancel = computed(runtime.canCancel);
  const canDownload = computed(runtime.canDownload);
  const statuses = [
    'queued',
    'running',
    'cancel_requested',
    'succeeded',
    'failed',
    'cancelled',
    'expired',
  ] as const;
  const submitImport = async (): Promise<void> => {
    formError.value = '';
    let mapping: unknown;
    try {
      mapping = JSON.parse(mappingJson.value) as unknown;
      if (
        typeof mapping !== 'object' ||
        mapping === null ||
        Array.isArray(mapping) ||
        Object.keys(mapping).length === 0 ||
        Object.values(mapping).some((value) => typeof value !== 'string')
      )
        throw new Error();
    } catch {
      formError.value = t('importExport.mappingInvalid');
      return;
    }
    await runtime.submitImport(
      providerKey.value.trim(),
      inputFileKey.value.trim(),
      mapping as Record<string, string>
    );
  };
  onMounted(runtime.load);
</script>

<template>
  <PageContent class="pa-list-page">
    <PageHeader>
      <h1>{{ t('importExport.title') }}</h1>
      <p class="pa-page-header__description">
        {{ t('importExport.description') }}
      </p>
    </PageHeader>
    <ElCard class="general-card" shadow="never">
      <slot
        v-if="canImport"
        name="submission"
        :disabled="busy || mutationLocked"
      />
      <ElCollapse v-if="canImport || canExport">
        <ElCollapseItem name="create" title="高级任务提交">
          <section
            class="submission"
            :aria-label="t('importExport.createDescription')"
          >
            <p class="hint"
              >{{
                t('importExport.createDescription')
              }}
              仅支持当前应用已登记并授权的
              provider；此处不代表所有业务均已开放导入。</p
            >
            <label
              >{{ t('importExport.provider')
              }}<ElInput
                v-model="providerKey"
                :disabled="busy"
                :placeholder="t('importExport.providerPlaceholder')"
                v-bind="{ ariaLabel: t('importExport.provider') }"
            /></label>
            <label
              >{{ t('importExport.file')
              }}<ElInput
                v-model="inputFileKey"
                :disabled="busy"
                :placeholder="t('importExport.filePlaceholder')"
                v-bind="{ ariaLabel: t('importExport.file') }"
            /></label>
            <slot name="file-picker" :select="selectFile" :disabled="busy" />
            <label
              >{{ t('importExport.mapping')
              }}<ElInput
                v-model="mappingJson"
                type="textarea"
                :disabled="busy"
                placeholder='{"CSV heading":"column_key"}'
                v-bind="{ ariaLabel: t('importExport.mapping') }"
            /></label>
            <ElAlert
              v-if="formError"
              :title="formError"
              type="warning"
              :closable="false"
            />
            <div class="operations-actions">
              <ElButton
                v-if="canImport"
                type="primary"
                :disabled="
                  busy ||
                  mutationLocked ||
                  !providerKey.trim() ||
                  !inputFileKey.trim()
                "
                @click="submitImport"
                >{{ t('importExport.import') }}</ElButton
              >
              <ElButton
                v-if="canExport"
                :disabled="busy || mutationLocked || !providerKey.trim()"
                @click="runtime.submitExport(providerKey.trim())"
                >{{ t('importExport.export') }}</ElButton
              >
            </div>
          </section>
        </ElCollapseItem>
      </ElCollapse>
      <PageToolbar class="pa-page-query" :label="t('importExport.status')">
        <ElForm class="pa-page-filters" label-position="left"
          ><ElFormItem :label="t('importExport.status')">
            <ElSelect
              :model-value="state.status"
              :disabled="busy"
              @change="runtime.setStatus"
              ><ElOption
                v-for="status in statuses"
                :key="status"
                :label="t(`importExport.status.${status}`)"
                :value="status"
            /></ElSelect> </ElFormItem
        ></ElForm>
      </PageToolbar>
      <div class="pa-page-results-toolbar pa-page-results-toolbar--standalone">
        <div class="pa-page-results-title"
          ><h2>{{ t('importExport.taskList') }}</h2
          ><span>{{ state.total }} 条</span></div
        >
        <div class="pa-page-results-actions pa-page-results-actions--right">
          <ElDropdown trigger="click">
            <ElButton>
              {{ t('importExport.tableActions') }}
              <ElIcon class="el-icon--right"><ArrowDown /></ElIcon>
            </ElButton>
            <template #dropdown>
              <ElDropdownMenu>
                <ElDropdownItem :disabled="busy" @click="runtime.load">
                  {{ t('importExport.refresh') }}
                </ElDropdownItem>
              </ElDropdownMenu>
            </template>
          </ElDropdown>
          <ElDropdown trigger="click" :hide-on-click="false"
            ><ElButton>显示列</ElButton
            ><template #dropdown
              ><ElDropdownMenu
                ><ElDropdownItem v-for="column in optionalColumns" :key="column"
                  ><ElCheckbox
                    :model-value="visibleColumns.includes(column)"
                    :label="column"
                    :value="column"
                    @change="toggleColumn(column)"
                    >{{ t(`importExport.${column}`) }}</ElCheckbox
                  ></ElDropdownItem
                ></ElDropdownMenu
              ></template
            ></ElDropdown
          >
        </div>
      </div>
      <ElAlert
        v-if="state.actionFeedback"
        :title="feedbackMessage"
        :type="state.actionFeedback.kind === 'accepted' ? 'success' : 'warning'"
        :closable="false"
        show-icon
      >
        <p v-if="state.actionFeedback.operationKey">
          {{ t('importExport.actionOperationKey') }}:
          {{ state.actionFeedback.operationKey }}
        </p>
        <p v-if="state.actionFeedback.taskJobKey">
          {{ t('importExport.actionTaskKey') }}:
          {{ state.actionFeedback.taskJobKey }}
        </p>
        <p v-if="state.actionFeedback.requestId">
          {{ t('importExport.requestId') }}:
          {{ state.actionFeedback.requestId }}
        </p>
        <p v-if="state.actionFeedback.refreshFailed">{{
          t('importExport.actionRefreshFailed')
        }}</p>
        <ElButton
          v-if="
            state.actionFeedback.kind === 'unknown' &&
            state.actionFeedback.verifiedRead
          "
          type="warning"
          @click="runtime.acknowledgeUnknown"
          >{{ t('importExport.actionReviewed') }}</ElButton
        >
      </ElAlert>
      <ElAlert
        v-if="state.error"
        :title="errorMessage"
        type="warning"
        :closable="false"
        show-icon
      >
        <p>{{ state.error.message }}</p>
        <p v-if="state.error.requestId"
          >{{ t('importExport.requestId') }}: {{ state.error.requestId }}</p
        >
      </ElAlert>
      <ElTable
        v-loading="state.loading"
        class="pa-page-table"
        :data="state.items"
        row-key="operationKey"
        border
        max-height="max(240px, calc(100dvh - 380px))"
        scrollbar-tabindex="0"
        :aria-label="t('importExport.title')"
      >
        <ElTableColumn
          prop="operationKey"
          label="任务编号"
          min-width="210"
          :fixed="narrow ? false : 'left'"
          show-overflow-tooltip
        />
        <ElTableColumn
          prop="providerKey"
          :label="t('importExport.provider')"
          min-width="190"
          :fixed="narrow ? false : 'left'"
          show-overflow-tooltip
        />
        <ElTableColumn
          v-if="visibleColumns.includes('direction')"
          :label="t('importExport.direction')"
          width="100"
          ><template #default="{ row, $index }">
            <!-- Element Plus probes this slot with an empty row at index -1. -->
            <template v-if="$index >= 0">{{
              t(`importExport.direction.${row.direction}`)
            }}</template>
          </template></ElTableColumn
        >
        <ElTableColumn :label="t('importExport.status')" width="170"
          ><template #default="{ row, $index }"
            ><ElTag
              v-if="$index >= 0"
              :type="
                row.status === 'failed'
                  ? 'danger'
                  : row.status === 'succeeded'
                  ? 'success'
                  : 'info'
              "
              >{{ t(`importExport.status.${row.status}`) }}</ElTag
            ><div v-if="row.lastErrorCode" class="operation-error">{{
              row.lastErrorCode
            }}</div></template
          ></ElTableColumn
        >
        <ElTableColumn
          v-if="visibleColumns.includes('progress')"
          :label="t('importExport.progress')"
          width="170"
          ><template #default="{ row, $index }"
            ><ElProgress
              v-if="$index >= 0"
              :percentage="
                Math.min(
                  100,
                  Math.round(
                    (row.processedRows /
                      Math.max(row.totalRows, row.processedRows, 1)) *
                      100
                  )
                )
              "
            /><small v-if="$index >= 0"
              >{{ row.processedRows }} / {{ row.totalRows }}</small
            ></template
          ></ElTableColumn
        >
        <ElTableColumn
          v-if="visibleColumns.includes('rows')"
          :label="t('importExport.rows')"
          min-width="180"
          ><template #default="{ row, $index }">
            <template v-if="$index >= 0">{{
              t('importExport.rowsSummary', {
                accepted: row.acceptedRows,
                rejected: row.rejectedRows,
              })
            }}</template>
          </template></ElTableColumn
        >
        <ElTableColumn
          v-if="visibleColumns.includes('expires')"
          prop="retentionUntil"
          :label="t('importExport.expires')"
          width="190"
        />
        <ElTableColumn
          :label="t('importExport.actions')"
          :width="narrow ? 160 : 230"
          fixed="right"
          ><template #default="{ row, $index }"
            ><div v-if="$index >= 0" class="operations-actions">
              <ElButton
                v-if="['queued', 'running'].includes(row.status) && canCancel"
                link
                type="warning"
                :disabled="busy || mutationLocked"
                @click="cancelOperation(row.operationKey)"
                >{{ t('importExport.cancel') }}</ElButton
              >
              <ElButton
                v-if="row.resultFileKey"
                link
                type="primary"
                :disabled="busy || !canDownload"
                @click="runtime.download(row.resultFileKey)"
                >{{ t('importExport.result') }}</ElButton
              >
              <ElButton
                v-if="row.errorFileKey"
                link
                type="primary"
                :loading="state.previewLoading"
                :disabled="busy || !canDownload"
                @click="openErrorPreview(row.errorFileKey)"
                >{{ t('importExport.previewErrors') }}</ElButton
              >
              <ElButton
                v-if="row.errorFileKey"
                link
                type="danger"
                :disabled="busy || !canDownload"
                @click="runtime.download(row.errorFileKey)"
                >{{ t('importExport.errors') }}</ElButton
              >
              <small
                v-if="(row.errorFileKey || row.resultFileKey) && !canDownload"
              >
                {{ t('importExport.filePermissionRequired') }}
              </small>
            </div></template
          ></ElTableColumn
        >
        <template #empty
          ><ElEmpty
            :description="state.error ? errorMessage : t('importExport.empty')"
        /></template>
      </ElTable>
      <ElDialog
        v-model="errorPreviewVisible"
        :title="t('importExport.previewTitle')"
        width="min(720px, 94vw)"
        @closed="runtime.clearErrorPreview()"
      >
        <p>{{ t('importExport.previewHint') }}</p>
        <ElTable
          :data="state.errorPreview?.rows ?? []"
          border
          max-height="380px"
          :aria-label="t('importExport.previewTitle')"
        >
          <ElTableColumn
            prop="rowNumber"
            :label="t('importExport.rowNumber')"
            width="110"
          />
          <ElTableColumn
            prop="columnKey"
            :label="t('importExport.columnKey')"
            min-width="150"
          />
          <ElTableColumn
            prop="errorCode"
            :label="t('importExport.errorCode')"
            min-width="220"
          />
          <template #empty><el-empty :image-size="64" /></template>
        </ElTable>
        <ElAlert
          v-if="state.errorPreview?.truncated"
          :title="t('importExport.previewTruncated')"
          type="info"
          :closable="false"
        />
      </ElDialog>
      <div class="pa-page-pagination">
        <ElPagination
          :current-page="state.page"
          :page-size="state.pageSize"
          :total="state.total"
          :disabled="busy"
          :page-sizes="[20, 50, 100]"
          layout="total, sizes, prev, pager, next"
          @size-change="(size: number) => { state.pageSize = size; changePage(1); }"
          @current-change="changePage"
        />
      </div>
    </ElCard>
  </PageContent>
</template>

<style scoped>
  .hint {
    color: var(--el-text-color-secondary);
    line-height: 1.7;
  }
  .submission {
    display: grid;
    gap: 12px;
    max-width: 720px;
    margin-bottom: 24px;
  }
  .submission label {
    display: grid;
    gap: 6px;
  }
  .operations-actions {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
  }
  .operations-actions :deep(.el-button + .el-button) {
    margin-left: 0;
  }
  .operation-error {
    margin-top: 4px;
    color: var(--el-color-danger);
    font-size: 12px;
  }
</style>
