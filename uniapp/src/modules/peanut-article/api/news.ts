import { http } from '@/utils/request';
import type { Article } from './index';

export type { Article };

export interface ArticleCate {
  id: number;
  name: string;
  image: string;
  sort: number;
}

export interface ArticleDetail extends Article {
  content: string;
  collect: boolean;
}

export interface ArticleListResult {
  lists: Article[];
  count: number;
  pageNo: number;
  pageSize: number;
}

export interface ArticleListParams {
  cid?: number;
  keyword?: string;
  pageNo?: number;
  pageSize?: number;
}

export interface ArticleCollection {
  id: number;
  title: string;
  image: string;
  desc: string;
  author?: string;
  click: number;
  create_time: string;
  collect_time: string;
}

export interface CollectListResult {
  lists: ArticleCollection[];
  count: number;
  pageNo: number;
  pageSize: number;
}

interface ArticleCollectionWire extends Omit<ArticleCollection, 'id'> {
  id: number;
  article_id: number;
}

/** GET api/v1/article/consumer-article/cate */
export function getArticleCate() {
  return http.get<ArticleCate[]>('api/v1/article/consumer-article/cate', undefined, false);
}

/** GET api/v1/article/consumer-article/lists */
export function getArticleLists(params: ArticleListParams = {}) {
  return http.get<ArticleListResult>(
    'api/v1/article/consumer-article/lists',
    {
      ...(params.cid !== undefined ? { cid: params.cid } : {}),
      ...(params.keyword !== undefined ? { keyword: params.keyword } : {}),
      ...(params.pageNo !== undefined ? { page_no: params.pageNo } : {}),
      ...(params.pageSize !== undefined ? { page_size: params.pageSize } : {}),
    },
    false
  );
}

/** GET api/v1/article/consumer-article/detail?id=xxx */
export function getArticleDetail(id: number) {
  return http.get<ArticleDetail>('api/v1/article/consumer-article/detail', { id }, false);
}

/** POST api/v1/article/consumer-article/add-collect */
export function addCollect(id: number) {
  return http.post('api/v1/article/consumer-article/add-collect', { id });
}

/** POST api/v1/article/consumer-article/cancel-collect */
export function cancelCollect(id: number) {
  return http.post('api/v1/article/consumer-article/cancel-collect', { id });
}

/** GET api/v1/article/consumer-article/collect */
export async function getCollectLists(
  params: { pageNo?: number; pageSize?: number } = {}
) {
  const page = await http.get<
    Omit<CollectListResult, 'lists'> & { lists: ArticleCollectionWire[] }
  >('api/v1/article/consumer-article/collect', {
    ...(params.pageNo !== undefined ? { page_no: params.pageNo } : {}),
    ...(params.pageSize !== undefined ? { page_size: params.pageSize } : {}),
  });
  return {
    ...page,
    lists: page.lists.map(({ article_id: id, ...item }) => ({ ...item, id })),
  };
}

/** GET api/v1/search/hot-lists */
export function getHotSearch() {
  return http.get<{
    status: number;
    data: Array<{ id: number; name: string }>;
  }>('api/v1/search/hot-lists', undefined, false);
}
