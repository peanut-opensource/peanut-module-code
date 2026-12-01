<template>
  <PageContent class="pa-list-page">
    <PageHeader>
      <h1>{{ $t('menu.article.cate') }}</h1>
      <p class="pa-page-header__description">
        {{ $t('articleCate.page.description') }}
      </p>
      <template #actions>
        <el-button
          v-permission="['peanut.article.category.add']"
          type="primary"
          :icon="Plus"
          @click="openAdd"
        >
          {{ $t('articleCate.button.add') }}
        </el-button>
      </template>
    </PageHeader>
    <el-card class="general-card">
      <el-alert type="warning" :closable="false" style="margin-bottom: 16px">
        {{ $t('articleCate.alert') }}
      </el-alert>
      <el-alert
        v-if="categoryList.error.value"
        type="error"
        :closable="false"
        :title="categoryList.error.value"
        style="margin-bottom: 16px"
      />
      <el-alert
        v-if="formAction.error.value && !modalVisible"
        type="error"
        :closable="false"
        :title="formAction.error.value"
        style="margin-bottom: 16px"
      />
      <CrudPage
        :loading="categoryList.loading.value"
        :data="tableRows"
        :pagination="categoryList.pagination"
        :fields="tableFields"
        column-storage-key="peanut.article.category.columns"
        row-key="id"
        border
        pagination-layout="total, prev, pager, next"
        @page-change="categoryList.fetchList"
      >
        <template v-if="canRecycleList" #toolbar>
          <TableActionsMenu :label="$t('articleCate.tableActions')" placement="bottom">
            <el-dropdown-item @click="recycleVisible = true">
              {{ $t('articleCate.recycle.title') }}
            </el-dropdown-item>
          </TableActionsMenu>
        </template>
        <template #columns>
          <el-table-column
            :label="$t('articleCate.columns.isShow')"
            width="100"
          >
            <template #default="{ row }">
              <el-switch
                v-permission="['peanut.article.category.update-status']"
                :model-value="row.is_show === 1"
                @change="(value: boolean) => onStatusChange(row, value)"
              />
            </template>
          </el-table-column>
          <el-table-column
            :prop="articleCategoryResource.columns[2].key"
            :label="$t(articleCategoryResource.columns[2].labelKey)"
            :width="articleCategoryResource.columns[2].width"
          />
          <el-table-column
            :label="$t('articleCate.columns.operations')"
            width="200"
            fixed="right"
          >
            <template #default="{ row }">
              <el-space>
                <el-button
                  v-if="canDetail"
                  link
                  type="primary"
                  size="small"
                  @click="openDetail(row)"
                >
                  详情
                </el-button>
                <el-button
                  v-if="canEdit"
                  link
                  type="primary"
                  size="small"
                  @click="openEdit(row)"
                >
                  {{ $t('articleCate.button.edit') }}
                </el-button>
                <el-popconfirm
                  :title="$t('articleCate.confirm.delete')"
                  @confirm="onDelete(row)"
                >
                  <template #reference>
                    <el-button
                      v-permission="['peanut.article.category.delete']"
                      link
                      type="danger"
                      size="small"
                    >
                      {{ $t('articleCate.button.delete') }}
                    </el-button>
                  </template>
                </el-popconfirm>
              </el-space>
            </template>
          </el-table-column>
        </template>
      </CrudPage>

      <CrudRecycleDrawer
        v-model="recycleVisible"
        :can-list="canRecycleList"
        :can-restore="canRestore"
        :can-purge="canPurge"
        :list="loadRecycled"
        :restore="restoreCategory"
        :purge="purgeCategory"
        @restored="categoryList.fetchList()"
        @purged="categoryList.fetchList()"
      >
        <template #columns>
          <el-table-column prop="id" label="ID" width="80" />
          <el-table-column
            prop="name"
            :label="$t('articleCate.columns.name')"
          />
          <el-table-column prop="delete_time" label="删除时间" />
        </template>
      </CrudRecycleDrawer>

      <CrudDetailDrawer v-model="detailVisible" title="分类详情">
        <el-descriptions v-if="detailRecord" :column="1" border>
          <el-descriptions-item label="ID">{{
            detailRecord.id
          }}</el-descriptions-item>
          <el-descriptions-item :label="$t('articleCate.form.name')">{{
            detailRecord.name
          }}</el-descriptions-item>
          <el-descriptions-item :label="$t('articleCate.form.sort')">{{
            detailRecord.sort
          }}</el-descriptions-item>
          <el-descriptions-item :label="$t('articleCate.form.isShow')">{{
            detailRecord.is_show === 1 ? '是' : '否'
          }}</el-descriptions-item>
        </el-descriptions>
      </CrudDetailDrawer>

      <el-dialog
        v-model="modalVisible"
        :title="
          form.id ? $t('articleCate.modal.edit') : $t('articleCate.modal.add')
        "
        width="min(520px, calc(100vw - 32px))"
      >
        <el-alert
          v-if="submitError"
          type="error"
          :closable="false"
          :title="submitError"
          style="margin-bottom: 16px"
        />
        <el-form ref="formRef" :model="form" :rules="rules" label-width="auto">
          <el-form-item prop="name" :label="$t('articleCate.form.name')">
            <el-input
              v-model="form.name"
              :placeholder="$t('articleCate.form.name.placeholder')"
              :maxlength="90"
              show-word-limit
            />
          </el-form-item>
          <el-form-item prop="sort" :label="$t('articleCate.form.sort')">
            <div>
              <el-input-number
                v-model="form.sort"
                :min="0"
                :max="9999"
                style="width: 160px"
              />
              <div class="form-tip">
                {{ $t('articleCate.form.sort.tip') }}
              </div>
            </div>
          </el-form-item>
          <el-form-item prop="is_show" :label="$t('articleCate.form.isShow')">
            <el-switch
              v-model="form.is_show"
              :active-value="1"
              :inactive-value="0"
            />
          </el-form-item>
        </el-form>
        <template #footer>
          <el-button @click="modalVisible = false">取消</el-button>
          <el-button type="primary" :loading="submitLoading" @click="onSubmit"
            >确定</el-button
          >
        </template>
      </el-dialog>
    </el-card>
  </PageContent>
