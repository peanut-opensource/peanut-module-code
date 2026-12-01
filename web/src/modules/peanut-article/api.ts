import axios from 'axios';
import type { PageData } from '@/types/global';
import type { components } from '@/generated/openapi';
import type { RichTextDocumentValue } from '@peanut-admin/peanut-rich-text/document';
import ArticleHtmlMigrationRejected from './article-html-migration-rejected';

export { ArticleHtmlMigrationRejected };

export interface ArticleHtmlPreview {
  article_id: number;
  source_html: string;
  source_sha256: string;
  owner_revision: string;
}
export interface ArticleHtmlMigrationInput {
  id: number;
  request_id: string;
  confirmed: true;
  source_sha256: string;
  owner_revision: string;
  structured_content: RichTextDocumentValue;
}
export interface ArticleHtmlMigrated {
  article_id: number;
  request_id: string;
  document_id: number;
  state_seq: 1;
  source_sha256: string;
  phase: 'completed';
  published: false;
}
const htmlResponse = (value: unknown): Record<string, unknown> => {
  if (!value || typeof value !== 'object' || Array.isArray(value))
    throw new Error('ARTICLE_HTML_RESPONSE_INVALID');
  return value as Record<string, unknown>;
};
const htmlId = (value: unknown): value is number =>
  typeof value === 'number' && Number.isSafeInteger(value) && value > 0;
const htmlDigest = (value: unknown): value is string =>
  typeof value === 'string' && /^[0-9a-f]{64}$/.test(value);
export const previewArticleHtml = async (id: number, signal: AbortSignal) => {
  const response = await axios.get<unknown>(
    '/adminapi/v1/article/document/html-preview',
    { params: { id }, signal }
  );
  const value = htmlResponse(response.data);
  if (
    !htmlId(value.article_id) ||
    typeof value.source_html !== 'string' ||
    !htmlDigest(value.source_sha256) ||
    !htmlDigest(value.owner_revision)
  )
    throw new Error('ARTICLE_HTML_RESPONSE_INVALID');
  return {
    ...response,
    data: {
      article_id: value.article_id,
      source_html: value.source_html,
      source_sha256: value.source_sha256,
      owner_revision: value.owner_revision,
    } satisfies ArticleHtmlPreview,
  };
};
export const migrateArticleHtml = async (
  input: ArticleHtmlMigrationInput,
  signal: AbortSignal
) => {
  let rejected = false;
  const defaults = axios.defaults.transformResponse;
  const transforms = Array.isArray(defaults) ? [...defaults] : [];
  if (typeof defaults === 'function') transforms.push(defaults);
  const response = await axios
    .post<unknown>('/adminapi/v1/article/document/html-migrate', input, {
      signal,
      // Preserve only exact pre-write conflicts before the shared interceptor reduces them to messages.
      transformResponse: [
        ...transforms,
        (value: unknown, _headers: unknown, status?: number) => {
          if (
            status === 409 &&
            value &&
            typeof value === 'object' &&
            'code' in value &&
            value.code === 40900 &&
            'data' in value &&
            value.data &&
            typeof value.data === 'object' &&
            'error_code' in value.data &&
            typeof value.data.error_code === 'string'
          ) {
            rejected = [
              'ARTICLE_HTML_SOURCE_CHANGED',
              'ARTICLE_HTML_MIGRATION_UNAVAILABLE',
              'ARTICLE_HTML_DOCUMENT_EXISTS',
            ].includes(value.data.error_code);
          }
          return value;
        },
      ],
    })
    .catch((error: unknown) => {
      if (rejected && !signal.aborted) throw new ArticleHtmlMigrationRejected();
      throw error;
    });
  const value = htmlResponse(response.data);
  if (
    !htmlId(value.article_id) ||
    typeof value.request_id !== 'string' ||
    !value.request_id ||
    !htmlId(value.document_id) ||
    value.state_seq !== 1 ||
    !htmlDigest(value.source_sha256) ||
    value.phase !== 'completed' ||
    value.published !== false
  )
    throw new Error('ARTICLE_HTML_RESPONSE_INVALID');
  return {
    ...response,
    data: {
      article_id: value.article_id,
      request_id: value.request_id,
      document_id: value.document_id,
      state_seq: value.state_seq,
      source_sha256: value.source_sha256,
      phase: value.phase,
      published: value.published,
    } satisfies ArticleHtmlMigrated,
  };
};

export type ArticleBodyEditor =
  components['schemas']['ArticleBodyEditorResponse']['data'];
/** Same-row owner metadata: image is writable file_key; image_url is display only. */
export type ArticleBodyMetadata = ArticleBodyEditor['article_metadata'];
export type ArticleBodyTransport =
  components['schemas']['ArticleBodyTransportResponse']['data'];
export type ArticleBodySaveInput =
  components['schemas']['ArticleBodySaveRequest'];
export type ArticleBodySaved =
  components['schemas']['ArticleBodySaveResponse']['data'];
export type ArticleBodyOperation =
  components['schemas']['ArticleBodySaveOperationResponse']['data'];

