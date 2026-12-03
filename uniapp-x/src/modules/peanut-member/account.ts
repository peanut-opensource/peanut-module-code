import { beginSession, captureSession } from '../../../network/session'
import { uploadFile } from '../../../network/client'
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

export async function loadMemberProfile() {
  const session = captureSession()
  const result = await session.client.request<Schemas['MemberProfileResponse']['data']>({
    path: '/api/v1/member/member-self/info',
  })
  if (!result || Array.isArray(result) || typeof result.nickname !== 'string' || typeof result.avatar !== 'string') {
    throw new Error('个人资料响应格式无效')
  }
  return result
}

export async function updateAvatar(filePath: string) {
  const session = captureSession(uploadFile(filePath, 'file'))
  const uploaded = await session.client.request<Schemas['FileUploadResponse']['data']>({
    path: '/api/v1/file/upload/image',
    method: 'POST',
  })
  if (!session.isCurrent()) return null
  if (typeof uploaded?.url !== 'string' || !uploaded.url) throw new Error('上传结果缺少头像地址')
  const data: Schemas['MemberSelfFieldRequest'] = { field: 'avatar', value: uploaded.url }
  await captureSession().client.request({
    path: '/api/v1/member/member-self/set-info',
    method: 'POST',
    data,
  })
  return session.isCurrent() ? uploaded.url : null
}

export async function logoutMember() {
  const session = captureSession()
  try {
    await session.client.request({ path: '/api/v1/member/member-login/logout', method: 'POST' })
  } finally {
    session.end()
  }
}

export function registerMember(data: Schemas['MemberRegistrationRequest']) {
  return captureSession().client.request({
    path: '/api/v1/member/member-login/register', method: 'POST', data, auth: false,
  })
}

export function resetMemberPassword(data: Schemas['MemberPasswordResetRequest']) {
  return captureSession().client.request({
    path: '/api/v1/member/member-login/reset-password', method: 'POST', data, auth: false,
  })
}

export function changeMemberPassword(data: Schemas['MemberPasswordChangeRequest']) {
  return captureSession().client.request({
    path: '/api/v1/member/member-self/change-password', method: 'POST', data,
  })
}

export function bindMemberMobile(data: Schemas['MemberMobileCodeRequest']) {
  return captureSession().client.request({
    path: '/api/v1/member/member-self/bind-mobile', method: 'POST', data,
  })
}

export function sendMemberCode(mobile: string, scene: 'reset_password' | 'bind_mobile') {
  return captureSession().client.request({
    path: '/api/v1/member/member-verification/send-code',
    method: 'POST',
    data: { mobile, scene },
    auth: scene === 'bind_mobile',
  })
}

export function updateMemberField(data: Schemas['MemberSelfFieldRequest']) {
  return captureSession().client.request({
    path: '/api/v1/member/member-self/set-info', method: 'POST', data,
  })
}

export function loadMemberAccountLogs(page: number) {
  return captureSession().client.request<Schemas['MemberSelfBalanceLogPage']>({
    path: '/api/v1/member/member-account-log/lists',
    data: { page_no: page },
  })
}
