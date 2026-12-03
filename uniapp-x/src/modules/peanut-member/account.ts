import { beginSession, captureSession } from '../../../network/session'
import type { components } from '../../../../web/src/generated/openapi'

type Schemas = components['schemas']

export async function loginMember(account: string, password: string) {
  const session = captureSession()
  const data: Schemas['MemberAccountLoginRequest'] = { account, password }
  const result = await session.client.request<Schemas['MemberLoginResponse']['data']>({
    path: '/api/v1/member/member-login/account',
    method: 'POST',
    auth: false,
    data,
  })
  if (!session.isCurrent()) return
  if (typeof result?.token !== 'string' || result.token.length === 0) {
    throw new Error('登录响应缺少会话凭据')
  }
  beginSession(result.token)
}

export async function loadMemberProfile(): Promise<string> {
  const session = captureSession()
  const result = await session.client.request<Schemas['MemberProfileResponse']['data']>({
    path: '/api/v1/member/member-self/info',
  })
  if (!result || Array.isArray(result) || typeof result.nickname !== 'string') {
    throw new Error('个人资料响应格式无效')
  }
  return result.nickname
}

export async function logoutMember() {
  const session = captureSession()
  try {
    await session.client.request({ path: '/api/v1/member/member-login/logout', method: 'POST' })
  } finally {
    session.end()
  }
}
