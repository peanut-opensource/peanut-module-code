import { createClient, type ClientDecoder, type ClientSession } from '@peanut-admin/client'
import { createUniAppClientTransport } from '@peanut-admin/uniapp'

function responseHeaders(values: Record<string, unknown>) {
  const headers = new Map<string, string>()
  for (const [name, value] of Object.entries(values)) {
    if (typeof value === 'string') headers.set(name.toLowerCase(), value)
  }
  return { get: (name: string) => headers.get(name.toLowerCase()) ?? null }
}

export function createMobileClient(baseUrl: string, decoder: ClientDecoder, session: ClientSession) {
  const transport = createUniAppClientTransport<Record<string, unknown>>({
    baseUrl,
    request: (options) => uni.request({
      url: options.url,
      method: options.method,
      data: options.data,
      header: options.header,
      timeout: 20_000,
      success: (response) => options.success?.({
        data: {
          status: response.statusCode,
          headers: responseHeaders(response.header),
          body: response.data,
        },
      }),
      fail: options.fail,
    }),
  })
  return createClient({ transport, decoder, session })
}