export const ensureArticleBody = (
  id: number,
  requestId: string,
  signal: AbortSignal
) =>
  axios.post<components['schemas']['DocumentMetadataResponse']['data']>(
    '/adminapi/v1/article/document/ensure',
    { id, request_id: requestId },
    { signal }
  );
export const getArticleBodyEditor = (id: number, signal: AbortSignal) =>
  axios.get<ArticleBodyEditor>('/adminapi/v1/article/document/editor', {
    params: { id },
    signal,
  });
export class ArticleCollaborationDisabled extends Error {
  constructor() {
    super('多人协作当前不可用，请联系管理员核实租户与模块状态。');
  }
}

export const getArticleBodyTransport = async (
  id: number,
  signal: AbortSignal
) => {
  let disabled = false;
  const defaults = axios.defaults.transformResponse;
  const transforms = Array.isArray(defaults) ? [...defaults] : [];
  if (typeof defaults === 'function') transforms.push(defaults);
  try {
    return await axios.post<ArticleBodyTransport>(
      '/adminapi/v1/article/document/transport',
      { id },
      {
        signal,
        // Retain this pre-transport guard rejection before the shared interceptor reduces it to a message.
        transformResponse: [
          ...transforms,
          (value: unknown, _headers: unknown, status?: number) => {
            disabled =
              status === 403 &&
              typeof value === 'object' &&
              value !== null &&
              'code' in value &&
              value.code === 40300 &&
              'data' in value &&
              typeof value.data === 'object' &&
              value.data !== null &&
              'error_code' in value.data &&
              value.data.error_code === 'MODULE_TENANT_DISABLED';
            return value;
          },
        ],
      }
    );
  } catch (error) {
    if (disabled && !signal.aborted) throw new ArticleCollaborationDisabled();
    throw error;
  }
};
export const saveArticleBody = (
  input: ArticleBodySaveInput,
  signal: AbortSignal
) =>
  axios.post<ArticleBodySaved>(
    '/adminapi/v1/article/document/save',
    input,
    { signal }
  );
export const getArticleBodyOperation = (
  id: number,
  requestId: string,
  signal: AbortSignal
) =>
  axios.get<ArticleBodyOperation>(
    '/adminapi/v1/article/document/save-operation',
    { params: { id, request_id: requestId }, signal }
  );

export type ArticleExportInfo = components['schemas']['ExportPageInfo'];
export type ArticleExportResult = components['schemas']['ExportFile'];
export interface ArticleExportRange {
  page_type?: 0 | 1;
  page_start?: number;
  page_end?: number;
  file_name?: string;
}

// ─── 文章分类 ──────────────────────────────────────────────────────────────
export interface ArticleCateRecord {
  id: number;
  name: string;
  sort: number;
  is_show: number;
  article_count?: number;
  create_time?: string | number;
  update_time?: string | number | null;
  delete_time?: string | number | null;
}

export interface ArticleCateOption {
  id: number;
  name: string;
}

export interface ArticleCateListParams {
  name?: string;
  is_show?: number | string;
  page_no?: number;
  page_size?: number;
  page_type?: 0 | 1;
  field?: 'create_time' | 'id';
  order_by?: 'asc' | 'desc';
}

export type ArticleCateListRes = PageData<ArticleCateRecord>;

export function getArticleCateList(
  params: ArticleCateListParams,
  signal?: AbortSignal
) {
  return axios.get<ArticleCateListRes>(
    '/adminapi/v1/article/article-cate/lists',
    { params, signal }
  );
}

// Reuse the existing export=1/2 protocol without making list callers handle a union.
export function getArticleCateExportInfo(
  params: ArticleCateListParams = {},
  recycled = false
) {
  const path = recycled
    ? '/adminapi/v1/article/article-cate/recycle-lists'
    : '/adminapi/v1/article/article-cate/lists';
  return axios.get<ArticleExportInfo>(path, {
    params: { ...params, export: 1 },
  });
}

export function exportArticleCategories(
  params: ArticleCateListParams & ArticleExportRange = {},
  recycled = false
) {
  const path = recycled
    ? '/adminapi/v1/article/article-cate/recycle-lists'
    : '/adminapi/v1/article/article-cate/lists';
  return axios.get<ArticleExportResult>(path, {
    params: { ...params, export: 2 },
  });
}

export function getRecycledArticleCategories(
  page: number,
  pageSize: number,
  signal?: AbortSignal
) {
  return axios.get<ArticleCateListRes>(
    '/adminapi/v1/article/article-cate/recycle-lists',
    { params: { page_no: page, page_size: pageSize }, signal }
  );
}
export function restoreArticleCategory(id: number, signal?: AbortSignal) {
  return axios.post<{
    restored: number[];
    already_active: number[];
    failed: { id: number; code: string; message: string }[];
  }>('/adminapi/v1/article/article-cate/restore', { ids: [id] }, { signal });
}

