import { createPublicPeanutClient } from '../../../network/peanut'
import type { components } from '../../../../web/src/generated/openapi'

type Schemas = components['schemas']

export function getArticles(page: number, keyword: string) {
  return createPublicPeanutClient().request<Schemas['ApplicationArticleListResponse']['data']>({
    path: '/api/v1/article/consumer-article/lists',
    auth: false,
    data: { page_no: page, ...(keyword ? { keyword } : {}) },
  })
}

export function getArticle(id: number) {
  return createPublicPeanutClient().request<Schemas['ApplicationArticleDetailResponse']['data']>({
    path: '/api/v1/article/consumer-article/detail',
    auth: false,
    data: { id },
  })
}
