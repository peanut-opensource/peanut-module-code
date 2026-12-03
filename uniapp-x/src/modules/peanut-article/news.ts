import { captureSession, hasSession } from '../../../network/session'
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
  const client = hasSession.value ? captureSession().client : createPublicPeanutClient()
  return client.request<Schemas['ApplicationArticleDetailResponse']['data']>({
    path: '/api/v1/article/consumer-article/detail',
    auth: hasSession.value,
    data: { id },
  })
}

export function getCollections(page: number) {
  return captureSession().client.request<Schemas['ApplicationArticleCollectionPage']>({
    path: '/api/v1/article/consumer-article/collect',
    data: { page_no: page },
  })
}

export function setArticleCollected(id: number, collected: boolean) {
  const data: Schemas['ApplicationArticleCollectionRequest'] = { id }
  return captureSession().client.request({
    path: collected
      ? '/api/v1/article/consumer-article/add-collect'
      : '/api/v1/article/consumer-article/cancel-collect',
    method: 'POST',
    data,
  })
}