export function purgeArticleCategory(id: number, signal?: AbortSignal) {
  return axios.post<{
    deleted: number[];
    failed: { id: number; code: string; message: string }[];
  }>(
    '/adminapi/v1/article/article-cate/force-delete',
    { ids: [id] },
    { signal }
  );
}

export function getArticleCateAll(signal?: AbortSignal) {
  return axios.get<ArticleCateOption[]>(
    '/adminapi/v1/article/article-cate/all',
    { signal }
  );
}

export function getArticleCateDetail(id: number, signal?: AbortSignal) {
  return axios.get<ArticleCateRecord>(
    '/adminapi/v1/article/article-cate/detail',
    { params: { id }, signal }
  );
}

export function addArticleCate(
  data: Partial<ArticleCateRecord>,
  signal?: AbortSignal
) {
  return axios.post('/adminapi/v1/article/article-cate/add', data, {
    signal,
  });
}

export function editArticleCate(
  data: Partial<ArticleCateRecord>,
  signal?: AbortSignal
) {
  return axios.post('/adminapi/v1/article/article-cate/edit', data, {
    signal,
  });
}

export function deleteArticleCate(id: number, signal?: AbortSignal) {
  return axios.post(
    '/adminapi/v1/article/article-cate/delete',
    { id },
    { signal }
  );
}

export function updateArticleCateStatus(
  id: number,
  isShow: number,
  signal?: AbortSignal
) {
  return axios.post(
    '/adminapi/v1/article/article-cate/update-status',
    {
      id,
      is_show: isShow,
    },
    { signal }
  );
}

// ─── 文章 ─────────────────────────────────────────────────────────────────
export interface ArticleRecord {
  id: number;
  body_document_id?: number | null;
  cid: number;
  cate_name?: string;
  title: string;
  desc: string;
  abstract: string;
  image: string;
  author: string;
  content: string;
  click_virtual: number;
  click_actual: number;
  click: number;
  sort: number;
  is_show: number;
  create_time?: string | number;
  update_time?: string | number | null;
}

export type ArticleCreateRequest = Pick<
  ArticleRecord,
  | 'cid'
  | 'title'
  | 'desc'
  | 'abstract'
  | 'image'
  | 'author'
  | 'content'
  | 'click_virtual'
  | 'sort'
  | 'is_show'
>;

export type ArticleUpdateRequest = ArticleCreateRequest &
  Pick<ArticleRecord, 'id'>;

export interface ArticleListParams {
  page_no?: number;
  page_size?: number;
  page_type?: 0 | 1;
  title?: string;
  cid?: number | string;
  is_show?: number | string;
  field?: 'create_time' | 'id';
  order_by?: 'asc' | 'desc';
}

export type ArticleListRes = PageData<ArticleRecord>;

export function getArticleList(
  params?: ArticleListParams,
  signal?: AbortSignal,
  recycled = false
) {
  return axios.get<ArticleListRes>(
    recycled
      ? '/adminapi/v1/article/article/recycle-lists'
      : '/adminapi/v1/article/article/lists',
    {
      params: params ?? {},
      signal,
    }
  );
}

export function getArticleExportInfo(
  params: ArticleListParams = {},
  recycled = false
) {
  const path = recycled ? '/adminapi/v1/article/article/recycle-lists' : '/adminapi/v1/article/article/lists';
  return axios.get<ArticleExportInfo>(path, {
    params: { ...params, export: 1 },
  });
}

export function exportArticles(
  params: ArticleListParams & ArticleExportRange = {},
  recycled = false
) {
  const path = recycled ? '/adminapi/v1/article/article/recycle-lists' : '/adminapi/v1/article/article/lists';
  return axios.get<ArticleExportResult>(path, {
    params: { ...params, export: 2 },
  });
}

export function getArticleDetail(id: number, signal?: AbortSignal) {
  return axios.get<components['schemas']['ArticleDetailResponse']['data']>(
    '/adminapi/v1/article/article/detail',
    {
      params: { id },
      signal,
    }
  );
}

export function addArticle(data: ArticleCreateRequest, signal?: AbortSignal) {
  return axios.post('/adminapi/v1/article/article/add', data, { signal });
}

export function editArticle(data: ArticleUpdateRequest, signal?: AbortSignal) {
  return axios.post('/adminapi/v1/article/article/edit', data, { signal });
}

export function deleteArticle(id: number, signal?: AbortSignal) {
  return axios.post('/adminapi/v1/article/article/delete', { id }, { signal });
}

export function updateArticleStatus(
  id: number,
  isShow: number,
  signal?: AbortSignal
) {
  return axios.post(
    '/adminapi/v1/article/article/update-status',
    {
      id,
      is_show: isShow,
    },
    { signal }
  );
}

export type ArticleBatchResult =
  components['schemas']['ArticleBatchMutationResult'];
export function recycleArticles(
  action: 'restore' | 'force-delete',
  ids: number[],
  signal?: AbortSignal
) {
  return axios.post<ArticleBatchResult>(
    action === 'restore'
      ? '/adminapi/v1/article/article/restore'
      : '/adminapi/v1/article/article/force-delete',
    { ids },
    { signal }
  );
}
