import type { ModuleFrontendContribution } from '@/module-contributions';
import { DEFAULT_LAYOUT } from '@/router/routes/base';

const contribution: ModuleFrontendContribution = {
  moduleKey: 'peanut.ops',
  routes: [{
    path: '/system', name: 'ProductionOpsRoot', component: DEFAULT_LAYOUT,
    meta: { requiresAuth: true, tenantModuleKey: 'peanut.ops' },
    children: [{
      path: 'upgrade', name: 'ProductionUpgrade', component: () => import('./AdminUpgrade.vue'),
      meta: { locale: '应用升级', requiresAuth: true, tenantModuleKey: 'peanut.ops',
        requiredPermissions: 'peanut.ops.upgrade' },
    }],
  }],
};
export default contribution;
