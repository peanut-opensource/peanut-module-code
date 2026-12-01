<script setup lang="ts">
  import { PageContent, PageHeader } from '@peanut-admin/ui-vue';
  import {
    computed,
    onActivated,
    onBeforeUnmount,
    onDeactivated,
    onMounted,
    ref,
    watch,
  } from 'vue';
  import { useRoute } from 'vue-router';
  import { hasMenuAction, hasPermission } from '@/hooks/permission';
  import { registerTenantDisposer } from '@peanut-admin/vue';
  import randomUuid from '../random-uuid';
  import {
    capabilities,
    capabilityLabels,
    generate,
    getCatalog,
    pngSource,
    requestStatus,
    type Capability,
    type Catalog,
    type RequestStatus,
  } from '../api';
  import { generateText, streamText } from '../text';

  type TextMode = 'stream' | 'once' | 'task';
  const route = useRoute();
  const resultRequestKey = computed(() => {
    const key = route.query.request_key;
    return route.name === 'peanut.ai.trial' &&
      typeof key === 'string' &&
      /^[A-Za-z0-9_.:-]{1,100}$/.test(key)
      ? key
      : undefined;
  });
  const catalog = ref<Catalog>();
  const capability = ref<Capability>('text');
  const textMode = ref<TextMode>('stream');
  const directMode = ref<'stream' | 'once'>();
  const directText = ref('');
  const directComplete = ref(false);
  const directMetadata = ref<Awaited<ReturnType<typeof streamText>>>();
  const target = ref('');
  const prompt = ref('');
  const firstFrame = ref('');
  const submitting = ref(false);
  const polling = ref(false);
  const requestKey = ref('');
  const taskId = ref<number>();
  const receipt = ref<RequestStatus>();
  const notice = ref('');
  let timer: ReturnType<typeof setTimeout> | undefined;
  let request: AbortController | undefined;
  let submission: AbortController | undefined;
  let active = true;
  const canReadCatalog = computed(() =>
    hasPermission('peanut.ai.view', route.path)
  );
  const canUse = (action: 'generate-text' | 'generate-task' | 'request-status') =>
    hasMenuAction(`peanut.ai.trial.${action}`, route.path, 'peanut.ai.use');
  const canGenerate = computed(() =>
    canUse(
      capability.value === 'text' && textMode.value !== 'task'
        ? 'generate-text'
        : 'generate-task'
    )
  );
  const models = computed(() =>
    (catalog.value?.models ?? []).filter(
      (item) =>
        item.enabled &&
        item.protocols[capability.value] &&
        catalog.value?.providers.some(
          (provider) => provider.key === item.provider && provider.enabled
        ) &&
        catalog.value?.definitions.some(
          (definition) =>
            definition.key === item.definition && definition.enabled
        )
    )
  );
  const selectedModel = computed(() =>
    models.value.find((item) => `${item.provider}:${item.key}` === target.value)
  );
  const activeModel = computed(() => {
    if (selectedModel.value) return selectedModel.value;
    const saved = catalog.value?.defaults.find(
      (item) => item.key === capability.value && item.enabled
    );
    return models.value.find(
      (item) =>
        item.provider === saved?.provider && item.key === saved?.offering
    );
  });
  const missingCredentialScope = computed(() => {
    const model = activeModel.value;
    if (!model) return false;
    const credentials = (catalog.value?.credentials ?? []).filter(
      (item) =>
        item.provider === model.provider && item.enabled && item.configured
    );
    return (
      credentials.length > 0 &&
      credentials.every(
        (item) => !item.models.includes('*') && !item.models.includes(model.key)
      )
    );
  });
  const subscriptionOnly = computed(() => {
    const model = activeModel.value;
    if (!model || capability.value !== 'text') return false;
    const credentials = (catalog.value?.credentials ?? []).filter(
      (item) =>
        item.provider === model.provider &&
        item.enabled &&
        item.configured &&
        (item.models.includes('*') || item.models.includes(model.key))
    );
    return (
      credentials.length > 0 &&
      credentials.every((item) => Boolean(item.subscription_account))
    );
  });
  const needsFirstFrame = computed(
    () => activeModel.value?.protocols.video === 'dashscope_image_video'
  );
  const onceBlocked = computed(
    () => !!selectedModel.value && subscriptionOnly.value
  );
  const streamBlocked = computed(
    () => onceBlocked.value || selectedModel.value?.supports_streaming === false
  );
  const textModeBlocked = computed(
    () =>
      capability.value === 'text' &&
      ((textMode.value === 'stream' && streamBlocked.value) ||
        (textMode.value === 'once' && onceBlocked.value))
  );
  const showFirstFrame = computed(
    () =>
      capability.value === 'video' &&
      (needsFirstFrame.value || !activeModel.value)
  );
  const validPrompt = computed(
    () =>
      Boolean(prompt.value.trim()) &&
      (!needsFirstFrame.value ||
        capability.value !== 'video' ||
        firstFrame.value.trim()) &&
      (!showFirstFrame.value ||
        !firstFrame.value ||
        /^https:\/\//i.test(firstFrame.value))
  );
  const statusLabels: Record<RequestStatus['status'], string> = {
    queued: '排队中',
    running: '生成中',
    succeeded: '已完成',
    failed: '生成失败',
    unknown: '结果待核对',
  };
  const finished = computed(
    () =>
      receipt.value?.status === 'succeeded' ||
      receipt.value?.status === 'failed'
  );
  const pendingTask = computed(
    () => !!requestKey.value && !directMode.value && !finished.value
  );
  const busy = computed(() => submitting.value || polling.value);
  const result = computed(() => receipt.value?.result);
  const image = computed(() =>
    result.value?.image && result.value.mime_type === 'image/png'
      ? pngSource(result.value.image)
      : undefined
  );
  const video = computed(() =>
    result.value?.video?.startsWith('https://') ? result.value.video : undefined
  );

  watch(capability, () => {
    target.value = '';
  });

  function stopPolling() {
    clearTimeout(timer);
    request?.abort();
    request = undefined;
    polling.value = false;
  }

  async function check() {
    if (
      !canUse('request-status') ||
      !active ||
      !requestKey.value ||
      directMode.value ||
      request ||
      submitting.value
    )
      return;
    polling.value = true;
    notice.value = '';
    const current = new AbortController();
    request = current;
    try {
      const { data } = await requestStatus(requestKey.value, current.signal);
      if (current.signal.aborted) return;
      receipt.value = data;
      taskId.value = data.task_id;
      if (finished.value || (data.status === 'unknown' && !data.reconciling)) {
        polling.value = false;
      } else {
        timer = setTimeout(check, 2500);
      }
    } catch {
      if (current.signal.aborted) return;
      polling.value = false;
      notice.value = '暂时无法查询任务，请用当前请求重新查询';
    } finally {
      if (request === current) request = undefined;
    }
  }

  function clearRequest() {
    stopPolling();
    requestKey.value = '';
    taskId.value = undefined;
    receipt.value = undefined;
    notice.value = '';
    directMode.value = undefined;
    directText.value = '';
    directComplete.value = false;
    directMetadata.value = undefined;
  }

  async function run() {
    if (
      !canGenerate.value ||
      busy.value ||
      !validPrompt.value ||
      pendingTask.value ||
      textModeBlocked.value
    )
      return;
    clearRequest();
    submitting.value = true;
    requestKey.value = randomUuid();
    const current = new AbortController();
    submission = current;
    const selected = selectedModel.value;
    const payload = {
      prompt: prompt.value.trim(),
      request_key: requestKey.value,
      provider: selected?.provider,
      model: selected?.key,
    };
    try {
      if (capability.value === 'text' && textMode.value !== 'task') {
        directMode.value = textMode.value;
        const input = { ...payload, capability: 'text' } as const;
        if (directMode.value === 'stream') {
          const metadata = await streamText(input, current.signal, (delta) => {
            directText.value += delta;
          });
          if (current.signal.aborted) return;
          directMetadata.value = metadata;
        } else {
          const text = await generateText(input, current.signal);
          if (current.signal.aborted) return;
          directText.value = text;
        }
        directComplete.value = true;
        return;
      }
      const { data } = await generate(
        {
          ...payload,
          capability: capability.value,
          parameters:
            showFirstFrame.value && firstFrame.value
              ? { image_url: firstFrame.value }
              : undefined,
        },
        current.signal
      );
      if (current.signal.aborted) return;
      taskId.value = data.task_id;
    } catch (cause) {
      if (!current.signal.aborted) {
        const message =
          cause instanceof Error ? cause.message : '文字生成失败。';
        notice.value = directMode.value
          ? message
          : '未收到任务回执，请查询当前请求';
      }
      return;
    } finally {
      if (submission === current) {
        submission = undefined;
        submitting.value = false;
      }
    }
    await check();
  }

  function stopDirect() {
    if (!directMode.value || !submission) return;
    submission.abort();
    submission = undefined;
    submitting.value = false;
    notice.value = directText.value
      ? '已停止接收，已收到的文字已保留。'
      : '已停止接收。';
  }

  function reopenRequest(value: string | undefined) {
    if (!active || !value || value === requestKey.value) return;

    submission?.abort();
    submission = undefined;
    submitting.value = false;
    clearRequest();
    requestKey.value = value;
    check();
  }

  async function loadCatalog() {
    if (canReadCatalog.value && !catalog.value)
      catalog.value = (await getCatalog()).data;
  }

  watch(resultRequestKey, (value, previous) => {
    if (value) {
      reopenRequest(value);
    } else if (previous && route.name === 'peanut.ai.trial') {
      clearRequest();
      loadCatalog();
    }
  });
  onMounted(() => {
    if (resultRequestKey.value) reopenRequest(resultRequestKey.value);
    else loadCatalog();
  });
  onDeactivated(() => {
    active = false;
    stopDirect();
    stopPolling();
  });
  onActivated(() => {
    active = true;
    reopenRequest(resultRequestKey.value);
    if (
      taskId.value &&
      !finished.value &&
      (receipt.value?.status !== 'unknown' || receipt.value.reconciling)
    )
      check();
  });
  const clearTenant = () => {
    submission?.abort();
    submission = undefined;
    submitting.value = false;
    clearRequest();
    prompt.value = '';
    firstFrame.value = '';
    target.value = '';
    catalog.value = undefined;
  };
  const unregister = registerTenantDisposer(
    `peanut.ai.trial.${randomUuid()}`,
    clearTenant
  );
  onBeforeUnmount(() => {
    active = false;
    clearTenant();
    unregister();
  });
</script>

<template>
  <PageContent class="pa-page-stack">
    <PageHeader>
      <h1>{{ resultRequestKey ? 'AI 任务结果' : 'AI 试用' }}</h1>
      <template #actions>
        <el-button
          v-if="resultRequestKey"
          @click="$router.push({ name: 'peanut.ai.trial', query: {} })"
        >
          返回 AI 试用
        </el-button>
        <el-button @click="$router.push({ name: 'peanut.ai.tasks' })">
          AI 任务管理
        </el-button>
        <el-button
          v-if="!resultRequestKey && canReadCatalog"
          @click="$router.push({ name: 'peanut.ai.index' })"
          >模型与服务商</el-button
        >
      </template>
    </PageHeader>
    <el-card v-if="!resultRequestKey" class="general-card">
      <el-form class="trial-form" label-position="top" @submit.prevent="run">
        <el-form-item label="生成能力">
          <el-radio-group v-model="capability" :disabled="busy">
            <el-radio-button
              v-for="item in capabilities"
              :key="item"
              :value="item"
              >{{ capabilityLabels[item] }}</el-radio-button
            >
          </el-radio-group>
        </el-form-item>
        <el-form-item v-if="capability === 'text'" label="文字生成方式">
          <el-radio-group v-model="textMode" :disabled="busy">
            <el-radio-button value="stream" :disabled="streamBlocked"
              >流式生成</el-radio-button
            >
            <el-radio-button value="once" :disabled="onceBlocked"
              >一次性生成</el-radio-button
            >
            <el-radio-button value="task">后台任务</el-radio-button>
          </el-radio-group>
        </el-form-item>
        <el-form-item v-if="catalog" label="模型">
          <el-select
            v-model="target"
            filterable
            clearable
            placeholder="使用该能力的默认模型"
            :disabled="busy"
          >
            <el-option
              v-for="item in models"
              :key="`${item.provider}:${item.key}`"
              :value="`${item.provider}:${item.key}`"
              :label="`${item.name} · ${
                catalog.providers.find(
                  (provider) => provider.key === item.provider
                )?.name ?? item.provider
              }`"
            />
          </el-select>
          <p v-if="missingCredentialScope" class="route-hint">
            {{ activeModel?.name }}当前没有授权凭据。请选择已授权的模型，
            <router-link
              v-if="catalog.can_configure"
              :to="{ name: 'peanut.ai.index' }"
            >
              或在 AI 配置中检查凭据的模型范围
            </router-link>
            <span v-else>或请租户管理员检查此模型的凭据范围</span>。
          </p>
          <p v-else-if="subscriptionOnly" class="route-hint">
            {{
              selectedModel ? '所选模型' : '配置的默认模型'
            }}使用订阅账号，仅支持后台任务。
          </p>
          <p
            v-else-if="
              capability === 'text' && activeModel?.supports_streaming === false
            "
            class="route-hint"
          >
            {{
              selectedModel ? '所选模型' : '配置的默认模型'
            }}当前没有可用的流式接入。
          </p>
        </el-form-item>
        <el-form-item
          v-if="showFirstFrame"
          label="首帧图片地址"
          :required="needsFirstFrame"
        >
          <el-input
            v-model.trim="firstFrame"
            type="url"
            :disabled="busy"
            placeholder="https://…"
          />
        </el-form-item>
        <el-form-item label="提示词" required>
          <el-input
            v-model="prompt"
            type="textarea"
            :rows="5"
            :maxlength="capability === 'video' ? 1500 : 200000"
            :disabled="busy"
          />
        </el-form-item>
        <el-button
          type="primary"
          native-type="submit"
          :loading="submitting"
          :disabled="!canGenerate || busy || !validPrompt || pendingTask || textModeBlocked"
          >开始生成</el-button
        >
        <el-button
          v-if="directMode === 'stream' && submitting"
          @click="stopDirect"
          >停止接收</el-button
        >
      </el-form>
    </el-card>
    <el-card v-if="directMode" class="general-card" header="生成结果">
      <p role="status">{{
        submitting ? '生成中' : directComplete ? '已完成' : '未完成'
      }}</p>
      <el-alert
        v-if="notice"
        :title="notice"
        type="warning"
        :closable="false"
      />
      <p v-if="directText" class="generated-text">{{ directText }}</p>
      <p v-else-if="directComplete">生成结束，未收到可预览的文字。</p>
      <p v-if="directMetadata?.provider_key && directMetadata.model_key">
        {{ directMetadata.provider_key }} / {{ directMetadata.model_key }}
      </p>
      <p class="task-reference">请求 {{ requestKey }}</p>
    </el-card>
    <el-card v-else-if="requestKey" class="general-card" header="生成结果">
      <section aria-live="polite">
        <p>{{ receipt ? statusLabels[receipt.status] : '等待任务回执' }}</p>
        <el-progress
          v-if="receipt && (polling || receipt.status === 'succeeded')"
          :percentage="receipt.status === 'succeeded' ? 100 : 0"
          :indeterminate="polling"
          :show-text="receipt.status === 'succeeded'"
        />
        <el-alert
          v-if="notice || receipt?.error"
          :title="notice || receipt?.error"
          :type="finished ? 'error' : 'warning'"
          :closable="false"
        />
        <p v-if="result?.text" class="generated-text">{{ result.text }}</p>
        <img
          v-if="image"
          :src="image"
          class="generated-media"
          alt="生成的图片"
        />
        <video
          v-if="video"
          :src="video"
          class="generated-media"
          aria-label="生成的视频"
          controls
          playsinline
          preload="metadata"
        />
        <p
          v-if="
            finished &&
            receipt?.status === 'succeeded' &&
            !result?.text &&
            !image &&
            !video
          "
          >任务已完成，当前没有可预览的内容。</p
        >
        <el-button
          v-if="!finished && canUse('request-status')"
          :loading="polling"
          :disabled="submitting"
          @click="check"
          >查询任务</el-button
        >
        <el-button
          v-if="!resultRequestKey && !busy && !finished"
          @click="clearRequest"
          >清除当前试用记录</el-button
        >
      </section>
    </el-card>
    <el-card
      v-if="requestKey && !directMode"
      class="general-card"
      header="请求详情"
    >
      <p v-if="receipt?.provider_key && receipt.model_key">
        {{ receipt.provider_key }} / {{ receipt.model_key }}
      </p>
      <p class="task-reference">
        <span v-if="taskId">任务 {{ taskId }} · </span>请求 {{ requestKey }}
      </p>
      <p v-if="receipt?.job_key" class="task-reference">
        后台作业 {{ receipt.job_key }}
      </p>
      <section v-if="receipt" aria-label="原始提示词">
        <h2>原始提示词</h2>
        <p v-if="receipt.original_prompt === undefined">原始提示词已不可用。</p>
        <p v-else class="generated-text">{{ receipt.original_prompt }}</p>
      </section>
    </el-card>
  </PageContent>
</template>

<style scoped>
  .trial-form,
  .generated-media {
    max-width: min(100%, 720px);
  }
  .generated-text {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
  }
  .generated-media {
    display: block;
  }
  .task-reference {
    color: var(--el-text-color-secondary);
    overflow-wrap: anywhere;
  }
  .route-hint {
    width: 100%;
    margin: 4px 0 0;
    color: var(--el-text-color-secondary);
  }
</style>
