import type { EventEnvelope, MethodResult } from '../protocol/generated'

export interface SentMessage {
  /** Its idempotencyKey: what the server is asked for it by. */
  key: string
  text: string
  /** Whether pictures or documents went with it: those are not kept here. */
  files: boolean
}

/**
 * The messages of this page the server took and has not begun to answer: they
 * wait in its memory alone, so a server that goes away takes them along.
 */
export function sentMessages() {
  const waiting = new Map<string, SentMessage>()

  return {
    admitted(result: MethodResult<'session.send'>, message: SentMessage): void {
      if (result.admitted === 'pending' || result.queueId !== undefined) waiting.set(result.queueId ?? message.key, message)
    },

    /** One taken out of the queue by hand is wanted no more; one that went out is in the transcript when its turn starts. */
    hear(envelope: EventEnvelope): void {
      if (envelope.type === 'turn.dequeued') {
        const id = String(envelope.data.queueId)
        const message = waiting.get(id)
        waiting.delete(id)
        if (message !== undefined && envelope.data.reason === 'sent') waiting.set(message.key, message)
      } else if (envelope.type === 'turn.started') {
        for (const [id, message] of waiting) if (id === message.key) waiting.delete(id)
      }
    },

    /** Hand them over, to ask a restarted server about them. */
    take(): SentMessage[] {
      const taken = [...waiting.values()]
      waiting.clear()
      return taken
    },
  }
}
