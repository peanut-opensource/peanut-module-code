<script setup lang="ts">
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
  import { PageContent, PageHeader } from '@peanut-admin/ui-vue';
  import axios from 'axios';
  import { ElMessage } from 'element-plus';
  import { hasMenuAction } from '@/hooks/permission';
  import { useRoute } from 'vue-router';
  import { useI18n } from 'vue-i18n';

  type Mode = 'system' | 'extend' | 'tenant' | 'disabled';
  interface SystemType {
    code: string;
    name: string;
    is_disable: number;
    tenant_mode: Mode;
    mode: Mode;
    remark: string;
  }
  interface SystemEntry {
    value: string;
    name: string;
    sort: number;
    is_disable: number;
    override: null | { action: 'hide' | 'rename'; name: string | null };
  }

  const types = ref<SystemType[]>([]);
  const { t } = useI18n();
  const route = useRoute();
  const can = (action: 'mode' | 'override' | 'clear') =>
    hasMenuAction(
      `peanut.reference-codes.system-dictionary.${action}`,
      route.path,
      'peanut.reference-codes.manage'
    );
  const selected = ref('');
  const detail = ref<{ type: SystemType; items: SystemEntry[] } | null>(null);
  const loading = ref(false);
  const detailLoading = ref(false);
  const loadError = ref<'types' | 'detail' | null>(null);
  const saving = ref(false);
  const canEdit = computed(
    () => !loadError.value && detail.value?.type.mode === 'extend'
  );
  const modeOptions = computed(() => [
    { value: 'system', label: t('officialReferenceCodes.catalog.system') },
    { value: 'extend', label: t('officialReferenceCodes.catalog.extend') },
    { value: 'tenant', label: t('officialReferenceCodes.catalog.tenant') },
  ]);

  const base = '/adminapi/v1/reference-codes/dictionary-catalog';
  const url = (action: string, code: string) => `${base}/${action}/${encodeURIComponent(code)}`;
  let typeRequest = 0;
  let detailRequest = 0;
  let disposed = false;
  const loadDetail = async () => {
    detailRequest += 1;
    const request = detailRequest;
    const code = selected.value;
    detail.value = null;
    loadError.value = null;
    if (!code) {
      detailLoading.value = false;
      return;
    }
    detailLoading.value = true;
    try {
      const { data } = await axios.get<{
        type: SystemType;
        items: SystemEntry[];
      }>(url('detail', code));
      if (disposed || request !== detailRequest || selected.value !== code)
        return;
      if (data.type.code !== code) {
        loadError.value = 'detail';
        return;
      }
      detail.value = data;
    } catch {
      if (!disposed && request === detailRequest && selected.value === code)
        loadError.value = 'detail';
    } finally {
      if (!disposed && request === detailRequest) detailLoading.value = false;
    }
  };
  const loadTypes = async () => {
    typeRequest += 1;
    const request = typeRequest;
    loading.value = true;
    loadError.value = null;
    try {
      const { data } = await axios.get<SystemType[]>(`${base}/types`);
      if (disposed || request !== typeRequest) return;
      types.value = data;
      if (!types.value.some((type) => type.code === selected.value)) {
        selected.value = types.value[0]?.code ?? '';
      }
      await loadDetail();
    } catch {
      if (!disposed && request === typeRequest) loadError.value = 'types';
    } finally {
      if (!disposed && request === typeRequest) loading.value = false;
    }
  };
  const retryLoad = () =>
    loadError.value === 'types' ? loadTypes() : loadDetail();
  onBeforeUnmount(() => {
    disposed = true;
    typeRequest += 1;
    detailRequest += 1;
  });
  const setMode = async (mode: Mode) => {
    if (!can('mode') || !detail.value || saving.value || loadError.value) return;
    const code = selected.value;
    saving.value = true;
    try {
      await axios.post(url('mode', code), { mode });
      await loadTypes();
      ElMessage.success(t('officialReferenceCodes.catalog.modeSaved'));
    } finally {
      saving.value = false;
    }
  };
  const setOverride = async (
    item: SystemEntry,
    action: 'hide' | 'rename' | 'clear'
  ) => {
    if (!can(action === 'clear' ? 'clear' : 'override') || !detail.value || saving.value || loadError.value) return;
    const code = selected.value;
    saving.value = true;
    try {
      if (action === 'clear') {
        await axios.post(url('clear-override', code), { value: item.value });
      } else {
        await axios.post(url('override', code), {
          value: item.value,
          action,
          name: action === 'rename' ? item.override?.name ?? item.name : null,
        });
      }
      await loadDetail();
      ElMessage.success(t('officialReferenceCodes.catalog.overrideSaved'));
    } finally {
      saving.value = false;
    }
  };
  const draftName = (item: SystemEntry) => {
    if (!item.override || item.override.action !== 'rename') {
      item.override = { action: 'rename', name: item.name };
    }
  };
  onMounted(loadTypes);
