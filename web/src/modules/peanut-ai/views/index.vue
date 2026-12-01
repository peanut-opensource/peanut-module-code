<script setup lang="ts">
  import { PageContent, PageHeader } from '@peanut-admin/ui-vue';
  import { ElMessage } from 'element-plus';
  import { computed, onBeforeUnmount, ref, watch } from 'vue';
  import { useRoute, useRouter } from 'vue-router';
  import usePermission, { hasPermission } from '@/hooks/permission';
  import { registerTenantDisposer } from '@peanut-admin/vue';
  import { useAppStore, useUserStore } from '@/store';
  import randomUuid from '../random-uuid';
  import {
    SUBSCRIPTION_MODULE,
    SUBSCRIPTION_ROUTE,
    subscriptionAddon,
  } from '../subscriptions';
  import {
    capabilities,
    capabilityLabels,
    getCatalog,
    saveConfig,
    type AiModel,
    type Capability,
    type Catalog,
    type Definition,
    type Entry,
  } from '../api';
  import ProviderDetail from './ProviderDetail.vue';
  import DefinitionEditor from './DefinitionEditor.vue';

  const route = useRoute();
  const router = useRouter();
  const app = useAppStore();
  const addonStatus = ref<{ installed: boolean; enabled: boolean }>();
  const addonPending = ref(false);
  const addonFailed = ref(false);
  const addonAvailable = computed(
    () =>
      Boolean(subscriptionAddon) &&
      app.enabledTenantModules.includes(SUBSCRIPTION_MODULE)
  );
  const canManageAddon = computed(
    () =>
      addonAvailable.value &&
      hasPermission('peanut.ai-sub2api.manage', route.path)
  );
  const onboardProvider = ref('');
  const catalog = ref<Catalog>();
  const loading = ref(false);
  const loadFailed = ref(false);
  const saving = ref(false);
  const tab = ref('providers');
  const editor = ref<{ definition?: Definition }>();
  const search = ref('');
  const providerKey = computed(() =>
    typeof route.query.provider === 'string' ? route.query.provider : ''
  );
  const provider = computed(() =>
    catalog.value?.providers.find((item) => item.key === providerKey.value)
  );
  const user = useUserStore();
  const { accessRouter } = usePermission();
  const canUse = computed(() => {
    if (user.authorization_source !== 'direct')
      return hasPermission('peanut.ai.use', route.path);
    const name = 'peanut.ai.trial';
    if (!router.hasRoute(name)) return false;
    return accessRouter({ ...router.resolve({ name }), name });
  });
  function authorName(key: string) {
    return (
      catalog.value?.authors.find((author) => author.key === key)?.name ?? key
    );
  }
  const definitions = computed(() => {
    const query = search.value.trim().toLowerCase();
    return (catalog.value?.definitions ?? []).filter((definition) =>
      [definition.name, definition.key, authorName(definition.author)].some(
        (value) => value.toLowerCase().includes(query)
      )
    );
  });
  const modelValue = (model: AiModel) => `${model.provider}:${model.key}`;

  async function load() {
    if (loading.value) return;
    loading.value = true;
    loadFailed.value = false;
    try {
      catalog.value = (await getCatalog()).data;
    } catch {
      loadFailed.value = true;
    } finally {
      loading.value = false;
    }
  }

  function showProvider(key?: string) {
    return router.push({
      query: { ...route.query, provider: key || undefined },
    });
  }

  async function showCreatedProvider(key: string) {
    onboardProvider.value = key;
    await load();
    await showProvider(key);
  }

  function modelsFor(capability: Capability) {
    return (catalog.value?.models ?? []).filter(
      (model) =>
        model.enabled &&
        model.protocols[capability] &&
        catalog.value?.providers.some(
          (item) => item.key === model.provider && item.enabled
        ) &&
        catalog.value?.definitions.some(
          (item) => item.key === model.definition && item.enabled
        )
    );
  }

  function currentDefault(capability: Capability) {
    const record = catalog.value?.defaults.find(
      (item) => item.key === capability
    );
    return record?.enabled ? `${record.provider}:${record.offering}` : '';
  }

  async function setDefault(capability: Capability, selected: string) {
    const previous = catalog.value?.defaults.find(
      (item) => item.key === capability
    );
    const model = modelsFor(capability).find(
      (item) => modelValue(item) === selected
    );
    if (selected ? !model : !previous) return;
    const targetProvider = model?.provider ?? previous?.provider;
    const offering = model?.key ?? previous?.offering;
    if (!targetProvider || !offering) return;
    saving.value = true;
    try {
      await saveConfig({
        kind: 'default',
        key: capability,
        name: capabilityLabels[capability],
        provider: targetProvider,
        offering,
        enabled: Boolean(model),
      });
      await load();
      ElMessage.success('默认模型已更新');
    } finally {
      saving.value = false;
    }
  }

  async function saveDefinition(definition: Definition, author?: Entry) {
    saving.value = true;
    try {
      if (author) await saveConfig({ kind: 'author', ...author });
      await saveConfig({ kind: 'definition', ...definition });
      editor.value = undefined;
      ElMessage.success('目录模型已保存');
    } finally {
      saving.value = false;
      await load();
    }
  }

  async function loadAddon() {
    if (!subscriptionAddon || !canManageAddon.value || addonPending.value)
      return;
    addonPending.value = true;
    addonFailed.value = false;
    try {
      addonStatus.value = await subscriptionAddon.status();
    } catch {
      addonFailed.value = true;
    } finally {
      addonPending.value = false;
    }
  }

  async function toggleAddon() {
    if (
      !subscriptionAddon ||
      !canManageAddon.value ||
      !addonStatus.value?.installed ||
      addonPending.value
    )
      return;
    const enabled = !addonStatus.value.enabled;
    addonPending.value = true;
    try {
      addonStatus.value = await subscriptionAddon.setEnabled(enabled);
      await load();
      ElMessage.success(enabled ? '订阅扩展已启用' : '订阅扩展已停用');
    } finally {
      addonPending.value = false;
    }
  }

  function refresh() {
    load();
    loadAddon();
  }

  watch(
    () => route.name,
    (name) => {
      if (name === 'peanut.ai.index') refresh();
    },
    { immediate: true }
  );

  watch(canManageAddon, (allowed) => {
    if (allowed) loadAddon();
    else addonStatus.value = undefined;
  });
  const unregister = registerTenantDisposer(
    `peanut.ai.catalog.${randomUuid()}`,
    () => {
      catalog.value = undefined;
      editor.value = undefined;
      addonStatus.value = undefined;
      onboardProvider.value = '';
      search.value = '';
      tab.value = 'providers';
    }
  );
  onBeforeUnmount(unregister);
