/**
 * `turn.steered` says a message was handed to the running turn, not that the
 * turn has read it. The message shows in the queue until it is read and then
 * as the row the server writes where it landed; the frame itself adds no row
 * of its own, which could only be a mark without the user's words.
 */
import { describe, expect, it } from 'vitest'
import type { ProtocolEvent, SessionSnapshot } from '../../protocol/generated'
import { applyEvent, applySnapshot, createState, type SessionState } from '../reducer'

let seq = 0
const base = { sessionId: 's1', ts: 1, durable: true, turnId: 't1' } as const
const steered = (steerId: string): ProtocolEvent => ({ ...base, seq: ++seq, type: 'turn.steered', data: { steerId } })
function run(state: SessionState, events: ProtocolEvent[]): SessionState {
  for (const event of events) applyEvent(state, event)
  return state
}

describe('reducer: a steered message', () => {
  it('waits in the queue until it is read, then is a row with its own words', () => {
    const state = run(createState('s1'), [
      steered('st1'),
      { ...base, seq: ++seq, type: 'turn.queued', data: { queueId: 'q1', text: 'look at tests', position: 1 } },
    ])
    expect(state.items).toEqual([])
    expect(state.queue.map((entry) => entry.text)).toEqual(['look at tests'])

    run(state, [
      { ...base, seq: ++seq, type: 'message.created', data: { messageId: 'm1', role: 'user', kind: 'user', content: '↪ steered at step 2 · look at tests', uiOnly: true } },
      { ...base, seq: ++seq, type: 'turn.dequeued', data: { queueId: 'q1', text: 'look at tests', reason: 'sent' } },
    ])
    expect(state.items).toEqual([{ kind: 'notice', key: 'm1', level: 'info', content: '↪ steered at step 2 · look at tests' }])
    expect(state.queue).toEqual([])
  })

  it('names the newest one for the cue in the dock, until a fresh snapshot', () => {
    const state = run(createState('s1'), [steered('a'), steered('b')])
    expect(state.lastSteerId).toBe('b')
    applySnapshot(state, { sessionId: 's1', status: 'idle', lastSeq: 0, pendingAsks: [], queue: [], messages: [] } as SessionSnapshot)
    expect(state.lastSteerId).toBeNull()
  })
})
