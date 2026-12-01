// @vitest-environment happy-dom
import { flushPromises, mount } from '@vue/test-utils';
import { ElLoading } from 'element-plus';
import { createI18n } from 'vue-i18n';
import { expect, it } from 'vitest';
import ImportExportPage from '../src/ImportExportPage.vue';
import {
  createImportExportRuntime,
  importExportRuntimeKey,
} from '../src/runtime';
import type { ImportExportTransport } from '../src/contracts';
import locale from '../../views/locale/en-US';

it('renders direction for real operation rows without translating table probes', async () => {
  const response = {
    status: 200,
    headers: new Headers(),
    body: {
      data: {
        items: [
          {
            operation_key: `iox_${'a'.repeat(32)}`,
            provider_key: 'test.contacts',
            direction: 'export',
            format: 'csv',
            status: 'queued',
            input_file_key: null,
            result_file_key: null,
            error_file_key: null,
            task_job_key: `job_${'d'.repeat(32)}`,
            schema_revision: 'contacts.v1',
            mapping: {},
            processed_rows: 0,
            accepted_rows: 0,
            rejected_rows: 0,
            total_rows: 0,
            revision: 2,
            last_error_code: null,
            retention_until: '2026-08-01T00:00:00.000Z',
            created_at: '2026-07-24T00:00:00.000Z',
            updated_at: '2026-07-24T00:00:00.000Z',
            completed_at: null,
          },
        ],
      },
      meta: { request_id: 'req-1', page: 1, page_size: 20, total: 1 },
    },
  };
  const unused = async (): Promise<never> => {
    throw new Error('Unexpected write or download');
  };
  const transport: ImportExportTransport = {
    list: async () => response,
    submitImport: unused,
    submitExport: unused,
    cancel: unused,
    download: unused,
  };
  const runtime = createImportExportRuntime({
    transport,
    canRead: () => true,
    canCreate: () => false,
    canCancel: () => false,
  });
  const missing: string[] = [];
  const i18n = createI18n({
    legacy: false,
    locale: 'en-US',
    messages: { 'en-US': locale },
    missing: (_locale, key) => {
      missing.push(key);
    },
  });
  const wrapper = mount(ImportExportPage, {
    global: {
      plugins: [i18n],
      directives: { loading: ElLoading.directive },
      provide: { [importExportRuntimeKey]: runtime },
    },
  });
  try {
    await flushPromises();
    expect(wrapper.get('tbody tr').text()).toContain('Export');
    expect(wrapper.get('tbody tr').text()).toContain('Queued');
    expect(missing).toEqual([]);
  } finally {
    wrapper.unmount();
    runtime.dispose();
  }
});
