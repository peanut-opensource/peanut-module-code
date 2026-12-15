<script setup lang="ts">
  import { onBeforeUnmount, provide } from 'vue';
  import { useRoute } from 'vue-router';
  import { hasApiAccess, hasMenuAction } from '@/hooks/permission';
  import { tenantSessionFetch } from '@/api/tenant-session-fetch';
  import {
    TaskJobPage,
    createTaskJobFetchTransport,
    createTaskJobRuntime,
    TASK_JOB_MANAGE_PERMISSION,
    TASK_JOB_READ_PERMISSION,
    taskJobRuntimeKey,
  } from './optional-runtime/src';

  const route = useRoute();
  const baseUrl = new URL(
    import.meta.env.VITE_API_BASE_URL || '/',
    window.location.origin
  ).toString();
  const runtime = createTaskJobRuntime({
    transport: createTaskJobFetchTransport({
      baseUrl,
      fetch: tenantSessionFetch,
    }),
    canRead: () =>
      hasApiAccess(
        'GET',
        '/adminapi/v1/task/task-job/index',
        TASK_JOB_READ_PERMISSION,
        route.path
      ),
    canManage: (operation) =>
      hasMenuAction(
        `peanut.task.jobs.${operation}`,
        route.path,
        TASK_JOB_MANAGE_PERMISSION
      ),
  });

  provide(taskJobRuntimeKey, runtime);
  onBeforeUnmount(runtime.dispose);
</script>

<template>
  <TaskJobPage />
</template>