</script>

<template>
  <ProviderDetail
    v-if="catalog && providerKey && (provider || providerKey === '__new')"
    :key="providerKey"
    :catalog="catalog"
    :provider="provider"
    :onboarding="Boolean(provider && onboardProvider === provider.key)"
    :can-manage-subscriptions="canManageAddon"
    :subscription-available="
      addonAvailable || Boolean(catalog.subscription_accounts?.length)
    "
    @onboarding-opened="onboardProvider = ''"
    @back="showProvider()"
    @saved="load"
    @created="showCreatedProvider"
  />
  <PageContent v-else class="pa-page-stack">
    <PageHeader>
      <h1>Peanut AI</h1>
      <template #actions>
        <el-button :loading="loading || addonPending" @click="refresh"
          >刷新</el-button
        >
        <el-button
          v-if="canUse"
          type="primary"
          @click="router.push({ name: 'peanut.ai.trial' })"
        >
          试用模型
        </el-button>
      </template>
    </PageHeader>
    <el-alert
      v-if="loadFailed"
      title="模型目录加载失败，可刷新重试"
      type="error"
      :closable="false"
    />
    <el-alert
      v-if="catalog && providerKey"
      title="找不到该服务商"
      type="warning"
      :closable="false"
    />
    <el-card v-if="catalog" v-loading="loading" class="general-card">
      <el-tabs v-model="tab">
        <el-tab-pane label="服务商" name="providers">
          <div v-if="catalog.can_configure" class="table-actions">
            <el-button type="primary" @click="showProvider('__new')"
              >添加服务商</el-button
            >
          </div>
          <el-table
            :data="catalog.providers"
            row-key="key"
            empty-text="尚未添加服务商"
          >
            <el-table-column label="服务商" prop="name" min-width="150">
              <template #default="{ row }">
                <el-button link type="primary" @click="showProvider(row.key)">
                  {{ row.name }}
                </el-button>
              </template>
            </el-table-column>
            <el-table-column
              prop="origin"
              label="服务地址"
              min-width="220"
              show-overflow-tooltip
            >
              <template #default="{ row }">{{
                row.origin || '订阅接入'
              }}</template>
            </el-table-column>
            <el-table-column label="已启用接入" width="112">
              <template #default="{ row }">
                {{
                  catalog.models.filter(
                    (model) => model.provider === row.key && model.enabled
                  ).length
                }}
              </template>
            </el-table-column>
            <el-table-column label="状态" width="96">
              <template #default="{ row }">
                <el-tag :type="row.enabled ? 'success' : 'info'">{{
                  row.enabled ? '已启用' : '已停用'
                }}</el-tag>
              </template>
            </el-table-column>
          </el-table>
        </el-tab-pane>
        <el-tab-pane label="模型目录" name="catalog">
          <div class="table-actions">
            <el-input
              v-model="search"
              aria-label="搜索模型目录"
              placeholder="搜索模型、标识或厂商"
              clearable
            />
            <el-button
              v-if="catalog.can_configure"
              type="primary"
              @click="editor = {}"
              >添加目录模型</el-button
            >
          </div>
          <el-table
            :data="definitions"
            row-key="key"
            empty-text="没有符合条件的目录模型"
          >
            <el-table-column prop="name" label="模型" min-width="150" />
            <el-table-column
              prop="key"
              label="标识"
              min-width="140"
              show-overflow-tooltip
            />
            <el-table-column label="模型厂商" min-width="140">
              <template #default="{ row }">{{
                authorName(row.author)
              }}</template>
            </el-table-column>
            <el-table-column label="能力" min-width="180">
              <template #default="{ row }">
                {{
                  (row.capabilities as Capability[])
                    .map((item) => capabilityLabels[item])
                    .join('、')
                }}
              </template>
            </el-table-column>
            <el-table-column label="状态" width="96">
              <template #default="{ row }">{{
                row.enabled ? '已启用' : '已停用'
              }}</template>
            </el-table-column>
            <el-table-column
              v-if="catalog.can_configure"
              label="操作"
              width="80"
            >
              <template #default="{ row }">
                <el-button
                  link
                  type="primary"
                  @click="editor = { definition: row }"
                  >编辑</el-button
                >
              </template>
            </el-table-column>
          </el-table>
        </el-tab-pane>
        <el-tab-pane label="能力默认模型" name="defaults">
          <el-form class="default-form" label-position="top">
            <el-form-item
              v-for="capability in capabilities"
              :key="capability"
              :label="capabilityLabels[capability]"
            >
              <el-select
                :model-value="currentDefault(capability)"
                :disabled="!catalog.can_configure || saving"
                placeholder="未设置默认模型"
                clearable
                filterable
                @change="setDefault(capability, $event || '')"
              >
                <el-option
                  v-if="
                    currentDefault(capability) &&
                    !modelsFor(capability).some(
                      (item) => modelValue(item) === currentDefault(capability)
                    )
                  "
                  :label="`${currentDefault(capability)}（当前不可用）`"
                  :value="currentDefault(capability)"
                  disabled
                />
                <el-option
                  v-for="model in modelsFor(capability)"
                  :key="modelValue(model)"
                  :label="`${model.name} · ${
                    catalog.providers.find(
                      (item) => item.key === model.provider
                    )?.name ?? model.provider
                  }`"
                  :value="modelValue(model)"
                />
              </el-select>
            </el-form-item>
          </el-form>
        </el-tab-pane>
        <el-tab-pane label="订阅扩展" name="subscription">
          <el-descriptions :column="1">
            <el-descriptions-item label="扩展"
              >Sub2API · ChatGPT 订阅</el-descriptions-item
            >
            <el-descriptions-item label="状态">
              <el-tag v-if="!subscriptionAddon" type="info">未安装</el-tag>
              <el-tag v-else-if="!addonAvailable" type="info"
                >当前租户不可用</el-tag
              >
              <el-tag v-else-if="addonFailed" type="warning"
                >状态读取失败</el-tag
              >
              <el-tag
                v-else-if="addonStatus"
                :type="addonStatus.enabled ? 'success' : 'info'"
              >
                {{
                  !addonStatus.installed
                    ? '未安装'
                    : addonStatus.enabled
                    ? '已启用'
                    : '已停用'
                }}
              </el-tag>
              <span v-else>{{
                addonPending ? '读取中' : '需要扩展管理权限'
              }}</span>
            </el-descriptions-item>
          </el-descriptions>
          <div
            v-if="canManageAddon && addonStatus?.installed"
            class="table-actions"
          >
            <el-button
              type="primary"
              :loading="addonPending"
              :disabled="addonFailed"
              @click="toggleAddon"
            >
              {{ addonStatus.enabled ? '停用扩展' : '启用扩展' }}
            </el-button>
            <el-button
              :disabled="addonPending"
              @click="router.push({ name: SUBSCRIPTION_ROUTE })"
              >管理订阅账号</el-button
            >
          </div>
        </el-tab-pane>
      </el-tabs>
    </el-card>
    <DefinitionEditor
      v-if="editor && catalog"
      :authors="catalog.authors"
      :definitions="catalog.definitions"
      :definition="editor.definition"
      :saving="saving"
      @close="editor = undefined"
      @save="saveDefinition"
    />
  </PageContent>
</template>

<style scoped>
  .table-actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--pa-shell-gap, 12px);
    margin-bottom: 12px;
  }
  .table-actions .el-input,
  .default-form {
    max-width: 420px;
  }
  .default-form .el-select {
    width: 100%;
  }
</style>
