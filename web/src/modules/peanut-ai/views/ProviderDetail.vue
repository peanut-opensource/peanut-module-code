<script setup lang="ts">
  import { PageContent, PageHeader } from '@peanut-admin/ui-vue';
  import { ElMessage } from 'element-plus';
  import { computed, onMounted, reactive, ref, watch } from 'vue';
  import {
    capabilities,
    capabilityLabels,
    discoverModels,
    saveConfig,
    type AiModel,
    type Capability,
    type Catalog,
    type Credential,
    type Definition,
    type Entry,
    type Provider,
    type RemoteModel,
  } from '../api';
  import { SUBSCRIPTION_ROUTE } from '../subscriptions';
  import DefinitionEditor from './DefinitionEditor.vue';

  const props = defineProps<{
    catalog: Catalog;
    provider?: Provider;
    onboarding: boolean;
    canManageSubscriptions: boolean;
    subscriptionAvailable: boolean;
  }>();
  const emit = defineEmits<{
    back: [];
    saved: [];
    created: [key: string];
    onboardingOpened: [];
  }>();
  const validKey = /^[a-z][a-z0-9_-]{0,63}$/;
  const protocolLabels: Record<string, string> = {
    openai_text: 'OpenAI Chat Completions',
    openai_responses: 'OpenAI Responses',
    anthropic_messages: 'Anthropic Messages',
    openai_image: 'OpenAI Images',
    dashscope_video: 'DashScope 文生视频',
    dashscope_image_video: 'DashScope 图生视频',
  };
  const protocols: Record<Capability, string[]> = {
    text: ['openai_text', 'openai_responses', 'anthropic_messages'],
    image: ['openai_image'],
    video: ['dashscope_video', 'dashscope_image_video'],
  };
  const saving = ref(false);
  const editingProvider = ref(!props.provider);
  const providerSource = ref(
    props.provider && !props.provider.origin ? 'subscription' : 'key'
  );
  const providerForm = reactive<Provider>({
    key: '',
    name: '',
    origin: '',
    api_prefix: '/v1',
    priority: 0,
    enabled: true,
    ...props.provider,
  });
  const baseUrl = ref(
    props.provider?.origin
      ? props.provider.origin + props.provider.api_prefix
      : ''
  );
  const firstKey = ref('');
  const firstAccount = ref('');
  const address = computed(() => {
    try {
      const url = new URL(baseUrl.value);
      if (
        url.protocol !== 'https:' ||
        url.username ||
        url.password ||
        url.search ||
        url.hash
      )
        return undefined;
      return {
        origin: url.origin,
        api_prefix: url.pathname.replace(/\/+$/, ''),
      };
    } catch {
      return undefined;
    }
  });
  const credentials = computed(() =>
    props.catalog.credentials.filter(
      (item) => item.provider === props.provider?.key
    )
  );
  const models = computed(() =>
    props.catalog.models.filter((item) => item.provider === props.provider?.key)
  );
  function credentialReady(item: Credential) {
    return (
      item.configured &&
      (!item.subscription_account ||
        props.catalog.subscription_accounts?.some(
          (account) => account.key === item.subscription_account
        ))
    );
  }
  const availableCredentials = computed(() =>
    credentials.value.filter((item) => item.enabled && credentialReady(item))
  );
  const credentialEditor = ref<{
    original?: Credential;
    form: Omit<Credential, 'configured'>;
    secret: string;
    source: 'key' | 'subscription';
  }>();
  const modelEditor = ref<{ original?: AiModel; form: AiModel }>();
  const newDefinition = ref(false);
  const definition = computed(() =>
    props.catalog.definitions.find(
      (item) => item.key === modelEditor.value?.form.definition
    )
  );
  const modelCapabilities = computed(
    () =>
      definition.value?.capabilities.filter(
        (item) => props.provider?.origin || item === 'text'
      ) ?? []
  );
  const discoveryCredential = ref('');
  const discovering = ref(false);
  const remoteModels = ref<RemoteModel[]>();
  const providerValid = computed(
    () =>
      validKey.test(providerForm.key) &&
      providerForm.name &&
      (providerSource.value === 'subscription'
        ? props.provider || firstAccount.value
        : address.value && (props.provider || firstKey.value.trim())) &&
      (props.provider ||
        !props.catalog.providers.some((item) => item.key === providerForm.key))
  );
  const credentialValid = computed(() => {
    const editor = credentialEditor.value;
    return (
      editor &&
      validKey.test(editor.form.key) &&
      editor.form.name &&
      (editor.original ||
        !credentials.value.some((item) => item.key === editor.form.key)) &&
      (editor.source === 'subscription'
        ? editor.form.subscription_account &&
          (!editor.form.enabled ||
            props.catalog.subscription_accounts?.some(
              (account) => account.key === editor.form.subscription_account
            ))
        : editor.secret || editor.original?.configured)
    );
  });
  const modelValid = computed(() => {
    const editor = modelEditor.value;
    return (
      editor &&
      validKey.test(editor.form.key) &&
      editor.form.name &&
      (editor.original ||
        !models.value.some((item) => item.key === editor.form.key)) &&
      editor.form.remote_model &&
      editor.form.definition &&
      modelCapabilities.value.some((item) => editor.form.protocols[item])
    );
  });
  watch(
    availableCredentials,
    (rows) => {
      if (!rows.some((item) => item.key === discoveryCredential.value)) {
        discoveryCredential.value = rows[0]?.key ?? '';
      }
    },
    { immediate: true }
  );

  async function saveProvider() {
    if (!providerValid.value || saving.value) return;
    saving.value = true;
    try {
      const provider =
        providerSource.value === 'subscription'
          ? { ...providerForm, origin: '', api_prefix: '' }
          : { ...providerForm, ...address.value };
      let firstCredential:
        | { subscription_account: string }
        | { secret: string }
        | undefined;
      if (!props.provider) {
        firstCredential =
          providerSource.value === 'subscription'
            ? { subscription_account: firstAccount.value }
            : { secret: firstKey.value.trim() };
      }
      await saveConfig({
        kind: 'provider',
        ...provider,
        first_credential: firstCredential,
      });
      firstKey.value = '';
      firstAccount.value = '';
      editingProvider.value = false;
      if (props.provider) emit('saved');
      else emit('created', providerForm.key);
      ElMessage.success('服务商已保存');
    } finally {
      saving.value = false;
    }
  }

  function editProvider() {
    Object.assign(providerForm, props.provider);
    baseUrl.value = providerForm.origin
      ? providerForm.origin + providerForm.api_prefix
      : '';
    editingProvider.value = true;
  }

  function openCredential(original?: Credential) {
    credentialEditor.value = {
      original,
      form: {
        provider: props.provider?.key ?? '',
        key: original?.key ?? '',
        name: original?.name ?? '',
        enabled: original?.enabled ?? true,
        subscription_account: original?.subscription_account,
        models: [...(original?.models ?? ['*'])],
      },
      secret: '',
      source:
        original?.subscription_account || !props.provider?.origin
          ? 'subscription'
          : 'key',
    };
  }

  onMounted(() => {
    if (props.onboarding && props.catalog.can_configure) {
      openCredential();
      emit('onboardingOpened');
    }
  });

  async function saveCredential() {
    const editor = credentialEditor.value;
    if (!editor || !credentialValid.value || saving.value) return;
    saving.value = true;
    try {
      await saveConfig({
        kind: 'credential',
        ...editor.form,
        subscription_account:
          editor.source === 'subscription'
            ? editor.form.subscription_account
            : undefined,
        secret:
          editor.source === 'key' ? editor.secret || undefined : undefined,
      });
      credentialEditor.value = undefined;
      emit('saved');
      ElMessage.success('凭据已保存');
    } finally {
      saving.value = false;
    }
  }

  function openModel(original?: AiModel, remote?: RemoteModel) {
    const matched = props.catalog.definitions.find(
      (item) => item.key === remote?.id
    );
    const remoteKey = (remote?.id ?? '')
      .toLowerCase()
      .replace(/[^a-z0-9_-]+/g, '-')
      .slice(0, 64);
    modelEditor.value = {
      original,
      form: {
        key:
          validKey.test(remoteKey) &&
          !models.value.some((item) => item.key === remoteKey)
            ? remoteKey
            : '',
        name: matched?.name ?? remote?.id ?? '',
        remote_model: remote?.id ?? '',
        enabled: true,
        provider: props.provider?.key ?? '',
        definition: matched?.key ?? '',
        priority: 0,
        input_limit_chars: 4000,
        max_output_tokens: 1024,
        ...original,
        protocols: { ...original?.protocols },
      },
    };
  }

  function selectDefinition(key: string) {
    const form = modelEditor.value?.form;
    if (!form) return;
    form.definition = key;
    const selected = props.catalog.definitions.find((item) => item.key === key);
    capabilities.forEach((item) => {
      if (!selected?.capabilities.includes(item)) delete form.protocols[item];
    });
  }

  async function saveDefinition(item: Definition, author?: Entry) {
    saving.value = true;
    try {
      if (author) await saveConfig({ kind: 'author', ...author });
      await saveConfig({ kind: 'definition', ...item });
      if (modelEditor.value) {
        modelEditor.value.form.definition = item.key;
        modelEditor.value.form.protocols = {};
      }
      newDefinition.value = false;
      ElMessage.success('目录模型已保存');
    } finally {
      saving.value = false;
      emit('saved');
    }
  }

  async function saveModel() {
    const editor = modelEditor.value;
    if (!editor || !modelValid.value || saving.value) return;
    saving.value = true;
    try {
      const form = { ...editor.form, protocols: { ...editor.form.protocols } };
      capabilities.forEach((item) => {
        if (!form.protocols[item]) delete form.protocols[item];
      });
      await saveConfig({ kind: 'model', ...form });
      modelEditor.value = undefined;
      emit('saved');
      ElMessage.success('模型接入已保存');
    } finally {
      saving.value = false;
    }
  }

  async function toggleModel(model: AiModel) {
    saving.value = true;
    try {
      await saveConfig({ kind: 'model', ...model, enabled: !model.enabled });
      emit('saved');
    } finally {
      saving.value = false;
    }
  }

  async function discover() {
    if (!props.provider || !discoveryCredential.value || discovering.value)
      return;
    discovering.value = true;
    remoteModels.value = undefined;
    try {
      const { data } = await discoverModels(
        props.provider.key,
        discoveryCredential.value
      );
      remoteModels.value = data.items;
    } finally {
      discovering.value = false;
    }
  }
