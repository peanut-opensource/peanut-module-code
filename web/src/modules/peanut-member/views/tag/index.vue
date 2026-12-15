<template>
  <PageContent class="pa-list-page">
    <PageHeader>
      <h1>{{ $t('menu.member.tag') }}</h1>
      <p class="pa-page-header__description">
        {{ $t('memberTag.page.description') }}
      </p>
      <template #actions>
        <el-button v-if="canAdd" type="primary" :icon="Plus" @click="handleAdd">
          {{ $t('memberTag.operation.add') }}
        </el-button>
      </template>
    </PageHeader>
    <el-card class="general-card">
      <CrudPage
        v-bind="pageBindings"
        :fields="fields"
        :filters="[{ key: 'name', label: t('memberTag.field.name') }]"
        :actions="actions"
        :action-label="t('memberTag.columns.operations')"
        column-storage-key="peanut-member-tag"
        row-key="id"
        border
      />
    </el-card>

    <el-dialog
      v-model="modalVisible"
      :title="
        mode === 'edit'
          ? $t('memberTag.modal.editTitle')
          : $t('memberTag.modal.addTitle')
      "
      :close-on-click-modal="false"
    >
      <el-form ref="formRef" :model="form" :rules="rules" label-position="top">
        <CrudFields :fields="formFields" :model="form" />
      </el-form>
      <template #footer>
        <el-button @click="modalVisible = false">
          {{ $t('userSetting.cancel') }}
        </el-button>
        <el-button
          type="primary"
          :loading="submitLoading"
          @click="handleSubmit"
        >
          {{ $t('userSetting.save') }}
        </el-button>
      </template>
    </el-dialog>
  </PageContent>
</template>

<script lang="ts" setup>
  import { computed } from 'vue';
  import { PageContent, PageHeader } from '@peanut-admin/ui-vue';
  import { useI18n } from 'vue-i18n';
  import { useRoute } from 'vue-router';
  import { Plus } from '@element-plus/icons-vue';
  import { ElMessage } from 'element-plus';
  import { hasPermission } from '@/hooks/permission';
  import CrudFields from '@/components/crud/CrudFields.vue';
  import CrudPage from '@/components/crud/CrudPage.vue';
  import useCrudModal from '@/hooks/useCrudModal';
  import useCrudTable from '@/hooks/useCrudTable';
  import {
    getMemberTagList,
    addMemberTag,
    editMemberTag,
    deleteMemberTag,
    type MemberTagRecord,
    type MemberTagForm,
  } from '@/modules/peanut-member/api';

  const { t } = useI18n();
  const route = useRoute();
  const canAdd = computed(() =>
    hasPermission('peanut.member.tag.add', route.path)
  );
  const canEdit = computed(() =>
    hasPermission('peanut.member.tag.edit', route.path)
  );
  const canDelete = computed(() =>
    hasPermission('peanut.member.tag.delete', route.path)
  );

  const fields = computed(() => [
    { key: 'name', label: t('memberTag.columns.name') },
    { key: 'remark', label: t('memberTag.columns.remark') },
  ]);

  const formFields = computed(() =>
    fields.value.map(({ key }) => ({
      key,
      label: t('memberTag.field.' + key),
      placeholder: t('memberTag.field.' + key + '.placeholder'),
    }))
  );

  const {
    pageBindings,
    deleting,
    deleteError,
    fetchList,
    handleDelete: remove,
  } = useCrudTable<MemberTagRecord, { name: string }>({
    initialFilters: { name: '' },
    initialPageSize: 10,
    load: async ({ filters, page, pageSize, signal }) => {
      const { data } = await getMemberTagList(signal);
      const rows = data.filter((row) => row.name.includes(filters.name.trim()));
      const current = Math.min(
        page,
        Math.max(1, Math.ceil(rows.length / pageSize))
      );
      return {
        items: rows.slice((current - 1) * pageSize, current * pageSize),
        total: rows.length,
        page: current,
        pageSize,
      };
    },
    deleteRecord: (record, signal) => deleteMemberTag(record.id, signal),
    errorMessage: (error) =>
      error instanceof Error ? error.message : String(error),
  });
  fetchList();

  const {
    create: handleAdd,
    edit: handleEdit,
    submit: handleSubmit,
    visible: modalVisible,
    form,
    formRef,
    mode,
    submitLoading,
  } = useCrudModal<MemberTagForm, MemberTagRecord>({
    canOpen: (intent) => {
      if (intent === 'view') return false;
      return intent === 'create' ? canAdd.value : canEdit.value;
    },
    createForm: () => ({ name: '', remark: '' }),
    editForm: ({ id, name, remark }) => ({ id, name, remark }),
    save: (values, intent, signal) =>
      intent === 'edit'
        ? editMemberTag(values, signal)
        : addMemberTag(values, signal),
    onSaved: async () => {
      ElMessage.success(t('memberTag.tip.success'));
      await fetchList();
    },
  });

  const rules = {
    name: [{ required: true, message: t('memberTag.field.name.required') }],
  };

  const handleDelete = async (record: MemberTagRecord) => {
    if (!canDelete.value) return;
    if (await remove(record)) {
      ElMessage.success(t('memberTag.tip.success'));
    } else if (deleteError.value) {
      ElMessage.error(deleteError.value);
    }
  };
  const actions = computed(() => [
    {
      key: 'edit',
      label: t('memberTag.operation.edit'),
      visible: canEdit.value,
      run: handleEdit,
    },
    {
      key: 'delete',
      label: t('memberTag.operation.delete'),
      visible: canDelete.value,
      disabled: deleting.value,
      confirm: t('memberTag.delete.confirm'),
      run: handleDelete,
    },
  ]);
</script>

<script lang="ts">
  export default { name: 'MemberTag' };
</script>
