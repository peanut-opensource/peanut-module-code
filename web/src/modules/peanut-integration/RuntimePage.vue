<script setup lang="ts">
  import { onBeforeUnmount, provide } from 'vue';
  import { useRoute } from 'vue-router';
  import { hasMenuAction } from '@/hooks/permission';
  import useUser from '@/hooks/user';
  import { getSessionSnapshot } from '@/utils/auth';
  import { tenantSessionFetch } from '@/api/tenant-session-fetch';
  import IntegrationSecurityPage from './runtime/IntegrationSecurityPage.vue';
  import {
    createIntegrationSecurityFetchTransport,
    createIntegrationSecurityRuntime,
    integrationSecurityRuntimeKey,
  } from './runtime';

  const { logout } = useUser();
  const sessionGeneration = getSessionSnapshot().generation;
  const route = useRoute();
  const can = (action: string, permission: string) =>
    hasMenuAction(`peanut.integration.security.${action}`, route.path, permission);
  const runtime = createIntegrationSecurityRuntime({
    transport: createIntegrationSecurityFetchTransport({
      baseUrl: window.location.origin,
      fetch: tenantSessionFetch,
    }),
    permissions: {
      canReadMachines: () => can('machine-list', 'peanut.integration.machine.read'),
      canManageMachines: (action) => can(`machine-${action}`, 'peanut.integration.machine.manage'),
      canReadWebhooks: () => can('webhook-list', 'peanut.integration.webhook.read'),
      canManageWebhooks: (action) => can(`webhook-${action}`, 'peanut.integration.webhook.manage'),
      canReadDeliveries: (action) => can(`delivery-${action}`, 'peanut.integration.delivery.read'),
      canReadSessions: () => can('session-list', 'peanut.integration.session.read'),
      canRevokeSession: () => can('session-revoke', 'peanut.integration.session.revoke'),
    },
    onCurrentSessionRevoked: async () => {
      if (getSessionSnapshot().generation === sessionGeneration) await logout();
    },
  });

  provide(integrationSecurityRuntimeKey, runtime);
  onBeforeUnmount(runtime.dispose);
</script>

<template>
  <IntegrationSecurityPage />
</template>
