import { captureSession } from '../../../network/session'
import type { components } from '../../../../web/src/generated/openapi'

type Schemas = components['schemas']
export type RechargeOrder = Schemas['PaymentRechargeOrder']
type Payment = Schemas['PaymentPrepayPayment']

export function rechargeTerminal(): 1 | 2 | 3 | 4 | 5 | 6 {
  // #ifdef MP-WEIXIN
  return 1
  // #endif
  // #ifdef APP-IOS
  return 5
  // #endif
  // #ifdef APP-ANDROID
  return 6
  // #endif
  // #ifdef WEB
  if (/MicroMessenger/i.test(globalThis.navigator.userAgent)) return 2
  // #endif
  return 3
}

export function getRechargeConfig(terminal: number) {
  return captureSession().client.request<Schemas['PaymentMemberRechargeConfigData']>({
    path: '/api/v1/payment/member-recharge/config', data: { terminal },
  })
}

export function createRecharge(data: Schemas['PaymentMemberRechargeCreateRequest']) {
  return captureSession().client.request<RechargeOrder>({
    path: '/api/v1/payment/member-recharge/create', method: 'POST', data,
  })
}

export function prepayRecharge(orderId: number, payWay: 2 | 3) {
  return captureSession().client.request<Schemas['PaymentRechargePrepayData']>({
    path: '/api/v1/payment/member-recharge/prepay',
    method: 'POST',
    data: { order_id: orderId, pay_way: payWay },
  })
}

export function getRechargeDetail(orderId: number) {
  return captureSession().client.request<RechargeOrder>({
    path: '/api/v1/payment/member-recharge/detail', data: { order_id: orderId },
  })
}

export function getRechargeLists(page: number) {
  return captureSession().client.request<Schemas['PaymentMemberRechargePageData']>({
    path: '/api/v1/payment/member-recharge/lists', data: { page_no: page },
  })
}

export async function openPayment(payment: Payment): Promise<string> {
  const { scene, payload } = payment
  if (scene === 'NATIVE') return payload.code_url
  if (scene === 'MWEB' || scene === 'WAP' || scene === 'PAGE') {
    const url = scene === 'MWEB' ? payload.h5_url : payload.gateway_url
    if (!url.startsWith('https://')) throw new Error('支付跳转地址无效')
    // #ifdef WEB
    globalThis.location.assign(url)
    return ''
    // #endif
    // #ifndef WEB
    return url
    // #endif
  }

  // #ifdef WEB
  if (scene === 'JSAPI') {
    type WechatBridge = { invoke(name: string, params: typeof payload, callback: (result: { err_msg?: string }) => void): void }
    const bridge = (globalThis as typeof globalThis & { WeixinJSBridge?: WechatBridge }).WeixinJSBridge
    if (!bridge) throw new Error('请在微信内打开充值页面')
    await new Promise<void>((resolve, reject) => {
      bridge.invoke('getBrandWCPayRequest', payload, ({ err_msg }) => {
        if (err_msg === 'get_brand_wcpay_request:ok') resolve()
        else reject(new Error('支付未完成'))
      })
    })
    return ''
  }
  // #endif

  // #ifdef MP-WEIXIN
  if (scene === 'JSAPI') {
    await new Promise<void>((resolve, reject) => uni.requestPayment({
      provider: 'wxpay',
      timeStamp: payload.timeStamp,
      nonceStr: payload.nonceStr,
      package: payload.package,
      signType: payload.signType,
      paySign: payload.paySign,
      success: () => resolve(),
      fail: () => reject(new Error('支付未完成')),
    }))
    return ''
  }
  // #endif

  // #ifdef APP
  if (scene === 'APP') {
    const orderInfo = payment.channel === 'wechat'
      ? JSON.stringify({ ...payment.payload, timestamp: Number(payment.payload.timestamp) })
      : payment.payload.order_string
    await new Promise<void>((resolve, reject) => uni.requestPayment({
      provider: payment.channel === 'wechat' ? 'wxpay' : 'alipay',
      orderInfo,
      success: () => resolve(),
      fail: () => reject(new Error('支付未完成')),
    }))
    return ''
  }
  // #endif

  throw new Error('当前平台不支持该支付方式')
}