</script>

<template>
  <PageContent class="pa-list-page">
    <PageHeader>
      <h1>{{ t('officialReferenceCodes.catalog.title') }}</h1>
      <p class="pa-page-header__description">
        {{ t('officialReferenceCodes.catalog.description') }}
      </p>
      <template #actions>
        <el-button @click="$router.push('/system/dict')">
          {{ t('officialReferenceCodes.catalog.manageCustom') }}
        </el-button>
      </template>
    </PageHeader>
    <el-card v-loading="loading" class="general-card" shadow="never">
      <el-alert
        v-if="loadError"
        type="error"
        :closable="false"
        :title="t('officialReferenceCodes.loadError')"
      >
        <el-button @click="retryLoad">{{
          t('officialReferenceCodes.action.retry')
        }}</el-button>
      </el-alert>
      <el-empty
        v-if="!types.length && !loadError && !loading"
        :description="t('officialReferenceCodes.catalog.noDefaults')"
      />
      <template v-else-if="types.length">
        <el-form label-position="top">
          <el-form-item :label="t('officialReferenceCodes.catalog.type')">
            <el-select
              v-model="selected"
              filterable
              :disabled="saving || loading"
              :loading="detailLoading"
              @change="loadDetail"
            >
              <el-option
                v-for="type in types"
                :key="type.code"
                :label="`${type.name} (${type.code})`"
                :value="type.code"
              />
            </el-select>
          </el-form-item>
          <el-form-item
            v-if="detail && !detailLoading && !loadError"
            :label="t('officialReferenceCodes.catalog.mode')"
          >
            <el-radio-group
              :model-value="detail.type.mode"
              :disabled="
                !can('mode') ||
                saving ||
                detail.type.tenant_mode === 'system' ||
                detail.type.is_disable !== 0
              "
              @change="setMode($event as Mode)"
            >
              <el-radio
                v-for="option in modeOptions"
                :key="option.value"
                :value="option.value"
                >{{ option.label }}</el-radio
              >
            </el-radio-group>
          </el-form-item>
        </el-form>
        <el-alert
          v-if="detail?.type.tenant_mode === 'system'"
          type="info"
          :closable="false"
          :title="t('officialReferenceCodes.catalog.locked')"
          style="margin-bottom: 16px"
        />
        <el-table
          v-if="detail && !detailLoading && !loadError"
          class="pa-page-table"
          :data="detail.items"
          row-key="value"
          border
        >
          <el-table-column
            prop="value"
            :label="t('officialReferenceCodes.catalog.value')"
            min-width="160"
          />
          <el-table-column
            prop="name"
            :label="t('officialReferenceCodes.catalog.platformName')"
            min-width="150"
          />
          <el-table-column
            :label="t('officialReferenceCodes.catalog.tenantName')"
            min-width="210"
          >
            <template #default="{ row }">
              <el-input
                v-if="
                  canEdit &&
                  row.is_disable === 0 &&
                  row.override?.action === 'rename'
                "
                v-model="row.override.name"
                maxlength="100"
                show-word-limit
              />
              <span v-else>{{
                row.override?.action === 'hide'
                  ? t('officialReferenceCodes.catalog.hidden')
                  : row.override?.name ||
                    t('officialReferenceCodes.catalog.inherited')
              }}</span>
            </template>
          </el-table-column>
          <el-table-column
            :label="t('officialReferenceCodes.catalog.actions')"
            width="270"
          >
            <template #default="{ row }">
              <template v-if="canEdit && row.is_disable === 0">
                <el-button
                  v-if="can('override')"
                  link
                  @click="draftName(row)"
                  >{{ t('officialReferenceCodes.catalog.rename') }}</el-button
                >
                <el-button
                  v-if="can('override') && row.override?.action === 'rename'"
                  link
                  :disabled="saving"
                  @click="setOverride(row, 'rename')"
                  >{{ t('officialReferenceCodes.catalog.save') }}</el-button
                >
                <el-button
                  v-if="can('override') && row.override?.action !== 'hide'"
                  link
                  :disabled="saving"
                  @click="setOverride(row, 'hide')"
                  >{{ t('officialReferenceCodes.catalog.hide') }}</el-button
                >
                <el-button
                  v-if="can('clear') && row.override"
                  link
                  :disabled="saving"
                  @click="setOverride(row, 'clear')"
                  >{{ t('officialReferenceCodes.catalog.restore') }}</el-button
                >
              </template>
              <span v-else>{{
                t('officialReferenceCodes.catalog.readonly')
              }}</span>
            </template>
          </el-table-column>
          <template #empty><el-empty :image-size="64" /></template>
        </el-table>
      </template>
    </el-card>
  </PageContent>
</template>
