import type { ModuleFrontendContribution } from '@/module-contributions';
import { DEFAULT_LAYOUT } from '@/router/routes/base';

/** This entry has no dependency on the designer, Vue Flow or its styles. */
const runtimeContribution: ModuleFrontendContribution = {
  moduleKey: 'peanut.workflow',
  locales: {
    'zh-CN': { 'menu.workflow.runtime': '流程运行中心' },
    'en-US': { 'menu.workflow.runtime': 'Workflow operations' },
  },
  routes: [
    {
      path: '/workflow',
      name: 'WorkflowRoot',
      component: DEFAULT_LAYOUT,
      meta: {
        requiresAuth: true,
        tenantModuleKey: 'peanut.workflow',
        requiredPermissions: 'peanut.workflow.instance.read',
      },
      children: [
        {
          path: 'runtime',
          name: 'WorkflowRuntime',
          component: () => import('./WorkflowRuntimePage.vue'),
          meta: {
            requiresAuth: true,
            tenantModuleKey: 'peanut.workflow',
            requiredPermissions: 'peanut.workflow.instance.read',
            locale: 'menu.workflow.runtime',
          },
        },
      ],
    },
  ],
};
export default runtimeContribution;
