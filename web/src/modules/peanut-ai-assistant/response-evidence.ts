import type { RejectionEvidence } from './request-recovery';

export default class ResponseEvidence {
  private last: RejectionEvidence | null = null;

  sent() {
    this.last = null;
  }

  start() {
    this.last = null;
  }

  capture(body: unknown, status: unknown) {
    this.last = null;
    if (
      typeof status !== 'number' ||
      status < 400 ||
      status >= 500 ||
      status === 401 ||
      !body ||
      typeof body !== 'object' ||
      Array.isArray(body)
    )
      return;
    const b = body as Record<string, unknown>;
    const { data } = b;
    if (
      !Number.isInteger(b.code) ||
      b.code !== status * 100 ||
      typeof b.msg !== 'string' ||
      !data ||
      typeof data !== 'object' ||
      Array.isArray(data)
    )
      return;
    const code = (data as Record<string, unknown>).error_code;
    if (
      typeof code !== 'string' ||
      !/^([A-Z][A-Z0-9]*_)+[A-Z0-9]+$/.test(code) ||
      /(UNKNOWN|BUSY|IN_PROGRESS|OUTCOME_UNCONFIRMED)/.test(code)
    )
      return;
    this.last = {
      httpStatus: status,
      apiCode: b.code as number,
      errorCode: code,
    };
  }

  rejection() {
    return this.last ? { ...this.last } : null;
  }
}
