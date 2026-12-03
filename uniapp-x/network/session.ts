import { computed, ref } from 'vue'
import { createPeanutClient } from './peanut'

const token = ref<string | null>(null)
let generation = 0

function replaceToken(next: string | null) {
  generation += 1
  token.value = next
}

export const hasSession = computed(() => token.value !== null)

export function beginSession(token: string) {
  replaceToken(token)
}

export function captureSession(request?: Parameters<typeof createPeanutClient>[1]) {
  const current = generation
  const client = createPeanutClient({
    accessToken: () => current === generation ? token.value : null,
    clear: (expected) => {
      if (current === generation && token.value === expected) replaceToken(null)
    },
  }, request)
  return {
    client,
    isCurrent: () => current === generation,
    end: () => {
      if (current === generation) replaceToken(null)
    },
  }
}
