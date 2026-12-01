<script setup lang="ts">
  import { onBeforeUnmount, provide } from 'vue';
  import { useRoute } from 'vue-router';
  import usePermission, { hasMenuAction, hasPermission } from '@/hooks/permission';
  import { useUserStore } from '@/store';
  import { tenantSessionFetch } from '@/api/tenant-session-fetch';
  import {
    NotificationInboxPage as InboxPage,
    createNotificationFetchTransport,
    createNotificationRuntime,
    NOTIFICATION_SMS_MANAGE_PERMISSION,
    NOTIFICATION_SMS_READ_PERMISSION,
    notificationRuntimeKey,
  } from './optional-runtime/src';

  const route = useRoute();
  const user = useUserStore();
  const { accessRouter } = usePermission();
  const baseUrl = new URL(
    import.meta.env.VITE_API_BASE_URL || '/',
    window.location.origin
  ).toString();
  const runtime = createNotificationRuntime({
    transport: createNotificationFetchTransport({
      baseUrl,
      fetch: tenantSessionFetch,
    }),
    canRead: () =>
      user.authorization_source === 'direct'
        ? accessRouter(route)
        : hasPermission(NOTIFICATION_SMS_READ_PERMISSION, route.path),
    canManage: (action) =>
      hasMenuAction(
        `peanut.notification.inbox.${action}`,
        route.path,
        NOTIFICATION_SMS_MANAGE_PERMISSION
      ),
  });

  provide(notificationRuntimeKey, runtime);
  onBeforeUnmount(runtime.dispose);
</script>

<template>
  <InboxPage />
</template>
