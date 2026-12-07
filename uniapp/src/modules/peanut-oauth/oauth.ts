import { beginSession, captureSession } from '../../../network/session'
import type { components } from '../../../../web/src/generated/openapi'

type Schemas = components['schemas']
type OAuthResult = Schemas['OAuthLoginResponse']['data']
let pending: Schemas['OAuthLoginPendingData'] | null = null

export function consumeCompletion() {
  const state = pending
  pending = null
  return state
}

export function finishOAuth(result: OAuthResult) {
  pending = null
  if (result.completed && result.token) {
    beginSession(result.token)
    uni.reLaunch({ url: '/pages/user/user' })
  } else if (!result.completed && result.completion_ticket) {
    pending = result
    uni.redirectTo({ url: '/pages/oauth/complete' })
  } else {
    throw new Error('微信登录响应缺少凭据')
  }
}

export function startWechat() {
  const data: Schemas['OAuthBeginRequest'] = { scene: 'oa', return_path: '/pages/user/user' }
  return captureSession().client.request<Schemas['OAuthAuthorizationData']>({
    path: '/api/v1/oauth/member-o-auth/begin', method: 'POST', auth: false, data,
  })
}

export function exchangeWechatCallback(data: Schemas['OAuthCallbackRequest']) {
  return captureSession().client.request<OAuthResult>({
    path: '/api/v1/oauth/wechat/callback', method: 'POST', auth: false, data,
  })
}

export function completeWechat(data: Schemas['OAuthCompletionRequest']) {
  return captureSession().client.request<OAuthResult>({
    path: '/api/v1/oauth/member-o-auth/complete', method: 'POST', auth: false, data,
  })
}

export function exchangeMiniProgramCode(code: string) {
  return captureSession().client.request<OAuthResult>({
    path: '/api/v1/oauth/member-o-auth/mini-program', method: 'POST', auth: false, data: { code },
  })
}

export function bindMiniProgram(code: string) {
  return captureSession().client.request({
    path: '/api/v1/oauth/member-o-auth/bind', method: 'POST', data: { scene: 'mnp', code },
  })
}

export function readMiniProgramCode() {
  // #ifdef MP-WEIXIN
  return new Promise<string>((resolve, reject) => uni.login({
    provider: 'weixin',
    success: ({ code }) => code ? resolve(code) : reject(new Error('微信登录凭证缺失')),
    fail: () => reject(new Error('未能取得微信登录凭证')),
  }))
  // #endif
  // #ifndef MP-WEIXIN
  return Promise.reject(new Error('当前平台不支持微信小程序授权'))
  // #endif
}
