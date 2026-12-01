<template>
  <PageContent class="pa-list-page">
    <PageHeader>
      <h1>{{ $t('menu.notice.template') }}</h1>
      <p class="pa-page-header__description">
        {{ $t('noticeScene.page.description') }}
      </p>
    </PageHeader>
    <el-card class="general-card" shadow="never">
      <el-alert
        v-if="listError || detailError"
        :title="
          t(listError ? 'noticeScene.error.load' : 'noticeScene.error.detail')
        "
        type="error"
        :closable="false"
        show-icon
      />
      <TableResultsToolbar>
        <template #actions>
          <el-button
            :loading="loading"
            :disabled="openingId !== null || saving"
            @click="fetchData"
          >
            {{ t('noticeScene.operation.refresh') }}
          </el-button>
        </template>
      </TableResultsToolbar>
      <el-table
        v-loading="loading"
        class="pa-page-table"
        :data="tableData"
        row-key="id"
        border
      >
        <el-table-column
          :label="$t('noticeScene.columns.name')"
          prop="name"
          width="180"
        />
        <el-table-column
          :label="$t('noticeScene.columns.description')"
          prop="description"
        />
        <el-table-column
          :label="$t('noticeScene.columns.recipient')"
          prop="recipient"
          width="100"
        />
        <el-table-column
          :label="$t('noticeScene.columns.sms')"
          prop="sms_status"
          width="100"
        >
          <template #default="{ row }">
            <el-tag :type="row.sms_status === 1 ? 'success' : 'danger'">
              {{
                row.sms_status === 1
                  ? $t('noticeScene.status.enabled')
                  : $t('noticeScene.status.disabled')
              }}
            </el-tag>
          </template>
        </el-table-column>
        <el-table-column
          :label="$t('noticeScene.columns.content')"
          prop="sms_content"
          show-overflow-tooltip
        />
        <el-table-column
          :label="$t('noticeScene.columns.operations')"
          align="center"
          width="100"
          fixed="right"
        >
          <template #default="{ row }">
            <el-button
              v-permission="[
                'peanut.notification.scene.detail',
                'peanut.notification.scene.save',
              ]"
              link
              type="primary"
              size="small"
              :loading="openingId === row.id"
              :disabled="loading || openingId !== null || saving"
              @click="openSettings(row)"
            >
              {{ $t('noticeScene.operation.settings') }}
            </el-button>
          </template>
        </el-table-column>
        <template #empty><el-empty :image-size="64" /></template>
      </el-table>
    </el-card>

    <el-dialog
      v-model="modalVisible"
      :title="currentScene?.name || $t('noticeScene.operation.settings')"
      width="620px"
      :close-on-click-modal="!saving"
      :close-on-press-escape="!saving"
      :show-close="!saving"
      @closed="closeModal"
    >
      <el-alert
        v-if="saveError"
        :title="t('noticeScene.error.save')"
        type="error"
        :closable="false"
        show-icon
      />
      <el-form
        ref="formRef"
        :model="form"
        label-position="top"
        :disabled="saving"
      >
        <el-form-item :label="$t('noticeScene.field.variables')">
          <el-space wrap>
            <el-tag v-for="item in currentScene?.variables || []" :key="item">
              {{ '$' + '{' + item + '}' }}
            </el-tag>
          </el-space>
        </el-form-item>
        <el-form-item
          prop="sms_template_id"
          :label="$t('noticeScene.field.templateId')"
          :rules="[{ max: 100 }]"
        >
          <el-input v-model="form.sms_template_id" clearable />
        </el-form-item>
        <el-form-item
          prop="sms_content"
          :label="$t('noticeScene.field.content')"
          :rules="[{ max: 500 }]"
        >
          <el-input
            v-model="form.sms_content"
            type="textarea"
            :autosize="{ minRows: 4, maxRows: 8 }"
          />
          <div class="form-tip">
            {{ $t('noticeScene.field.contentTip') + '{code}' }}
          </div>
        </el-form-item>
        <el-form-item :label="$t('noticeScene.field.enabled')">
          <el-switch
            v-model="form.sms_status"
            :active-value="1"
            :inactive-value="0"
          />
        </el-form-item>
      </el-form>
      <template #footer>
        <el-button :disabled="saving" @click="closeModal">{{
          t('noticeScene.operation.cancel')
        }}</el-button>
        <el-button type="primary" :loading="saving" @click="saveSettings">{{
          t('noticeScene.operation.save')
        }}</el-button>
      </template>
    </el-dialog>
  </PageContent>
</template>

<script lang="ts" setup>
  import TableResultsToolbar from '@/components/crud/TableResultsToolbar.vue';
  import { onMounted, reactive, ref } from 'vue';
  import { PageContent, PageHeader } from '@peanut-admin/ui-vue';
  import { ElMessage, type FormInstance } from 'element-plus';
  import { useI18n } from 'vue-i18n';
  import {
    getNoticeSceneDetail,
    getNoticeSceneList,
    saveNoticeScene,
    type NoticeSceneRecord,
  } from '@/modules/peanut-notification/api';

  const { t } = useI18n();
  const loading = ref(false);
  const saving = ref(false);
  const openingId = ref<number | null>(null);
  const listError = ref(false);
  const detailError = ref(false);
  const saveError = ref(false);
  const tableData = ref<NoticeSceneRecord[]>([]);
  const modalVisible = ref(false);
  const currentScene = ref<NoticeSceneRecord>();
  const formRef = ref<FormInstance>();
  const form = reactive({
    id: 0,
    sms_template_id: '',
    sms_content: '',
    sms_status: 0,
  });

  const fetchData = async () => {
    if (loading.value) return;
    loading.value = true;
    listError.value = false;
    detailError.value = false;
    try {
      const { data } = await getNoticeSceneList();
      tableData.value = data.list;
    } catch {
      listError.value = true;
    } finally {
      loading.value = false;
    }
  };

  const openSettings = async (record: NoticeSceneRecord) => {
    if (openingId.value !== null || saving.value) return;
    openingId.value = record.id;
    detailError.value = false;
    saveError.value = false;
    try {
      const { data } = await getNoticeSceneDetail(record.id);
      currentScene.value = data;
      Object.assign(form, {
        id: data.id,
        sms_template_id: data.sms_template_id || '',
        sms_content: data.sms_content || '',
        sms_status: data.sms_status,
      });
      modalVisible.value = true;
    } catch {
      detailError.value = true;
    } finally {
      openingId.value = null;
    }
  };

  const closeModal = () => {
    if (saving.value) return;
    modalVisible.value = false;
    currentScene.value = undefined;
    saveError.value = false;
    formRef.value?.clearValidate();
  };

  const saveSettings = async () => {
    if (saving.value) return;
    saving.value = true;
    saveError.value = false;
    try {
      const valid = await formRef.value?.validate().catch(() => false);
      if (!valid) return;
      await saveNoticeScene({ ...form });
      ElMessage.success(t('noticeScene.tip.success'));
      modalVisible.value = false;
    } catch {
      saveError.value = true;
      return;
    } finally {
      saving.value = false;
    }
    await fetchData();
  };

  onMounted(fetchData);
</script>

<style scoped lang="less">
  .form-tip {
    margin-top: 4px;
    color: var(--el-text-color-secondary);
    font-size: 12px;
  }
</style>
