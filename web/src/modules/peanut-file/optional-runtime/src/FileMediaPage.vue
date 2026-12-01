<script setup lang="ts">
  import { PageContent, PageHeader } from '@peanut-admin/ui-vue';
  import { computed, onBeforeUnmount, ref, watch } from 'vue';
  import { hasApiAccess } from '@/hooks/permission';
  import { useUserStore } from '@/store';
  import { getSessionSnapshot, isLogin } from '@/utils/auth';
  import FileAssetSelector from './FileAssetSelector.vue';
  import {
    createFileAssetRuntime,
    FILE_ASSET_READ_PERMISSION,
  } from './runtime';

  const user = useUserStore();
  const sessionGeneration = ref(getSessionSnapshot().generation);
  const unsubscribe = user.$subscribe(
    () => {
      sessionGeneration.value = getSessionSnapshot().generation;
    },
    { flush: 'sync' }
  );
  const contextKey = computed(() =>
    JSON.stringify([
      sessionGeneration.value,
      user.accountId,
      user.tenantName,
      user.role,
      user.authorization_source,
      user.permissions,
      user.api_access,
    ])
  );
  const runtime = createFileAssetRuntime({
    canRead: () =>
      hasApiAccess(
        'GET',
        '/adminapi/v1/file/file/assets',
        FILE_ASSET_READ_PERMISSION,
        '/system/file'
      ),
  });
  const { state } = runtime;

  watch(
    contextKey,
    () => {
      runtime.dispose();
      if (isLogin() && user.accountId !== undefined) runtime.load(1);
    },
    { immediate: true, flush: 'sync' }
  );
  onBeforeUnmount(() => {
    unsubscribe();
    runtime.dispose();
  });
</script>

<template>
  <PageContent class="pa-page-stack">
    <PageHeader>
      <h1>图片素材</h1>
      <p class="pa-page-header__description">浏览已上传的图片并选择需要使用的素材。</p>
    </PageHeader>
    <div class="pa-page-panel">
      <FileAssetSelector
        :items="state.items"
        :selected-file-key="state.selectedFileKey"
        :loading="state.loading"
        :error="state.error?.message ?? null"
        @select="runtime.select"
        @retry="runtime.load()"
      />
      <footer v-if="state.total > state.pageSize" class="pa-page-pagination">
        <el-pagination
          :current-page="state.page"
          :page-size="state.pageSize"
          :total="state.total"
          layout="prev, pager, next"
          @current-change="runtime.load"
        />
      </footer>
    </div>
  </PageContent>
</template>
