import { computed, onBeforeUnmount, watch, type ComputedRef } from 'vue'
import { useAgentsStore, type RunTarget, type RunTranscript } from '../../stores/agents/agents'

/** How often a transcript is re-read while what writes it works. */
const POLL_MS = 1500

/**
 * The transcript of $target, read from its start and followed while $live, or
 * while a continuation asked for here writes in it; one more read has its last
 * words. Nothing is read of one that keeps none.
 */
export function useFollowedTranscript(sessionId: () => string, target: () => RunTarget, live: () => boolean, kept: () => boolean = () => true): ComputedRef<RunTranscript> {
  const agents = useAgentsStore()
  let timer: ReturnType<typeof setInterval> | null = null

  function stop(): void {
    if (timer !== null) clearInterval(timer)
    timer = null
  }

  function read(fresh = false): void {
    if (kept()) void agents.loadTranscript(sessionId(), target(), fresh)
  }

  watch(() => `${sessionId()}/${JSON.stringify(target())}/${kept()}`, () => read(true), { immediate: true })
  const view = computed(() => agents.transcript(sessionId(), target()))
  watch(() => live() || view.value.continuedUntil !== null, (running) => {
    stop()
    if (running) timer = setInterval(read, POLL_MS)
    else read()
  }, { immediate: true })
  onBeforeUnmount(stop)

  return view
}
