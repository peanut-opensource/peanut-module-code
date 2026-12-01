import { describe, it, expect, vi, beforeEach } from 'vitest';
import type { RouteRecordRaw } from 'vue-router';
const state = vi.hoisted(() => ({
  user: {
    permissions: ['official.rich-text.document.list'],
    role: 'editor',
    authorization_source: 'legacy',
    action_bindings: [] as {
      page_path: string;
      action_key: string;
      permission_key: string;
      granted: boolean;
    }[],
  },
  app: { menuFromServer: false, appAsyncMenus: [] as RouteRecordRaw[] },
}));
vi.mock('@/store', () => ({
  useUserStore: () => state.user,
  useAppStore: () => state.app,
}));
vi.mock('@/core/runtime', () => ({
  permissionEvaluator: (grants: ReadonlySet<string>, permission: string) =>
    grants.has(permission),
}));
import usePermission from '@/hooks/permission';
const route = (meta: Record<string, unknown>): RouteRecordRaw => ({
  path: '/rich-text',
  name: 'RichTextDocuments',
  component: {},
  meta: { requiresAuth: true, ...meta },
});
beforeEach(() => {
  state.app.menuFromServer = false;
  state.app.appAsyncMenus = [];
  state.user.authorization_source = 'legacy';
  state.user.action_bindings = [];
});
describe('actual host route meta guards', () => {
  it.each([
    { roles: 'editor' },
    { roles: ['*', 123] },
    { requiredPermissions: {} },
    { requiredPermissions: ['official.rich-text.document.list', 7] },
    { requiredPermissions: [] },
    { tenantModuleKey: {} },
    { tenantModuleKey: '' },
    { activeMenu: {} },
    { activeMenu: '' },
    { order: Number.NaN },
    { order: Number.POSITIVE_INFINITY },
    { requiresAuth: 'false' },
  ])('rejects malformed meta without wildcard/empty fallback: %j', (meta) => {
    expect(usePermission().accessRouter(route(meta))).toBe(false);
  });
  it('preserves role wildcard and validates tenant module permission/name together', () => {
    expect(usePermission().accessRouter(route({ roles: ['*'] }))).toBe(true);
    state.app.menuFromServer = true;
    state.app.appAsyncMenus = [
      route({ tenantModuleKey: 'official.rich-text' }),
    ];
    expect(
      usePermission().accessRouter(
        route({
          tenantModuleKey: 'official.rich-text',
          requiredPermissions: 'official.rich-text.document.list',
        })
      )
    ).toBe(true);
    expect(
      usePermission().accessRouter(
        route({ tenantModuleKey: 'official.rich-text' })
      )
    ).toBe(false);
    expect(
      usePermission().accessRouter(
        route({
          tenantModuleKey: 'official.file',
          requiredPermissions: 'official.rich-text.document.list',
        })
      )
    ).toBe(false);
    expect(
      usePermission().findFirstPermissionRoute(
        [route({ requiredPermissions: 'missing' })],
        'editor'
      )
    ).toBeNull();
  });
  it('admits a selected module page directly and checks an internal link target independently', () => {
    const selectedPage = route({ tenantModuleKey: 'official.rich-text' });
    const target = { ...selectedPage, path: '/unselected', name: 'Unselected' };
    const link = {
      ...selectedPage,
      path: '/unselected',
      name: 'menu-link-tenant.shortcut',
      meta: {
        requiresAuth: true,
        menuTarget: { kind: 'internal' as const, url: '/unselected' },
      },
    };
    state.user.authorization_source = 'direct';
    state.app.menuFromServer = true;
    state.app.appAsyncMenus = [selectedPage, link];
    expect(usePermission().accessRouter(selectedPage)).toBe(true);
    expect(usePermission().accessRouter(link)).toBe(true);
    expect(usePermission().accessRouter(target)).toBe(false);
  });
  it('keeps a selected button independent of its sibling sharing the same capability', () => {
    state.user.authorization_source = 'direct';
    state.user.action_bindings = [
      { page_path: '/app/members', action_key: 'core.member.update',
        permission_key: 'official.rich-text.document.list', granted: false },
      { page_path: '/app/members', action_key: 'core.member.status',
        permission_key: 'official.rich-text.document.list', granted: true },
    ];
    const { hasPermission } = usePermission();
    expect(hasPermission('core.member.update', '/app/members')).toBe(false);
    expect(hasPermission('core.member.status', '/app/members')).toBe(true);
    expect(hasPermission('official.rich-text.document.list', '/app/members')).toBe(false);
  });
});
