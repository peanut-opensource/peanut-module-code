import type { ModuleFrontendContribution } from '@/module-contributions';
import { defineComponent, h } from 'vue';
import runtimeContribution from './runtime/contribution';

const WorkflowDesignerLoadError = defineComponent({
  name: 'WorkflowDesignerLoadError',
  setup() {
    return () =>
      h('section', { role: 'alert', style: 'padding: 24px' }, [
        h('h2', '流程设计器加载失败'),
        h(
          'p',
          '流程设计器的页面或样式资源未能加载。请检查网络连接后刷新重试；若问题持续，请联系管理员检查资源部署。'
        ),
        h(
          'button',
          { type: 'button', onClick: () => window.location.reload() },
          '刷新重试'
        ),
      ]);
  },
});

/** Full-mode entry. Runtime products select runtime/contribution.ts at assembly. */
const fullContribution: ModuleFrontendContribution = {
  moduleKey: 'peanut.workflow',
  locales: {
    'zh-CN': {
      ...runtimeContribution.locales?.['zh-CN'],
      'menu.workflow.designer': '流程设计',
    },
    'en-US': {
      ...runtimeContribution.locales?.['en-US'],
      'menu.workflow.designer': 'Workflow designer',
    },
  },
  routes: runtimeContribution.routes.map((route) => ({
    ...route,
    children: [
      ...(route.children || []),
      {
        path: 'designer',
        name: 'WorkflowDesigner',
        component: () =>
          import('./designer/WorkflowDesignerPage.vue').catch(
            (error: unknown) => {
              // eslint-disable-next-line no-console -- Keep the failed chunk request diagnosable.
              console.error('[peanut.workflow] 流程设计器资源加载失败', error);
              return WorkflowDesignerLoadError;
            }
          ),
        meta: {
          requiresAuth: true,
          tenantModuleKey: 'peanut.workflow',
          requiredPermissions: 'peanut.workflow.definition.read',
          locale: 'menu.workflow.designer',
        },
      },
    ],
  })),
};
export default fullContribution;
