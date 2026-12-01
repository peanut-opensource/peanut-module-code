import type { ModuleFrontendContribution } from '@/module-contributions';
import { DEFAULT_LAYOUT } from '@/router/routes/base';

const contribution: ModuleFrontendContribution = {
  moduleKey: 'peanut.chart-examples',
  locales: {
    'zh-CN': { 'menu.chartExamples': '图表示例' },
    'en-US': { 'menu.chartExamples': 'Chart examples' },
  },
  routes: [
    {
      path: '/examples',
      name: 'ChartExamplesRoot',
      component: DEFAULT_LAYOUT,
      meta: { requiresAuth: true, tenantModuleKey: 'peanut.chart-examples' },
      children: [
        {
          path: 'charts',
          name: 'ChartExamples',
          component: () => import('./views/index.vue'),
          meta: {
            locale: 'menu.chartExamples',
            requiresAuth: true,
            tenantModuleKey: 'peanut.chart-examples',
            requiredPermissions: 'peanut.chart-examples.view',
          },
        },
      ],
    },
  ],
};

export default contribution;
