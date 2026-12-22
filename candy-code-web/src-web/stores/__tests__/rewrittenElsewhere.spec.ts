import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { flush } from '../../__tests__/fakes'
import { Wire } from '../../components/grid/__tests__/harness'
import { useSessionStore } from '../session'

/**
 * A rewind, a clear and a compaction replace rows. The page that sent the
 * command learns it from the answer; another tab, or another person following
 * the session, only from `transcript.rewritten`.
 */
let wire: Wire

function snapshot(contents: string[], seq: number): Record<string, unknown> {
  return {
    reset: true,
    snapshot: {
      sessionId: 'sA', status: 'idle', lastSeq: seq, pendingAsks: [], queue: [],
      messages: contents.map((content, index) => ({ ref: index, id: `u${index}`, role: 'user', content })),
    },
    throughSeq: seq,
    pendingAsks: [],
  }
}

async function follow(contents: string[]) {
  const store = useSessionStore('sA')
  store.retain()
  await flush()
  wire.answer('session.subscribe', snapshot(contents, 0))
  await flush()
  return store
}

const shown = (store: ReturnType<typeof useSessionStore>) => store.state.items.map((item) => ('content' in item ? item.content : ''))

beforeEach(async () => {
  setActivePinia(createPinia())
  wire = await Wire.connect()
})

describe('a transcript another client rewrote', () => {
  it('is fetched again, whole', async () => {
    const store = await follow(['one', 'two'])
    wire.event('sA', 'transcript.rewritten', { reason: 'rewind' })
    await flush()

    const asked = wire.sent('session.subscribe')
    expect(asked).toHaveLength(2)
    expect(asked[1]?.params).not.toHaveProperty('afterSeq')
    wire.answer('session.subscribe', snapshot(['one'], 1))
    await flush()
    expect(shown(store)).toEqual(['one'])
  })

  it('is fetched once by the page whose own command rewrote it', async () => {
    const store = await follow(['one', 'two'])
    const rewound = store.rewindTo('u1')
    await flush()
    // The server announces before it answers.
    wire.event('sA', 'transcript.rewritten', { reason: 'rewind' })
    wire.answer('command.exec', { handled: true, effects: ['restore-checkpoint'], effectData: { draft: 'two' } })
    await flush()
    wire.answer('session.subscribe', snapshot(['one'], 1))
    await rewound
    expect(wire.sent('session.subscribe')).toHaveLength(2)
    expect(shown(store)).toEqual(['one'])
  })

  it('shows the share of the new window after a model switch', async () => {
    const store = await follow(['one'])
    wire.event('sA', 'turn.step', { step: 1, maxSteps: 4, context: { tokens: 50, window: 100 } }, false)
    expect(store.contextPct).toBe(50)
    wire.event('sA', 'context.changed', { reason: 'model', contextWindow: 200, contextWindowAssumed: true }, false)
    expect(store.contextPct).toBe(25)
    expect(store.state.contextWindowAssumed).toBe(true)
    wire.event('sA', 'context.changed', { reason: 'settle' }, false)
    expect(store.contextPct).toBe(25)
    wire.event('sA', 'context.changed', { reason: 'settle', contextTokens: 42, contextWindow: 200, contextWindowAssumed: false }, false)
    expect(store.state, 'a settled turn says how full it is').toMatchObject({ contextTokens: 42, contextWindow: 200, contextWindowAssumed: false })
  })
})
