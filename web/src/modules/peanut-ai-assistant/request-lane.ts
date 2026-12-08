export default class RequestLane {
  private sequence = 0;

  private controller: AbortController | null = null;

  private readonly currentGeneration: () => number;

  constructor(currentGeneration: () => number) {
    this.currentGeneration = currentGeneration;
  }

  start() {
    this.controller?.abort();
    this.controller = new AbortController();
    this.sequence += 1;
    return {
      sequence: this.sequence,
      signal: this.controller.signal,
      generation: this.currentGeneration(),
    };
  }

  current(ticket: {
    sequence: number;
    signal: AbortSignal;
    generation: number;
  }) {
    return (
      ticket.sequence === this.sequence &&
      !ticket.signal.aborted &&
      ticket.generation === this.currentGeneration()
    );
  }

  cancel() {
    this.sequence += 1;
    this.controller?.abort();
    this.controller = null;
  }
}
