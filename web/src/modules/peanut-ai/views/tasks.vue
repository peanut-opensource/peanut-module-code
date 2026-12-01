<script setup lang="ts">
  import { PageContent, PageHeader } from '@peanut-admin/ui-vue';
  import { registerTenantDisposer } from '@peanut-admin/vue';
  import {
    computed,
    onActivated,
    onBeforeUnmount,
    onDeactivated,
    onMounted,
    ref,
  } from 'vue';
  import { useRoute } from 'vue-router';
  import { hasMenuAction } from '@/hooks/permission';
  import randomUuid from '../random-uuid';
  import {
    capabilityLabels,
    listTasks,
    listThumbnails,
    pngSource,
    requestStatus,
    runTask,
    type TaskListItem,
  } from '../api';

  const route = useRoute();
  const canUse = (action: 'run' | 'inspect') =>
    hasMenuAction(`peanut.ai.tasks.${action}`, route.path, 'peanut.ai.use');
  const items = ref<TaskListItem[]>([]);
  const total = ref(0);
  const page = ref(1);
  const pageSize = ref(20);
  const loading = ref(false);
  const running = ref<number>();
  const notice = ref('');
  type DetailKind = 'prompt' | 'image';
  const detailOpen = ref(false);
  const detailKind = ref<DetailKind>('prompt');
  const detailValue = ref<string>();
  const detailLoading = ref(false);
  const detailError = ref(false);
  const detailTitle = computed(
    () =>
      ({
        prompt: '原始提示词',
        image: '生成图片',
      }[detailKind.value])
  );
  const thumbnails = ref<Record<number, string>>({});
  let request: AbortController | undefined;
  let trigger: AbortController | undefined;
  let detailRequest: AbortController | undefined;
  let thumbnailRequest: AbortController | undefined;
  const statusLabels = {
    queued: '排队中',
    running: '运行中',
    succeeded: '已完成',
    failed: '失败',
    unknown: '待核对',
    dead: '失败终止',
    cancelled: '已取消',
  };
  const capabilityLabel = (task: TaskListItem) =>
    capabilityLabels[task.capability];
  const statusLabel = (status: keyof typeof statusLabels) =>
    statusLabels[status];

  function clearThumbnails() {
    thumbnailRequest?.abort();
    thumbnailRequest = undefined;
    thumbnails.value = {};
  }

  async function loadThumbnails(tasks: TaskListItem[]) {
    clearThumbnails();
    const ids = tasks
      .filter((task) => task.has_image)
      .map((task) => task.task_id);
    if (!ids.length) return;
    const current = new AbortController();
    thumbnailRequest = current;
    try {
      const chunks: number[][] = [];
      for (let start = 0; start < ids.length; start += 4) {
        chunks.push(ids.slice(start, start + 4));
      }
      await chunks.reduce<Promise<void>>(async (prev, chunk) => {
        await prev;
        if (current.signal.aborted) return;
        const { data } = await listThumbnails(chunk, current.signal);
        if (current.signal.aborted) return;
        data.items.forEach(({ task_id: id, image }) => {
          thumbnails.value[id] = pngSource(image);
        });
      }, Promise.resolve());
    } catch {
      // The full preview remains available from the result cell.
    } finally {
      if (thumbnailRequest === current) thumbnailRequest = undefined;
    }
  }

  async function load() {
    if (request) return;
    const current = new AbortController();
    request = current;
    loading.value = true;
    try {
      const { data } = await listTasks(page.value, current.signal);
      if (current.signal.aborted) return;
      items.value = data.items;
      total.value = data.total;
      pageSize.value = data.page_size;
      loadThumbnails(data.items);
    } catch {
      if (!current.signal.aborted) notice.value = '读取任务失败，请刷新。';
    } finally {
      if (request === current) {
        request = undefined;
        loading.value = false;
      }
    }
  }

  async function execute(task: TaskListItem) {
    if (trigger || !canUse('run')) return;
    const current = new AbortController();
    trigger = current;
    running.value = task.task_id;
    notice.value = '';
    try {
      const { data } = await runTask(task.task_id, current.signal);
      if (current.signal.aborted) return;
      notice.value = data.accepted
        ? `已请求执行 #${task.task_id}。请刷新查看状态或打开结果。`
        : `#${task.task_id} 当前不可手动执行。请刷新查看状态。`;
    } catch {
      if (!current.signal.aborted)
        notice.value = '执行回执未收到，请先刷新查看原任务状态。';
    } finally {
      if (trigger === current) {
        trigger = undefined;
        running.value = undefined;
        load();
      }
    }
  }

  function closeDetail() {
    detailRequest?.abort();
    detailRequest = undefined;
    detailOpen.value = false;
    detailValue.value = undefined;
    detailLoading.value = false;
    detailError.value = false;
  }

  async function previewDetail(task: TaskListItem, kind: DetailKind) {
    if (!canUse('inspect')) return;
    closeDetail();
    detailKind.value = kind;
    detailOpen.value = true;
    const current = new AbortController();
    detailRequest = current;
    detailLoading.value = true;
    try {
      const { data } = await requestStatus(
        task.request_key,
        current.signal,
        kind === 'prompt' ? 'prompt' : undefined
      );
      if (current.signal.aborted) return;
      if (kind === 'prompt') {
        detailValue.value = data.original_prompt;
      } else if (data.result?.image && data.result.mime_type === 'image/png') {
        detailValue.value = pngSource(data.result.image);
      }
    } catch {
      if (!current.signal.aborted) detailError.value = true;
    } finally {
      if (detailRequest === current) {
        detailRequest = undefined;
        detailLoading.value = false;
      }
    }
  }

  function clear() {
    closeDetail();
    clearThumbnails();
    request?.abort();
    trigger?.abort();
    request = undefined;
    trigger = undefined;
    loading.value = false;
    running.value = undefined;
    items.value = [];
    total.value = 0;
    page.value = 1;
    notice.value = '';
  }

  onMounted(load);
  onActivated(load);
  onDeactivated(clear);
  const unregister = registerTenantDisposer(
    `peanut.ai.tasks.${randomUuid()}`,
    clear
  );
  onBeforeUnmount(() => {
    clear();
    unregister();
  });
