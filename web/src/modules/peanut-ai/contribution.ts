import type { ModuleFrontendContribution } from '@peanut-admin/vue';
import { DEFAULT_LAYOUT } from '@/router/routes/base';

const moduleKey = 'peanut.ai';
const routeMeta = { requiresAuth: true, tenantModuleKey: moduleKey };

const contribution: ModuleFrontendContribution = {
  moduleKey,
  routes: [
    {
      path: '/ai',
      name: 'peanut.ai.root',
      component: DEFAULT_LAYOUT,
      meta: routeMeta,
      children: [
        {
          path: 'tasks',
          name: 'peanut.ai.tasks',
          component: () => import('./views/tasks.vue'),
          meta: {
            ...routeMeta,
            title: 'AI 任务管理',
            requiredPermissions: 'peanut.ai.use',
          },
        },
        {
          path: '',
          name: 'peanut.ai.index',
          component: () => import('./views/index.vue'),
          meta: {
            ...routeMeta,
            title: 'Peanut AI',
            fullPathKey: false,
            requiredPermissions: 'peanut.ai.view',
          },
        },
        {
          path: 'trial',
          name: 'peanut.ai.trial',
          component: () => import('./views/trial.vue'),
          meta: {
            ...routeMeta,
            title: 'AI 试用',
            requiredPermissions: 'peanut.ai.use',
          },
        },
      ],
    },
  ],
};

export default contribution;
