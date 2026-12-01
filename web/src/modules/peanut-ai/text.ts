import axios from 'axios';
import { getSessionSnapshot } from '@/utils/auth';
import type { GenerationRequest } from './api';

type TextRequest = GenerationRequest & { capability: 'text' };

interface StreamMetadata {
  provider_key?: string;
  model_key?: string;
}

async function postText(
  action: 'stream-text' | 'generate-text',
  payload: TextRequest,
  signal: AbortSignal
) {
  const session = getSessionSnapshot();
  if (!session.token) throw new Error('请登录后再生成文字。');

  const assertCurrent = () => {
    signal.throwIfAborted();
    if (getSessionSnapshot().generation !== session.generation)
      throw new Error('登录会话已改变。');
  };
  // Use the host's API base and bearer session without the Axios replay path.
  const response = await fetch(
    axios.getUri({ url: `/adminapi/v1/ai/catalog/${action}` }),
    {
      method: 'POST',
      headers: {
        'Accept':
          action === 'stream-text'
            ? 'text/event-stream, application/json'
            : 'application/json',
        'Authorization': `Bearer ${session.token}`,
        'Content-Type': 'application/json',
      },
      redirect: 'error',
      body: JSON.stringify(payload),
      signal,
    }
  );
  assertCurrent();
  return { response, assertCurrent };
}

function isJsonObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

async function readJson(response: Response): Promise<unknown> {
  if (response.headers.get('content-type')?.includes('application/json'))
    return response.json();
  return undefined;
}

function responseError(response: Response, body: unknown) {
  return new Error(
    (isJsonObject(body) && typeof body.msg === 'string' && body.msg) ||
      `服务未返回文字生成结果（HTTP ${response.status}）。`
  );
}

export async function generateText(payload: TextRequest, signal: AbortSignal) {
  const { response, assertCurrent } = await postText(
    'generate-text',
    payload,
    signal
  );
  const body = await readJson(response);
  assertCurrent();
  if (!response.ok || !isJsonObject(body) || body.code !== 20000)
    throw responseError(response, body);
  const result = isJsonObject(body.data) ? body.data.result : undefined;
  if (!isJsonObject(result) || typeof result.text !== 'string')
    throw new Error('服务未返回有效的文字生成结果。');
  return result.text;
}

export async function streamText(
  payload: TextRequest,
  signal: AbortSignal,
  append: (text: string) => void
): Promise<StreamMetadata> {
  const { response, assertCurrent } = await postText(
    'stream-text',
    payload,
    signal
  );
  const contentType = response.headers
    .get('content-type')
    ?.split(';')[0]
    .trim()
    .toLowerCase();
  if (!response.ok || contentType !== 'text/event-stream' || !response.body) {
    const body = await readJson(response);
    assertCurrent();
    throw responseError(response, body);
  }

  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  let lineTail = '';
  let trailingCR = false;
  let event = '';
  let data: string[] = [];
  const processLine = (line: string): StreamMetadata | undefined => {
    if (line) {
      const colon = line.indexOf(':');
      const field = colon === -1 ? line : line.slice(0, colon);
      const value = colon === -1 ? '' : line.slice(colon + 1).replace(/^ /, '');
      if (field === 'event') event = value;
      if (field === 'data') data.push(value);
      return undefined;
    }

    const type = event;
    const raw = data.length ? data.join('\n') : undefined;
    event = '';
    data = [];
    if (
      raw === undefined ||
      (type !== 'delta' && type !== 'done' && type !== 'error')
    ) {
      return undefined;
    }
    const eventPayload: unknown = JSON.parse(raw);
    if (!isJsonObject(eventPayload)) throw new Error('文字生成事件格式无效。');
    if (type === 'done') {
      return {
        provider_key:
          typeof eventPayload.provider_key === 'string'
            ? eventPayload.provider_key
            : undefined,
        model_key:
          typeof eventPayload.model_key === 'string'
            ? eventPayload.model_key
            : undefined,
      };
    }
    if (type === 'error') {
      throw new Error(
        typeof eventPayload.message === 'string' && eventPayload.message
          ? eventPayload.message
          : '文字生成失败。'
      );
    }
    if (typeof eventPayload.text !== 'string')
      throw new Error('文字生成片段格式无效。');
    append(eventPayload.text);
    return undefined;
  };

  try {
    const readLoop = async (): Promise<StreamMetadata> => {
      const chunk = await reader.read();
      assertCurrent();
      if (chunk.done) throw new Error('文字流在完成前断开。');
      let text = decoder.decode(chunk.value, { stream: true });
      if (text) {
        // A CRLF delimiter may span two chunks.
        if (trailingCR && text.startsWith('\n')) text = text.slice(1);
        trailingCR = text.endsWith('\r');
        const lines = (lineTail + text).split(/\r\n|\r|\n/);
        lineTail = lines.pop() ?? '';
        for (let i = 0; i < lines.length; i += 1) {
          const done = processLine(lines[i]);
          if (done) return done;
        }
      }
      return readLoop();
    };
    return await readLoop();
  } finally {
    // Abort can already have errored the reader. Keep the original outcome.
    reader.cancel().catch(() => undefined);
    reader.releaseLock();
  }
}