</script>

<template>
  <PageContent class="pa-page-stack">
    <PageHeader>
      <h1>AI 任务管理</h1>
      <template #actions>
        <el-button :loading="loading" @click="load">刷新</el-button>
        <el-button @click="$router.push({ name: 'peanut.ai.trial' })"
          >AI 试用</el-button
        >
      </template>
    </PageHeader>
    <el-alert
      v-if="notice"
      :title="notice"
      type="info"
      :closable="false"
      show-icon
    />
    <el-card class="general-card">
      <el-table
        v-loading="loading"
        :data="items"
        row-key="task_id"
        empty-text="暂无 AI 任务"
      >
        <el-table-column label="任务" width="128">
          <template #default="{ row }">
            <div>#{{ row.task_id }} · {{ capabilityLabel(row) }}</div>
            <span class="row-meta" :title="row.model_key">{{
              row.model_key
            }}</span>
          </template>
        </el-table-column>
        <el-table-column label="提示词" min-width="178">
          <template #default="{ row }">
            <button
              v-if="row.prompt_preview !== null && canUse('inspect')"
              type="button"
              class="cell-action prompt-link"
              @click="previewDetail(row, 'prompt')"
              >{{ row.prompt_preview }}</button
            >
            <span v-else>{{ row.prompt_preview ?? '—' }}</span>
          </template>
        </el-table-column>
        <el-table-column label="生成结果" width="90">
          <template #default="{ row }">
            <button
              v-if="row.has_image && canUse('inspect')"
              type="button"
              class="cell-action"
              :aria-label="`查看任务 #${row.task_id} 大图`"
              @click="previewDetail(row, 'image')"
            >
              <img
                v-if="thumbnails[row.task_id]"
                :src="thumbnails[row.task_id]"
                class="thumbnail"
                alt="生成图片缩略图"
              />
              <span v-else class="image-link">查看图片</span>
            </button>
            <span v-else>—</span>
          </template>
        </el-table-column>
        <el-table-column label="AI 状态" width="90">
          <template #default="{ row }">
            <el-popover
              v-if="row.error"
              trigger="click"
              placement="bottom"
              :width="240"
              :persistent="false"
            >
              <template #reference>
                <button
                  type="button"
                  class="cell-action"
                  :aria-label="`${statusLabel(row.status)}，查看原因`"
                >
                  <el-tag
                    size="small"
                    :type="row.status === 'failed' ? 'danger' : 'warning'"
                  >
                    {{ statusLabel(row.status) }}
                  </el-tag>
                </button>
              </template>
              <div class="reason-text">{{ row.error }}</div>
            </el-popover>
            <el-tag
              v-else
              size="small"
              :type="row.status === 'succeeded' ? 'success' : 'info'"
            >
              {{ statusLabel(row.status) }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column label="后台作业" width="136">
          <template #default="{ row }">
            <template v-if="row.job_key">
              <div v-if="row.job_status">
                {{ statusLabel(row.job_status) }} · {{ row.attempt_count }} 次
              </div>
              <code class="job-key" :title="row.job_key">{{
                row.job_key
              }}</code>
            </template>
            <span v-else>—</span>
          </template>
        </el-table-column>
        <el-table-column label="操作" width="146">
          <template #default="{ row }">
            <el-button
              v-if="row.can_run && canUse('run')"
              type="primary"
              link
              :loading="running === row.task_id"
              :disabled="running !== undefined"
              @click="execute(row)"
            >
              手动执行
            </el-button>
            <el-button
              link
              @click="
                $router.push({
                  name: 'peanut.ai.trial',
                  query: { request_key: row.request_key },
                })
              "
            >
              查看结果
            </el-button>
            <div v-if="row.can_run && row.queue_expires_at">
              {{ new Date(row.queue_expires_at * 1000).toLocaleString() }} 到期
            </div>
          </template>
        </el-table-column>
      </el-table>
      <el-pagination
        v-if="total > pageSize"
        v-model:current-page="page"
        :page-size="pageSize"
        :total="total"
        :disabled="loading"
        layout="prev, pager, next"
        @current-change="load"
      />
    </el-card>
    <el-dialog
      v-model="detailOpen"
      :title="detailTitle"
      width="min(860px, calc(100vw - 32px))"
      @close="closeDetail"
    >
      <p v-if="detailLoading" role="status">正在读取…</p>
      <p v-else-if="detailError" role="alert">读取失败，请重新打开。</p>
      <p v-else-if="detailValue === undefined">{{ detailTitle }}已不可用。</p>
      <img
        v-else-if="detailKind === 'image'"
        :src="detailValue"
        class="full-image"
        alt="生成的原始图片"
      />
      <el-input
        v-else
        :model-value="detailValue"
        type="textarea"
        :rows="8"
        readonly
        aria-label="原始提示词"
      />
    </el-dialog>
  </PageContent>
</template>

<style scoped>
  .cell-action {
    display: inline-block;
    padding: 0;
    border: 0;
    background: none;
    color: inherit;
    font: inherit;
    cursor: pointer;
  }
  .prompt-link,
  .image-link {
    color: var(--el-color-primary);
  }
  .prompt-link {
    max-width: 100%;
    text-align: left;
    overflow-wrap: anywhere;
  }
  .prompt-link:hover,
  .image-link:hover {
    text-decoration: underline;
  }
  .thumbnail {
    display: block;
    width: 56px;
    height: 56px;
    border-radius: 4px;
    object-fit: contain;
    background: var(--el-fill-color-light);
  }
  .row-meta,
  .job-key {
    display: block;
    overflow: hidden;
    color: var(--el-text-color-secondary);
    font-size: 11px;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  .full-image {
    display: block;
    max-width: 100%;
    max-height: 70vh;
    margin: auto;
    object-fit: contain;
  }
  .reason-text {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
  }
</style>