</template>

<script lang="ts" setup>
  import { computed, onScopeDispose, reactive, ref } from 'vue';
  import { useI18n } from 'vue-i18n';
  import { useRoute } from 'vue-router';
  import { ElMessage, type FormRules } from 'element-plus';
  import { Plus } from '@element-plus/icons-vue';
  import { PageContent, PageHeader } from '@peanut-admin/ui-vue';
  import { getTabKey } from '@peanut-admin/ui-vue/tabs';
  import { registerTenantDisposer, useAsyncAction } from '@peanut-admin/vue';
  import TableActionsMenu from '@/components/crud/TableActionsMenu.vue';
  import CrudDetailDrawer from '@/components/crud/CrudDetailDrawer.vue';
  import CrudRecycleDrawer from '@/components/crud/CrudRecycleDrawer.vue';
  import CrudPage from '@/components/crud/CrudPage.vue';
  import { hasPermission } from '@/hooks/permission';
  import useCrudModal from '@/hooks/useCrudModal';
  import useCrudTab from '@/hooks/useCrudTab';
  import useCrudTable from '@/hooks/useCrudTable';
  import {
    articleCategoryResource,
    type ArticleCategoryFilters,
  } from '@/modules/peanut-article/category-resource';
  import {
    getRecycledArticleCategories,
    restoreArticleCategory,
    purgeArticleCategory,
    type ArticleCateRecord,
  } from '@/modules/peanut-article/api';

  const { t } = useI18n();
  const route = useRoute();
  const canDetail = computed(() =>
    hasPermission('peanut.article.category.detail', route.path)
  );
  const canRecycleList = computed(() =>
    hasPermission('peanut.article.category.recycle.list', route.path)
  );
  const canRestore = computed(() =>
    hasPermission('peanut.article.category.restore', route.path)
  );
  const canPurge = computed(() =>
    hasPermission('peanut.article.category.force-delete', route.path)
  );
  const recycleVisible = ref(false);
  const loadRecycled = async (
    page: number,
    pageSize: number,
    signal: AbortSignal
  ) => {
    const { data } = await getRecycledArticleCategories(page, pageSize, signal);
    return { items: data.lists, total: data.count };
  };
  const restoreCategory = async (
    record: ArticleCateRecord,
    signal: AbortSignal
  ) => {
    const { data } = await restoreArticleCategory(record.id, signal);
    if (data.failed.length) throw new Error(data.failed[0].message);
  };
  const purgeCategory = async (
    record: ArticleCateRecord,
    signal: AbortSignal
  ) => {
    const { data } = await purgeArticleCategory(record.id, signal);
    if (data.failed.length) throw new Error(data.failed[0].message);
  };
  const canEdit = computed(
    () =>
      hasPermission('peanut.article.category.edit', route.path) &&
      hasPermission('peanut.article.category.detail', route.path)
  );
  const errorMessage = () => t('articleCate.error.request');
  const categoryList = useCrudTable<ArticleCateRecord, ArticleCategoryFilters>({
    initialFilters: {},
    initialPageSize: 25,
    load: articleCategoryResource.list,
    errorMessage,
  });
  const tableFields = computed(() =>
    articleCategoryResource.columns.slice(0, 2).map((column) => ({
      key: column.key,
      label: t(column.labelKey),
      width: column.width,
    }))
  );
  const tableRows = computed(() => reactive([...categoryList.data.value]));
  categoryList.fetchList();

  const formAction = useAsyncAction(errorMessage);
  const currentTab = useCrudTab(formAction.cancel);
  const detailVisible = ref(false);
  const detailRecord = ref<ArticleCateRecord>();
  const generateForm = () => ({ id: 0, name: '', sort: 0, is_show: 1 });
  const modal = useCrudModal<
    ReturnType<typeof generateForm>,
    ArticleCateRecord
  >({
    canOpen: (mode) => {
      if (mode === 'edit') return canEdit.value;
      return (
        mode === 'create' &&
        hasPermission('peanut.article.category.add', route.path)
      );
    },
    createForm: generateForm,
    editForm: (record) => ({
      id: record.id,
      name: record.name,
      sort: record.sort,
      is_show: record.is_show,
    }),
    save: (record, mode, signal) =>
      mode === 'edit'
        ? articleCategoryResource.update(record, signal)
        : articleCategoryResource.create(
            { name: record.name, sort: record.sort, is_show: record.is_show },
            signal
          ),
    errorMessage,
    onSaved: async () => {
      ElMessage.success(t('articleCate.message.success'));
      await categoryList.fetchList();
    },
  });
  const {
    visible: modalVisible,
    form,
    formRef,
    submitError,
    submitLoading,
  } = modal;
  const canRun = () =>
    currentTab.value && !formAction.loading.value && !submitLoading.value;

  const rules: FormRules = {
    name: [
      { required: true, message: t('articleCate.form.name.required') },
      {
        min: 1,
        max: 90,
        message: t('articleCate.form.name.length'),
      },
    ],
    sort: [
      {
        validator: (
          _rule: unknown,
          value: number,
          callback: (error?: Error) => void
        ) => {
          if (value == null || Number(value) < 0) {
            callback(new Error(t('articleCate.form.sort.min')));
            return;
          }
          callback();
        },
      },
    ],
  };

  const openAdd = () => canRun() && modal.create();

  const openDetail = async (record: ArticleCateRecord) => {
    if (!canRun() || !canDetail.value) return;
    const result = await formAction.run(({ signal }) =>
      articleCategoryResource.detail(record.id, signal)
    );
    if (result.status !== 'completed' || !currentTab.value) return;
    detailRecord.value = result.data;
    detailVisible.value = true;
  };

  const openEdit = async (record: ArticleCateRecord) => {
    if (!canRun() || !canEdit.value) return;
    const result = await formAction.run(({ signal }) =>
      articleCategoryResource.detail(record.id, signal)
    );
    if (result.status === 'completed' && currentTab.value)
      await modal.edit(result.data);
  };

  const onSubmit = () => canRun() && modal.submit();

  const onDelete = async (record: ArticleCateRecord) => {
    if (!canRun()) return;
    const result = await formAction.run(({ signal }) =>
      articleCategoryResource.remove(record.id, signal)
    );
    if (result.status !== 'completed' || !currentTab.value) return;
    ElMessage.success(t('articleCate.message.success'));
    await categoryList.fetchList();
  };

  const onStatusChange = async (record: ArticleCateRecord, val: unknown) => {
    if (!canRun()) return;
    const previousStatus = record.is_show;
    const nextStatus = val ? 1 : 0;
    const result = await formAction.run(({ signal }) =>
      articleCategoryResource.updateStatus(record.id, nextStatus, signal)
    );
    if (!currentTab.value) return;
    if (result.status !== 'completed') {
      record.is_show = previousStatus;
      return;
    }
    record.is_show = nextStatus;
    ElMessage.success(t('articleCate.message.success'));
  };

  const unregisterTenantDisposer = registerTenantDisposer(
    `peanut.article.category.page:${getTabKey(route)}`,
    () => {
      categoryList.clear();
      formAction.cancel();
      detailVisible.value = false;
      detailRecord.value = undefined;
      recycleVisible.value = false;
      modalVisible.value = false;
      form.value = generateForm();
    }
  );
  onScopeDispose(unregisterTenantDisposer);
</script>

<script lang="ts">
  export default {
    name: 'ArticleCate',
  };
</script>

<style scoped lang="less">
  .container {
    padding: 0 20px 20px 20px;
  }

  .form-tip {
    margin-top: 4px;
    color: var(--el-text-color-secondary);
    font-size: 12px;
    line-height: 20px;
  }
</style>