</script>

<template>
  <PageContent class="pa-page-stack">
    <PageHeader>
      <h1>{{ provider?.name ?? '添加服务商' }}</h1>
      <template #actions>
        <el-button :disabled="saving" @click="emit('back')"
          >返回服务商</el-button
        >
        <el-button
          v-if="provider && catalog.can_configure && !editingProvider"
          @click="editProvider"
          >编辑服务商</el-button
        >
      </template>
    </PageHeader>

    <el-card
      v-if="editingProvider && catalog.can_configure"
      class="general-card"
      header="服务商设置"
    >
      <el-form
        class="provider-form"
        label-position="top"
        :disabled="saving"
        @submit.prevent="saveProvider"
      >
        <el-form-item v-if="!provider" label="接入方式">
          <el-radio-group v-model="providerSource">
            <el-radio-button value="key">API Key</el-radio-button>
            <el-radio-button
              value="subscription"
              :disabled="!subscriptionAvailable"
              >订阅账号</el-radio-button
            >
          </el-radio-group>
        </el-form-item>
        <div class="pa-page-form-grid">
          <el-form-item label="服务商名称" required
            ><el-input v-model.trim="providerForm.name" maxlength="120"
          /></el-form-item>
          <el-form-item label="识别编码" required>
            <el-input
              v-model.trim="providerForm.key"
              maxlength="64"
              :disabled="Boolean(provider)"
              placeholder="例如 openai"
            />
            <span class="pa-page-form-help"
              >用于程序指定服务商，保存后固定。</span
            >
          </el-form-item>
          <el-form-item
            v-if="providerSource === 'key'"
            label="Base URL"
            required
          >
            <el-input
              v-model.trim="baseUrl"
              maxlength="335"
              placeholder="https://api.example.com/v1"
            />
            <span class="pa-page-form-help"
              >填写上游 API
              基础地址，包含其要求的路径前缀。系统统一处理末尾斜杠。</span
            >
          </el-form-item>
          <el-form-item
            v-if="!provider && providerSource === 'key'"
            label="API Key"
            required
          >
            <el-input
              v-model.trim="firstKey"
              type="password"
              autocomplete="off"
              show-password
              maxlength="8192"
            />
          </el-form-item>
          <el-form-item
            v-if="!provider && providerSource === 'subscription'"
            label="已授权账号"
            required
          >
            <el-select v-model="firstAccount" placeholder="选择已授权账号">
              <el-option
                v-for="account in catalog.subscription_accounts"
                :key="account.key"
                :label="account.name"
                :value="account.key"
              />
            </el-select>
          </el-form-item>
          <el-form-item label="优先级"
            ><el-input-number
              v-model="providerForm.priority"
              :min="0"
              :max="10000"
          /></el-form-item>
          <el-form-item label="启用服务商"
            ><el-switch v-model="providerForm.enabled"
          /></el-form-item>
        </div>
        <el-button v-if="provider" @click="editingProvider = false"
          >取消</el-button
        >
        <el-button
          type="primary"
          native-type="submit"
          :loading="saving"
          :disabled="!providerValid"
        >
          {{ provider ? '保存服务商' : '保存并配置模型' }}
        </el-button>
      </el-form>
    </el-card>
    <el-card v-else-if="provider" class="general-card">
      <el-descriptions :column="1">
        <el-descriptions-item label="服务地址">{{
          provider.origin ? provider.origin + provider.api_prefix : '订阅接入'
        }}</el-descriptions-item>
        <el-descriptions-item label="标识">{{
          provider.key
        }}</el-descriptions-item>
        <el-descriptions-item label="状态">
          <el-tag :type="provider.enabled ? 'success' : 'info'">{{
            provider.enabled ? '已启用' : '已停用'
          }}</el-tag>
        </el-descriptions-item>
      </el-descriptions>
    </el-card>
    <el-alert
      v-else
      title="没有添加服务商的权限"
      type="warning"
      :closable="false"
    />

    <template v-if="provider">
      <el-card class="general-card">
        <template #header>
          <div class="section-heading">
            <h2>接入凭据</h2>
            <el-button
              v-if="catalog.can_configure"
              type="primary"
              @click="openCredential()"
              >添加凭据</el-button
            >
          </div>
        </template>
        <el-table
          :data="credentials"
          row-key="key"
          empty-text="添加 API Key 或选择已授权的订阅账号"
        >
          <el-table-column prop="name" label="名称" min-width="140" />
          <el-table-column label="来源" min-width="140">
            <template #default="{ row }">{{
              row.subscription_account ? '订阅账号' : 'API Key'
            }}</template>
          </el-table-column>
          <el-table-column label="状态" width="112">
            <template #default="{ row }">{{
              row.enabled
                ? credentialReady(row)
                  ? '可用'
                  : '待配置或授权'
                : '已停用'
            }}</template>
          </el-table-column>
          <el-table-column v-if="catalog.can_configure" label="操作" width="80">
            <template #default="{ row }"
              ><el-button link type="primary" @click="openCredential(row)"
                >编辑</el-button
              ></template
            >
          </el-table-column>
        </el-table>
      </el-card>

      <el-card class="general-card">
        <template #header>
          <div class="section-heading">
            <h2>模型接入</h2>
            <el-button v-if="catalog.can_configure" @click="openModel()"
              >手工添加模型</el-button
            >
          </div>
        </template>
        <el-form
          v-if="catalog.can_configure"
          class="discovery-form"
          label-position="top"
          @submit.prevent="discover"
        >
          <el-form-item label="发现模型使用的凭据">
            <el-select
              v-model="discoveryCredential"
              :disabled="discovering"
              placeholder="请选择已启用凭据"
            >
              <el-option
                v-for="entry in availableCredentials"
                :key="entry.key"
                :label="entry.name"
                :value="entry.key"
              />
            </el-select>
          </el-form-item>
          <el-form-item>
            <el-button
              type="primary"
              native-type="submit"
              :loading="discovering"
              :disabled="!provider.enabled || !discoveryCredential"
              >发现模型</el-button
            >
          </el-form-item>
        </el-form>
        <el-table
          v-if="remoteModels"
          :data="remoteModels"
          class="discovery-results"
          max-height="280"
          row-key="id"
          empty-text="服务商未返回模型，可手工添加"
        >
          <el-table-column
            prop="id"
            label="发现的模型"
            min-width="190"
            show-overflow-tooltip
          />
          <el-table-column prop="owner" label="模型所有者" min-width="125" />
          <el-table-column label="操作" width="100">
            <template #default="{ row }">
              <el-button
                link
                type="primary"
                :disabled="models.some((item) => item.remote_model === row.id)"
                @click="openModel(undefined, row)"
              >
                {{
                  models.some((item) => item.remote_model === row.id)
                    ? '已添加'
                    : '添加'
                }}
              </el-button>
            </template>
          </el-table-column>
        </el-table>
        <el-table :data="models" row-key="key" empty-text="尚未登记模型接入">
          <el-table-column prop="name" label="接入模型" min-width="150" />
          <el-table-column
            prop="remote_model"
            label="服务商模型 ID"
            min-width="180"
            show-overflow-tooltip
          />
          <el-table-column label="能力" min-width="150">
            <template #default="{ row }">{{
              capabilities
                .filter((item) => row.protocols[item])
                .map((item) => capabilityLabels[item])
                .join('、')
            }}</template>
          </el-table-column>
          <el-table-column label="状态" width="96">
            <template #default="{ row }">{{
              row.enabled ? '已启用' : '已停用'
            }}</template>
          </el-table-column>
          <el-table-column
            v-if="catalog.can_configure"
            label="操作"
            width="120"
          >
            <template #default="{ row }">
              <el-button
                link
                type="primary"
                :disabled="saving"
                @click="openModel(row)"
                >编辑</el-button
              >
              <el-button
                link
                :type="row.enabled ? 'warning' : 'success'"
                :disabled="saving"
                @click="toggleModel(row)"
                >{{ row.enabled ? '停用' : '启用' }}</el-button
              >
            </template>
          </el-table-column>
        </el-table>
      </el-card>
    </template>

    <el-dialog
      v-if="credentialEditor"
      :model-value="true"
      :title="credentialEditor.original ? '编辑凭据' : '添加凭据'"
      width="min(560px, calc(100vw - 24px))"
      class="pa-page-form-dialog"
      :show-close="!saving"
      :close-on-click-modal="false"
      :close-on-press-escape="!saving"
      @update:model-value="!$event && (credentialEditor = undefined)"
    >
      <el-form
        label-position="top"
        :disabled="saving"
        @submit.prevent="saveCredential"
      >
        <el-form-item label="名称" required
          ><el-input v-model.trim="credentialEditor.form.name" maxlength="120"
        /></el-form-item>
        <el-form-item label="标识" required
          ><el-input
            v-model.trim="credentialEditor.form.key"
            maxlength="64"
            :disabled="Boolean(credentialEditor.original)"
        /></el-form-item>
        <el-form-item label="凭据来源">
          <el-radio-group
            v-model="credentialEditor.source"
            :disabled="Boolean(credentialEditor.original)"
          >
            <el-radio-button value="key" :disabled="!provider?.origin"
              >API Key</el-radio-button
            >
            <el-radio-button
              value="subscription"
              :disabled="
                !catalog.subscription_accounts?.length &&
                credentialEditor.source !== 'subscription'
              "
              >已授权订阅账号</el-radio-button
            >
          </el-radio-group>
        </el-form-item>
        <el-form-item
          v-if="
            canManageSubscriptions &&
            !catalog.subscription_accounts?.length &&
            !credentialEditor.original
          "
        >
          <el-button
            link
            type="primary"
            @click="$router.push({ name: SUBSCRIPTION_ROUTE })"
          >
            管理订阅账号
          </el-button>
        </el-form-item>
        <el-form-item
          v-if="credentialEditor.source === 'key'"
          label="API Key"
          :required="!credentialEditor.original?.configured"
        >
          <el-input
            v-model.trim="credentialEditor.secret"
            type="password"
            autocomplete="new-password"
            :placeholder="
              credentialEditor.original?.configured
                ? '已配置，留空保留现有密钥'
                : ''
            "
          />
        </el-form-item>
        <el-form-item v-else label="订阅账号" required>
          <el-select
            v-model="credentialEditor.form.subscription_account"
            :disabled="Boolean(credentialEditor.original)"
            filterable
          >
            <el-option
              v-if="
                credentialEditor.original?.subscription_account &&
                !catalog.subscription_accounts?.some(
                  (item) =>
                    item.key ===
                    credentialEditor?.original?.subscription_account
                )
              "
              :label="credentialEditor.original.subscription_account"
              :value="credentialEditor.original.subscription_account"
            />
            <el-option
              v-for="account in catalog.subscription_accounts"
              :key="account.key"
              :label="account.name"
              :value="account.key"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="可用模型范围">
          <el-select
            v-model="credentialEditor.form.models"
            multiple
            placeholder="未授权任何模型"
            @change="
              credentialEditor.form.models = $event.includes('*')
                ? $event[$event.length - 1] === '*'
                  ? ['*']
                  : $event.filter((key: string) => key !== '*')
                : $event
            "
          >
            <el-option label="此服务商的全部模型" value="*" />
            <el-option
              v-for="item in models"
              :key="item.key"
              :label="item.name"
              :value="item.key"
            />
          </el-select>
        </el-form-item>
        <el-form-item label="启用凭据"
          ><el-switch v-model="credentialEditor.form.enabled"
        /></el-form-item>
      </el-form>
      <template #footer>
        <el-button :disabled="saving" @click="credentialEditor = undefined"
          >取消</el-button
        >
        <el-button
          type="primary"
          :loading="saving"
          :disabled="!credentialValid"
          @click="saveCredential"
          >保存</el-button
        >
      </template>
    </el-dialog>

    <el-dialog
      v-if="modelEditor"
      :model-value="true"
      :title="modelEditor.original ? '编辑模型接入' : '添加模型接入'"
      width="min(640px, calc(100vw - 24px))"
      class="pa-page-form-dialog"
      :show-close="!saving"
      :close-on-click-modal="false"
      :close-on-press-escape="!saving"
      @update:model-value="!$event && (modelEditor = undefined)"
    >
      <el-form
        label-position="top"
        :disabled="saving"
        @submit.prevent="saveModel"
      >
        <el-form-item label="目录模型" required>
          <div class="select-with-action">
            <el-select
              :model-value="modelEditor.form.definition"
              filterable
              @change="selectDefinition"
            >
              <el-option
                v-for="item in catalog.definitions"
                :key="item.key"
                :label="item.name"
                :value="item.key"
                :disabled="!item.enabled"
              />
            </el-select>
            <el-button @click="newDefinition = true">新建目录模型</el-button>
          </div>
          <span v-if="!provider?.origin" class="pa-page-form-help"
            >订阅接入支持文字生成。</span
          >
        </el-form-item>
        <div class="pa-page-form-grid">
          <el-form-item label="接入名称" required
            ><el-input v-model.trim="modelEditor.form.name" maxlength="120"
          /></el-form-item>
          <el-form-item label="接入标识" required
            ><el-input
              v-model.trim="modelEditor.form.key"
              maxlength="64"
              :disabled="Boolean(modelEditor.original)"
          /></el-form-item>
          <el-form-item label="服务商模型 ID" required
            ><el-input
              v-model.trim="modelEditor.form.remote_model"
              maxlength="200"
          /></el-form-item>
          <el-form-item label="启用模型"
            ><el-switch v-model="modelEditor.form.enabled"
          /></el-form-item>
          <el-form-item
            v-for="item in modelCapabilities"
            :key="item"
            :label="capabilityLabels[item] + '协议'"
          >
            <el-select
              v-model="modelEditor.form.protocols[item]"
              clearable
              placeholder="不接入此能力"
            >
              <el-option
                v-for="protocol in protocols[item]"
                :key="protocol"
                :label="protocolLabels[protocol]"
                :value="protocol"
              />
            </el-select>
          </el-form-item>
          <el-form-item label="输入字符上限"
            ><el-input-number
              v-model="modelEditor.form.input_limit_chars"
              :min="1"
              :max="200000"
          /></el-form-item>
          <el-form-item label="最大输出 Token"
            ><el-input-number
              v-model="modelEditor.form.max_output_tokens"
              :min="1"
              :max="128000"
          /></el-form-item>
          <el-form-item label="优先级"
            ><el-input-number
              v-model="modelEditor.form.priority"
              :min="0"
              :max="10000"
          /></el-form-item>
        </div>
      </el-form>
      <template #footer>
        <el-button :disabled="saving" @click="modelEditor = undefined"
          >取消</el-button
        >
        <el-button
          type="primary"
          :loading="saving"
          :disabled="!modelValid"
          @click="saveModel"
          >保存</el-button
        >
      </template>
    </el-dialog>

    <DefinitionEditor
      v-if="newDefinition"
      :authors="catalog.authors"
      :definitions="catalog.definitions"
      :saving="saving"
      @close="newDefinition = false"
      @save="saveDefinition"
    />
  </PageContent>
</template>

<style scoped>
  .section-heading,
  .select-with-action,
  .discovery-form {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--pa-shell-gap, 12px);
  }
  .section-heading {
    justify-content: space-between;
  }
  .section-heading h2 {
    margin: 0;
    font-size: 16px;
  }
  .provider-form {
    max-width: 760px;
  }
  .select-with-action .el-select,
  .discovery-form .el-select {
    min-width: 200px;
  }
  .discovery-form {
    align-items: end;
  }
  .discovery-results {
    margin-bottom: 16px;
  }
</style>
