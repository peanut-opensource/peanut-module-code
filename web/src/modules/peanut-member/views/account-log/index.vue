<template>
  <PageContent class="pa-list-page">
    <PageHeader>
      <h1>{{ $t('menu.finance.accountLog') }}</h1>
      <p class="pa-page-header__description">
        {{ $t('accountLog.page.description') }}
      </p>
    </PageHeader>
    <el-card class="general-card">
      <el-alert type="warning" :closable="false" style="margin-bottom: 16px">
        {{ $t('accountLog.alert') }}
      </el-alert>
      <CrudPage
        v-bind="pageBindings"
        :filters="filters"
        :fields="fields"
        :page-sizes="[15, 30, 50, 100]"
        column-storage-key="peanut-member-balance-log"
        border
      >
        <template #cell-nickname="{ row }">
          <el-space>
            <el-avatar :size="40" :src="row.avatar">{{
              row.nickname?.slice(0, 1)
            }}</el-avatar>
            <span>{{ row.nickname || '-' }}</span>
          </el-space>
        </template>
        <template #cell-change_amount="{ row }">
          <span :class="{ 'amount-expense': row.action === 2 }">{{
            row.change_amount
          }}</span>
        </template>
      </CrudPage>
    </el-card>
  </PageContent>
</template>

<script lang="ts" setup>
  import { computed, ref } from 'vue';
  import { useI18n } from 'vue-i18n';
  import { PageContent, PageHeader } from '@peanut-admin/ui-vue';
  import CrudPage from '@/components/crud/CrudPage.vue';
  import type { CrudControl } from '@/components/crud/CrudFields.vue';
  import useCrudTable from '@/hooks/useCrudTable';
  import {
    getAccountLogList,
    getUmChangeType,
    type AccountLogRecord,
  } from '@/modules/peanut-member/api';

  defineOptions({ name: 'FinanceAccountLog' });
  const { t } = useI18n();
  const changeTypes = ref<Array<{ label: string; value: string }>>([]);
  const filters = computed<CrudControl[]>(() => [
    {
      key: 'user_info',
      label: t('accountLog.form.userInfo'),
      placeholder: t('accountLog.form.userInfo.placeholder'),
    },
    {
      key: 'change_type',
      label: t('accountLog.form.changeType'),
      kind: 'select',
      options: changeTypes.value,
      placeholder: t('accountLog.form.changeType.placeholder'),
    },
    {
      key: 'timeRange',
      label: t('accountLog.form.time'),
      kind: 'datetimerange',
    },
  ]);
  const fields = computed(() => [
    { key: 'account', label: t('accountLog.columns.account'), width: 125 },
    { key: 'nickname', label: t('accountLog.columns.nickname'), width: 145 },
    { key: 'mobile', label: t('accountLog.columns.mobile'), width: 125 },
    {
      key: 'change_amount',
      label: t('accountLog.columns.changeAmount'),
      width: 104,
    },
    {
      key: 'left_amount',
      label: t('accountLog.columns.leftAmount'),
      width: 104,
    },
    {
      key: 'change_type_desc',
      label: t('accountLog.columns.changeType'),
      width: 140,
    },
    { key: 'source_sn', label: t('accountLog.columns.sourceSn'), width: 155 },
    {
      key: 'create_time',
      label: t('accountLog.columns.createTime'),
      width: 165,
    },
  ]);
  const initialFilters = {
    user_info: '',
    change_type: '',
    timeRange: [] as string[],
  };
  const { pageBindings, fetchList } = useCrudTable<
    AccountLogRecord,
    typeof initialFilters
  >({
    initialFilters,
    initialPageSize: 15,
    load: async ({ filters: query, page, pageSize, signal }) => {
      if (!changeTypes.value.length) {
        const types = await getUmChangeType(signal);
        if (!signal.aborted) {
          changeTypes.value = Object.entries(types.data).map(([value, label]) => ({
            label,
            value,
          }));
        }
      }
      const { data } = await getAccountLogList(
        {
          user_info: query.user_info || undefined,
          change_type: query.change_type || undefined,
          start_time: query.timeRange?.[0],
          end_time: query.timeRange?.[1],
          page_no: page,
          page_size: pageSize,
        },
        signal
      );
      return {
        items: data.lists,
        total: data.count,
        page: data.pageNo,
        pageSize: data.pageSize,
      };
    },
    errorMessage: (error) =>
      error instanceof Error ? error.message : String(error),
  });
  fetchList();
</script>

<style scoped lang="less">
  .amount-expense {
    color: var(--el-color-danger);
  }
</style>
