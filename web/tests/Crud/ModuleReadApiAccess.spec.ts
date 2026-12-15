import { readFileSync } from 'node:fs';
import { describe, expect, it, vi } from 'vitest';
import { hasApiAccess } from '@/hooks/permission';

const { user } = vi.hoisted(() => ({
  user: {
    authorization_source: 'direct',
    permissions: [] as string[],
    api_access: [] as Array<{ method: string; path: string }>,
    action_bindings: [],
  },
}));
vi.mock('@/store', () => ({ useUserStore: () => user, useAppStore: () => ({}) }));

const member = readFileSync(new URL('../../src/modules/peanut-member/views/list/index.vue', import.meta.url), 'utf8');
const task = readFileSync(new URL('../../src/modules/peanut-task/TaskJobsPage.vue', import.meta.url), 'utf8');
const runtime = readFileSync(new URL('../../src/modules/peanut-task/optional-runtime/src/runtime.ts', import.meta.url), 'utf8');
const cases = [
  { source: member, endpoint: '/adminapi/v1/member/member/lists', legacy: 'peanut.member.list', page: '/member/list' },
  { source: member, endpoint: '/adminapi/v1/member/member-tag/lists', legacy: 'peanut.member.tag.list', page: '/member/list' },
  { source: task, endpoint: '/adminapi/v1/task/task-job/index', legacy: 'peanut.task.jobs.read', page: '/system/task-jobs' },
];

describe('official module read gates', () => {
  it.each(cases)('checks the actual $endpoint route in direct and legacy mode', ({ source, endpoint, legacy, page }) => {
    // Bind the regression to the actual SFC call site and existing host helper.
    const call = [...source.matchAll(/hasApiAccess\(\s*'GET',\s*'([^']+)',\s*('([^']+)'|TASK_JOB_READ_PERMISSION),\s*route\.path\s*\)/g)]
      .find((match) => match[1] === endpoint);
    expect(call).toBeDefined();
    const permission = call?.[3] ?? runtime.match(/TASK_JOB_READ_PERMISSION = '([^']+)'/)?.[1];
    expect(permission).toBe(legacy);
    try {
      user.authorization_source = 'direct';
      user.permissions = [];
      user.api_access = [{ method: 'GET', path: endpoint }];
      expect(hasApiAccess('GET', endpoint, legacy, page)).toBe(true);
      user.permissions = [legacy];
      user.api_access = [{ method: 'POST', path: endpoint }];
      expect(hasApiAccess('GET', endpoint, legacy, page)).toBe(false);
      user.api_access = [];
      expect(hasApiAccess('GET', endpoint, legacy, page)).toBe(false);
      user.authorization_source = 'legacy';
      expect(hasApiAccess('GET', endpoint, legacy, page)).toBe(true);
      user.permissions = [];
      expect(hasApiAccess('GET', endpoint, legacy, page)).toBe(false);
    } finally {
      user.authorization_source = 'direct';
      user.permissions = [];
      user.api_access = [];
    }
  });
});
