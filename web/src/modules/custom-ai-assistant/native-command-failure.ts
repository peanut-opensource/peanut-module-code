import type { RejectionEvidence } from './request-recovery';

export default class NativeCommandFailure extends Error {
  constructor(message: string, readonly evidence: RejectionEvidence | null) {
    super(message);
    this.name = 'NativeCommandFailure';
  }
}
