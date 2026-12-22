import { computed, onBeforeUnmount, watch, type ComputedRef } from 'vue'
import { useAgentsStore, type RunTarget, type RunTranscript } from '../../stores/agents/agents'

/** How often a transcript is re-read while what writes it works. */
const POLL_MS = 1500

/**
 * How often one that ended is read again for what became of a message it was
 * sent: the server looks for unread ones after the end, and writes there.
 */
export const READS_AFTER_END = 8

/**
 * The transcript of $target, read from its start and followed while $live, or
 * while a continuation asked for here writes in it; one more read has its last
 * words. A message still waiting at the end is followed until the transcript
 * says what became of it, and counts as not delivered when it never does.
 * Nothing is read of one that keeps none.
 */
export function useFollowedTranscript(sessionId: () => string, target: () => RunTarget, live: () => boolean, kept: () => boolean = () => true): ComputedRef<RunTranscript> {
  const agents = useAgentsStore()
  let timer: ReturnType<typeof setInterval> | null = null

  function stop(): void {
    if (timer !== null) clearInterval(timer)
    timer = null
  }

  async function read(fresh = false): Promise<void> {
    if (kept()) await agents.loadTranscript(sessionId(), target(), fresh)
  }

  let release = (): void => {}
  watch(() => `${sessionId()}/${JSON.stringify(target())}/${kept()}`, () => {
    const left = release
    release = agents.viewTranscript(sessionId(), target())
    left()
    void read(true)
  }, { immediate: true })
  const view = computed(() => agents.transcript(sessionId(), target()))
  const writes = computed(() => live() || view.value.continuedUntil !== null)
  watch(writes, (running) => {
    stop()
    if (running) timer = setInterval(() => void read(), POLL_MS)
    else void read()
  }, { immediate: true })

  let settling: ReturnType<typeof setInterval> | null = null
  function stopSettling(): void {
    if (settling !== null) clearInterval(settling)
    settling = null
  }
  const unsettled = computed(() => !writes.value && view.value.pending.some((message) => message.status === 'queued'))
  watch(() => (unsettled.value ? `${sessionId()}/${JSON.stringify(target())}` : null), (waits) => {
    stopSettling()
    if (waits === null) return
    const [session, run] = [sessionId(), target()]
    let reads = 0
    const settle = async (): Promise<void> => {
      await read()
      // A read that failed, or is under way, says nothing.
      const { error, loading } = agents.transcript(session, run)
      if (settling !== own || error !== null || loading || ++reads < READS_AFTER_END) return
      stopSettling()
      agents.giveUpUnread(session, run)
    }
    const own = setInterval(() => void settle(), POLL_MS)
    settling = own
  }, { immediate: true })
  onBeforeUnmount(() => {
    stop()
    stopSettling()
    release()
  })

  return view
}
