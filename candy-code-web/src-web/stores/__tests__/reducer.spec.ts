import { describe, expect, it } from 'vitest'
import type { Events, PendingAsk, ProtocolEvent, ProtocolEventOf, SessionSnapshot } from '../../protocol/generated'
import { applyEvent, applyOlderPage, applyPendingAsks, applySnapshot, createState, itemsFromRow, stopText, type SessionState, type ToolItem } from '../reducer'

let seq = 0
/** Build one envelope whose `data` is checked against the event's schema (candy-code-web-STEP-05). */
function ev<E extends keyof Events>(type: E, data: Events[E], extra: Partial<ProtocolEventOf<E>> = {}): ProtocolEventOf<E> {
  return { sessionId: 's1', seq: ++seq, type, ts: 1, durable: true, turnId: 't1', data, ...extra }
}
/**
 * STEP-05 adjudicated residue: the only cast left in this fixture family, and
 * the only way a spec can build an envelope the typed union CANNOT express —
 * a forged event name or a malformed payload field. Both pins below hold
 * RUNTIME contracts (the reducer's fall-through, its deref guards) that exist
 * precisely because the wire is JSON a future server can widen; the union
 * types the honest spine, this builder is the dishonest edge.
 */
function poisonEnvelope(raw: Record<string, unknown>): ProtocolEvent {
  return raw as unknown as ProtocolEvent
}
function delta(text: string, offset: number, partId = 't1:text'): ProtocolEventOf<'assistant.delta'> {
  return { sessionId: 's1', type: 'assistant.delta', ts: 1, durable: false, turnId: 't1', data: { text, offset, partId } }
}
function run(state: SessionState, events: ProtocolEvent[]): SessionState {
  for (const event of events) applyEvent(state, event)
  return state
}
const tools = (state: SessionState): ToolItem[] => state.items.filter((i): i is ToolItem => i.kind === 'tool')

describe('reducer: replay idempotency', () => {
  it('upserts message rows by messageId, so a replayed event changes nothing', () => {
    const created = ev('message.created', { messageId: 'm1', role: 'user', kind: 'user', content: 'hi', checkpoint: true })
    const state = run(createState('s1'), [created, created])
    expect(state.items).toEqual([{ kind: 'user', key: 'm1', messageId: 'm1', content: 'hi', checkpoint: true }])
  })

  it('shows a command, its refusal and a shell result the same live as after a reload', () => {
    const rows = [
      { role: 'user', content: '/rewind --to x', uiOnly: true },
      { role: 'assistant', content: 'Nothing was rewound.', uiOnly: true, error: true },
      { role: 'user', content: '$ ls\nREADME.md' },
      { role: 'user', content: 'fix it', checkpoint: true },
    ]
    const live = run(createState('s1'), rows.map((row, n) => ev('message.created', { ...row, messageId: `m${n}`, kind: row.role })))
    expect(live.items.map((item) => [item.kind, 'checkpoint' in item && item.checkpoint, 'error' in item && item.error])).toEqual([
      ['notice', false, false],
      ['assistant', false, true],
      ['user', false, false],
      ['user', true, false],
    ])
    expect(rows.flatMap((row, n) => itemsFromRow({ ...row, id: `m${n}` }, n)).map((item) => ({ ...item, reasoning: undefined, lengthStopped: undefined, stepsTruncated: undefined })))
      .toEqual(live.items.map((item) => ({ ...item, reasoning: undefined, lengthStopped: undefined, stepsTruncated: undefined })))
  })

  it('pairs a tool finish with its start, and a replayed start does not reopen it', () => {
    const started = ev('tool.started', { toolCallId: 'c1', name: 'Bash', arguments: { command: 'ls' } })
    const finished = ev('tool.finished', { toolCallId: 'c1', name: 'Bash', isError: false, content: 'a.txt', durationMs: 12 })
    const state = run(createState('s1'), [started, finished, started, finished])
    expect(tools(state)).toHaveLength(1)
    expect(tools(state)[0]).toMatchObject({ status: 'done', content: 'a.txt', arguments: { command: 'ls' }, durationMs: 12 })
  })

  it('learns what a withheld call was when it finishes, live and after a snapshot of it waiting', () => {
    const finished = ev('tool.finished', { toolCallId: 'c1', name: 'Bash', isError: false, content: 'a.txt', arguments: { command: 'ls' } })
    const live = run(createState('s1'), [ev('tool.started', { toolCallId: 'c1', name: 'Bash', arguments: {}, withheld: true }), finished])
    expect(tools(live)[0]).toMatchObject({ status: 'done', arguments: { command: 'ls' } })

    const late = createState('s1')
    late.items = itemsFromRow({ id: 'm1', role: 'system', content: 'Bash', pendingToolCallId: 'c1', pendingToolName: 'Bash', pendingToolArguments: {} }, 0)
    run(late, [finished])
    expect(tools(late)).toHaveLength(1)
    expect(tools(late)[0]).toMatchObject({ arguments: { command: 'ls' }, description: undefined })
  })

  it('keeps call ids that repeat across turns apart', () => {
    const state = run(createState('s1'), [
      ev('tool.started', { toolCallId: 'echo_call_1', name: 'Bash', arguments: {} }, { turnId: 't1' }),
      ev('tool.finished', { toolCallId: 'echo_call_1', name: 'Bash', isError: false, content: 'one' }, { turnId: 't1' }),
      ev('tool.started', { toolCallId: 'echo_call_1', name: 'Bash', arguments: {} }, { turnId: 't2' }),
      ev('tool.finished', { toolCallId: 'echo_call_1', name: 'Bash', isError: false, content: 'two' }, { turnId: 't2' }),
    ])
    expect(tools(state).map((t) => t.content)).toEqual(['one', 'two'])
  })

  it('marks a refused call denied and a failed one error', () => {
    const state = run(createState('s1'), [
      ev('tool.finished', { toolCallId: 'a', name: 'Bash', isError: true, content: 'nope', denial: { kind: 'UserRejected', reason: 'no' } }),
      ev('tool.finished', { toolCallId: 'b', name: 'Read', isError: true, content: 'missing' }),
    ])
    expect(tools(state).map((t) => t.status)).toEqual(['denied', 'error'])
  })
})

describe('reducer: media refs (W6.3)', () => {
  const ref = { artifactId: 'crush-20261010-120000-1', kind: 'image' as const, path: '/srv/.candy-code/media/s1/crush-20261010-120000-1.png', bytes: 0, mime: 'image/png' }
  const second = { ...ref, artifactId: 'crush-20261010-120000-2', path: '/srv/.candy-code/media/s1/crush-20261010-120000-2.png' }

  it('lands the artifact refs and the truncation flag on the finished tool', () => {
    const state = run(createState('s1'), [
      ev('tool.started', { toolCallId: 'g1', name: 'GenerateImage', arguments: {} }),
      ev('tool.finished', { toolCallId: 'g1', name: 'GenerateImage', isError: false, content: 'done', media: [ref, second], mediaTruncated: true }),
    ])
    expect(tools(state)[0]).toMatchObject({ status: 'done', media: [ref, second], mediaTruncated: true })
  })

  it('a server that sends no media leaves the item exactly as before the field existed', () => {
    const finished = ev('tool.finished', { toolCallId: 'c1', name: 'Bash', isError: false, content: 'a.txt', durationMs: 12 })
    const state = run(createState('s1'), [ev('tool.started', { toolCallId: 'c1', name: 'Bash', arguments: {} }), finished])
    const item = tools(state)[0]
    expect(item?.media).toBeUndefined()
    expect(item?.mediaTruncated).toBeUndefined()
    // The compat law: an absent list is never fabricated into an empty one.
    expect(item).toEqual({
      kind: 'tool',
      key: 'tool:t1:c1',
      turnId: 't1',
      toolCallId: 'c1',
      name: 'Bash',
      arguments: {},
      description: undefined,
      status: 'done',
      content: 'a.txt',
      truncated: false,
      diff: undefined,
      durationMs: 12,
      denial: undefined,
      reasoning: undefined,
    })
  })

  it('a durable replay of a media-bearing finish yields the same single item', () => {
    const finished = ev('tool.finished', { toolCallId: 'g1', name: 'GenerateImage', isError: false, content: 'done', media: [ref] })
    const state = run(createState('s1'), [ev('tool.started', { toolCallId: 'g1', name: 'GenerateImage', arguments: {} }), finished, finished])
    expect(tools(state)).toHaveLength(1)
    expect(tools(state)[0]?.media).toEqual([ref])
    expect(tools(state)[0]?.mediaTruncated).toBeUndefined()
  })

  // W7 fold (R16(a)): the reload path. A snapshot row's finished call now
  // carries the same ref list the live event stamped (one server-side
  // builder), and hydration must land it on the ToolItem unchanged.
  it('a snapshot row carries its finished call media refs onto the item', () => {
    const [item] = itemsFromRow({
      role: 'assistant',
      content: 'saved',
      toolResults: [{ name: 'GenerateImage', result: 'ok', id: 'g1', media: [ref, second], mediaTruncated: true }],
    }, 0) as ToolItem[]
    expect(item).toMatchObject({ status: 'done', media: [ref, second], mediaTruncated: true })
  })

  it('a snapshot row without media fabricates nothing, and junk refs are refused', () => {
    const [plain] = itemsFromRow({ role: 'assistant', content: 'x', toolResults: [{ name: 'Bash', result: 'ok', id: 'c' }] }, 0) as ToolItem[]
    expect(plain?.media).toBeUndefined()
    expect(plain?.mediaTruncated).toBeUndefined()

    // A list of entries without an artifactId is not refs; treat it as absent
    // rather than handing MediaCard an object it cannot fetch by.
    const [junk] = itemsFromRow({
      role: 'assistant',
      content: 'x',
      toolResults: [{ name: 'Bash', result: 'ok', id: 'c', media: [{ nope: 1 }], mediaTruncated: 'yes' }],
    }, 0) as ToolItem[]
    expect(junk?.media).toBeUndefined()
    // The flag keeps the strict-true law: a non-true value stays undefined.
    expect(junk?.mediaTruncated).toBeUndefined()
  })
})

describe('reducer: live tool tail (WEB-4)', () => {
  const frame = (seq: number, tail: string, truncated = false): ProtocolEventOf<'tool.progress'> =>
    ev('tool.progress', { toolCallId: 'c1', name: 'Bash', seq, tail, truncated, tailBudget: 4096 }, { durable: false })

  it('replaces the tail wholesale and ignores a stale or out-of-order frame', () => {
    const state = run(createState('s1'), [ev('tool.started', { toolCallId: 'c1', name: 'Bash', arguments: {} }), frame(2, 'second'), frame(1, 'first')])
    expect(tools(state)[0]).toMatchObject({ status: 'running', progressTail: 'second', progressSeq: 2, progressTruncated: false })
  })

  it('clears with the finished row because tool.finished builds a fresh item', () => {
    const state = run(createState('s1'), [
      ev('tool.started', { toolCallId: 'c1', name: 'Bash', arguments: {} }),
      frame(1, 'working', true),
      ev('tool.finished', { toolCallId: 'c1', name: 'Bash', isError: false, content: 'done' }),
    ])
    expect(tools(state)[0]).toMatchObject({ status: 'done', content: 'done' })
    expect(tools(state)[0]?.progressTail).toBeUndefined()
    expect(tools(state)[0]?.progressSeq).toBeUndefined()
  })

  it('drops a frame whose call never started — the tail is paint, not a row', () => {
    const state = run(createState('s1'), [ev('tool.progress', { toolCallId: 'ghost', name: 'Bash', seq: 1, tail: 'x', truncated: false, tailBudget: 4096 }, { durable: false })])
    expect(tools(state)).toHaveLength(0)
  })

  it('generates tool.progress as ephemeral session scope', async () => {
    const { EVENT_KINDS } = await import('../../protocol/generated')
    expect(EVENT_KINDS['tool.progress']).toEqual({ durable: false, scope: 'session' })
  })
})

describe('reducer: deltas', () => {
  it('appends a delta only at the byte offset the part holds; duplicates are dropped', () => {
    const state = run(createState('s1'), [delta('héllo', 0), delta('héllo', 0), delta(' you', 6)])
    expect(state.live?.text).toBe('héllo you')
    expect(state.live?.bytes).toBe(10)
    expect(state.live?.gap).toBe(false)
  })

  it('marks a gap and keeps streaming', () => {
    const state = run(createState('s1'), [delta('ab', 0), delta('ef', 4)])
    expect(state.live?.gap).toBe(true)
    expect(state.live?.text).toBe('abef')
  })

  it('assistant.completed replaces whatever streamed, repairing a dropped delta', () => {
    const state = run(createState('s1'), [
      delta('You', 0),
      delta('said', 4),
      ev('assistant.completed', { messageId: 'm2', content: 'You said', lengthStopped: false, stepsTruncated: false }),
    ])
    expect(state.live?.text).toBe('')
    expect(state.items).toEqual([expect.objectContaining({ kind: 'assistant', key: 'm2', content: 'You said' })])
  })

  it('freezes text streamed before a tool call into a step row above it', () => {
    const state = run(createState('s1'), [
      delta('Let me look.', 0),
      ev('tool.started', { toolCallId: 'c1', name: 'Read', arguments: { file_path: 'a' } }),
    ])
    expect(state.items.map((i) => i.kind)).toEqual(['assistant', 'tool'])
    expect(state.items[0]).toMatchObject({ content: 'Let me look.', step: true })
    expect(state.live?.text).toBe('')
  })

  it('a reply that repeats the step text replaces the step row', () => {
    const state = run(createState('s1'), [
      delta('Let me look.', 0),
      ev('tool.started', { toolCallId: 'c1', name: 'Read', arguments: {} }),
      ev('assistant.completed', { messageId: 'm3', content: 'Let me look. Done.', lengthStopped: false, stepsTruncated: false }),
    ])
    expect(state.items.map((i) => i.kind)).toEqual(['tool', 'assistant'])
  })
})

describe('reducer: turn, status, questions, queue', () => {
  it('follows a turn from start to end', () => {
    const state = run(createState('s1'), [
      ev('turn.started', { turnId: 't1' }),
      ev('turn.step', { step: 2, maxSteps: 8, context: { tokens: 5000, window: 100000 } }, { seq: undefined, durable: false }),
      ev('session.status', { status: 'busy' }),
    ])
    expect(state).toMatchObject({ status: 'busy', turnId: 't1', step: 2, maxSteps: 8, contextTokens: 5000, contextWindow: 100000 })
    run(state, [ev('turn.completed', { stopReason: 'end_turn' }), ev('session.status', { status: 'idle' })])
    expect(state.status).toBe('idle')
    expect(state.turnId).toBeNull()
    expect(state.items).toEqual([])
  })

  it('a cancelled turn interrupts its running tools and says so', () => {
    const state = run(createState('s1'), [
      ev('tool.started', { toolCallId: 'c1', name: 'Bash', arguments: {} }),
      ev('turn.completed', { stopReason: 'cancelled' }),
    ])
    expect(tools(state)[0]?.status).toBe('interrupted')
    expect(state.items[1]).toMatchObject({ kind: 'notice', content: 'Turn cancelled.' })
  })

  it('keeps what a failed provider call asks of the reader, live and after a reload', () => {
    const live = run(createState('s1'), [ev('turn.completed', { stopReason: 'error', error: 'HTTP 401: no such key', errorKind: 'access' })])
    expect(live.items[0]).toMatchObject({ kind: 'notice', level: 'error', content: 'Turn failed: HTTP 401: no such key', errorKind: 'access' })
    const row = { role: 'assistant', content: '_[error: HTTP 429]_', error: true, uiOnly: true }
    expect(itemsFromRow({ ...row, errorKind: 'busy' }, 0)[0]).toMatchObject({ errorKind: 'busy' })
    // A newer server may name a kind this page has no advice for.
    expect(itemsFromRow({ ...row, errorKind: 'quota' }, 0)[0]).toMatchObject({ errorKind: undefined })
  })

  it('adds and removes questions by askId', () => {
    const ask: PendingAsk = { askId: 'a1', toolCallId: 'c1', tool: 'Bash', arguments: {}, options: ['once', 'always', 'reject'] }
    const state = run(createState('s1'), [ev('permission.requested', ask), ev('permission.requested', ask)])
    expect(state.asks).toHaveLength(1)
    run(state, [ev('permission.resolved', { askId: 'a1', reply: 'once' })])
    expect(state.asks).toHaveLength(0)
  })

  it('tracks the queue', () => {
    const state = run(createState('s1'), [
      ev('turn.queued', { queueId: 'q1', text: 'next', position: 1 }),
      ev('turn.queued', { queueId: 'q1', text: 'next', position: 1 }),
    ])
    expect(state.queue).toHaveLength(1)
    run(state, [ev('turn.dequeued', { queueId: 'q1', reason: 'sent' })])
    expect(state.queue).toHaveLength(0)
  })

  it('ignores event types it does not know (additive protocol)', () => {
    const state = run(createState('s1'), [poisonEnvelope({ sessionId: 's1', seq: ++seq, type: 'something.new', ts: 1, durable: true, turnId: 't1', data: { x: 1 } })])
    expect(state).toEqual(createState('s1'))
  })
})

describe('reducer: snapshot', () => {
  it('maps saved rows to items, hiding harness rows', () => {
    const snapshot: SessionSnapshot = {
      sessionId: 's1',
      status: 'waiting_permission',
      lastSeq: 9,
      pendingAsks: [],
      queue: [{ queueId: 'q', text: 'later', position: 1 }],
      permissionMode: 'plan',
      messages: [
        { role: 'user', content: 'run ls' },
        { role: 'assistant', content: '', toolCalls: [{ name: 'Bash' }], userVisible: false },
        { role: 'assistant', content: 'a.txt', toolResults: [{ name: 'Bash', result: 'a.txt', error: null, id: 'c1', diff: null, durationMs: 4, arguments: { command: 'ls' }, denial: null }] },
        { role: 'system', content: 'Bash(command: "rm")', pendingToolCallId: 'c2', pendingToolName: 'Bash', pendingToolArguments: { command: 'rm' } },
        { role: 'assistant', content: 'Done.', reasoning: 'thinking' },
      ],
    }
    const state = createState('s1')
    applySnapshot(state, snapshot)
    expect(state.items.map((i) => i.kind)).toEqual(['user', 'tool', 'tool', 'assistant'])
    expect(tools(state).map((t) => t.status)).toEqual(['done', 'running'])
    expect(state.items[3]).toMatchObject({ content: 'Done.', reasoning: 'thinking' })
    expect(state).toMatchObject({ status: 'waiting_permission', permissionMode: 'plan' })
    expect(state.queue).toHaveLength(1)
  })

  it('carries the unpriced lower-bound bit from the snapshot, defensively', () => {
    const base: SessionSnapshot = {
      sessionId: 's1', status: 'idle', lastSeq: 0, pendingAsks: [], queue: [],
      messages: [], spentUsd: 3.25,
    }
    // Wire truth (SES-1, key flip 2026-10-23): the server sends
    // `spendUnpriced` only when set — absent is priced.
    const absent = createState('s1')
    applySnapshot(absent, base)
    expect(absent.unpriced).toBe(false)
    // Present and true: unpriced — and a later priced snapshot clears it.
    const flagged = createState('s1')
    applySnapshot(flagged, { ...base, spendUnpriced: true } as SessionSnapshot)
    expect(flagged.unpriced).toBe(true)
    expect(flagged.spentUsd).toBe(3.25)
    applySnapshot(flagged, base)
    expect(flagged.unpriced).toBe(false)
    // The key no server ever emitted (the fabricated fixture this pin
    // replaces) must NOT light the bit: the reader follows the wire, not
    // memory. Reverting the key above reddens exactly this leg.
    const legacy = createState('s1')
    applySnapshot(legacy, { ...base, unpricedModel: true } as SessionSnapshot)
    expect(legacy.unpriced).toBe(false)
  })

  // C-SES-2.c: the ≥ badge must not wait for the next snapshot — the
  // per-call usage frame names its unpriced model, and the reducer reads it.
  it('takes the cap and the newest cache share from the snapshot, and the share from each reply after', () => {
    const state = createState('s1')
    applySnapshot(state, {
      sessionId: 's1', status: 'idle', lastSeq: 0, pendingAsks: [], queue: [], spendCapUsd: 5,
      messages: [
        { role: 'assistant', content: 'a', createdAt: 100, usage: { totalTokens: 100, inputTokens: 10, cacheReadTokens: 90 } },
        { role: 'assistant', content: 'b', createdAt: 200, usage: { totalTokens: 100, inputTokens: 50, cacheReadTokens: 50 } },
        { role: 'assistant', content: 'c', createdAt: 300, usage: { totalTokens: 100 } },
      ],
    })
    expect(state).toMatchObject({ spendCapUsd: 5, cache: { share: 50, at: 200_000 } })

    run(state, [
      ev('usage.updated', { step: 1, turnUsage: { totalTokens: 10, inputTokens: 1, cacheReadTokens: 3 } }, { ts: 400_000 }),
      ev('turn.completed', { stopReason: 'end_turn' }),
    ])
    expect(state.cache).toEqual({ share: 75, at: 400_000 })
  })

  it('latches the unpriced badge from a mid-turn usage frame', () => {
    const priced = run(createState('s1'), [
      ev('usage.updated', { step: 1, turnUsage: { totalTokens: 10, costUsd: 0.25, unpricedModel: null } }),
    ])
    expect(priced.turnUsage).toMatchObject({ costUsd: 0.25 })
    expect(priced.unpriced, 'a priced frame is not the lower bound').toBe(false)

    const unpriced = run(createState('s1'), [
      ev('usage.updated', { step: 1, turnUsage: { totalTokens: 10, costUsd: 0, unpricedModel: 'mystery-9' } }),
    ])
    expect(unpriced.unpriced, 'an unpriced frame lights the badge mid-turn').toBe(true)

    const latched = run(unpriced, [
      ev('usage.updated', { step: 2, turnUsage: { totalTokens: 12, costUsd: 0.1, unpricedModel: null } }),
    ])
    expect(latched.unpriced, 'a later priced frame never un-says the blindness already billed').toBe(true)

    const keyless = run(createState('s1'), [ev('usage.updated', { step: 1, turnUsage: { totalTokens: 5, costUsd: 0.2 } })])
    expect(keyless.unpriced, 'a frame that names no model is priced, absent stays absent').toBe(false)
  })

  it('RESET nulls the turn-scoped five when the snapshot does not name them (candy-code-web-011)', () => {
    const state = run(createState('s1'), [
      ev('turn.started', { turnId: 't1' }),
      ev('turn.step', { step: 2, maxSteps: 8, context: { tokens: 50000, window: 100000 } }, { seq: undefined, durable: false }),
      ev('turn.completed', { stopReason: 'cancelled' }),
    ])
    expect(state).toMatchObject({ step: 2, maxSteps: 8, contextTokens: 50000, contextWindow: 100000 })
    expect(state.lastStop).toEqual({ stopReason: 'cancelled' })
    expect(state.items.some((item) => item.kind === 'notice' && item.content === 'Turn cancelled.'), 'the stop notice rides the transcript').toBe(true)

    applySnapshot(state, { sessionId: 's1', status: 'idle', lastSeq: 9, pendingAsks: [], queue: [], messages: [] })
    expect(
      { step: state.step, maxSteps: state.maxSteps, contextTokens: state.contextTokens, contextWindow: state.contextWindow, lastStop: state.lastStop },
      'a RESET returns the turn-scoped five to their createState defaults — dropping any one nulling reddens exactly its leg',
    ).toEqual({ step: 0, maxSteps: 0, contextTokens: null, contextWindow: null, lastStop: null })
    expect(state.items, 'the stop notice a contradicting snapshot disproves is gone with the replaced transcript').toEqual([])

    run(state, [
      ev('turn.started', { turnId: 't2' }),
      ev('turn.step', { step: 1, maxSteps: 4, context: { tokens: 10, window: 20 } }, { seq: undefined, durable: false }),
    ])
    expect(state, 'turn events re-seed what RESET cleared').toMatchObject({ step: 1, maxSteps: 4, contextTokens: 10, contextWindow: 20 })
  })

  it('a snapshot taken mid-turn fills the meter and the reply so far, and the next delta continues it', () => {
    const state = createState('s1')
    applySnapshot(state, {
      sessionId: 's1', status: 'busy', turnId: 't1', lastSeq: 9, pendingAsks: [], queue: [], messages: [],
      contextTokens: 5000, contextWindow: 100000, contextWindowAssumed: true, step: 3, maxSteps: 40, turnStartedAt: 1700,
      live: { partId: 't1:text', offset: 6, text: ' ü' },
    })
    expect(state).toMatchObject({ contextTokens: 5000, contextWindow: 100000, contextWindowAssumed: true, step: 3, maxSteps: 40, turnStartedAt: 1700 })
    run(state, [ev('assistant.delta', { partId: 't1:text', offset: 9, text: ' now' }, { seq: undefined, durable: false })])
    expect(state.live).toEqual({ partId: 't1:text', bytes: 13, text: ' ü now', gap: false })

    applySnapshot(state, { sessionId: 's1', status: 'busy', lastSeq: 9, pendingAsks: [], queue: [], messages: [], live: { partId: 't1:text', offset: 99, text: 'end', truncated: true } })
    expect(state.live?.gap, 'a start too long to carry is shown as a gap').toBe(true)
  })

  it('a snapshot taken mid-turn shows what following the turn would have', () => {
    const prompt = { ref: 1, id: 'u1', role: 'user', content: 'go' }
    const call = { ref: 2, id: 'r2', role: 'system', content: '', pendingToolCallId: 'c1', pendingToolName: 'Grep', pendingToolArguments: { pattern: 'x' } }
    const base = { sessionId: 's1', status: 'busy' as const, turnId: 't1', lastSeq: 9, pendingAsks: [], queue: [] }
    const deltas = { seq: undefined, durable: false }

    const following = createState('s1')
    applySnapshot(following, { ...base, messages: [prompt] })
    run(following, [
      ev('reasoning.delta', { partId: 't1:reasoning', offset: 0, text: 'Where is it?' }, deltas),
      ev('assistant.delta', { partId: 't1:text', offset: 0, text: 'Ich prüfe. ' }, deltas),
      ev('tool.started', { toolCallId: 'c1', name: 'Grep', arguments: { pattern: 'x' } }),
      ev('reasoning.delta', { partId: 't1:reasoning', offset: 12, text: 'Found it.' }, deltas),
      ev('assistant.delta', { partId: 't1:text', offset: 12, text: 'There ' }, deltas),
    ])
    const reloaded = createState('s1')
    applySnapshot(reloaded, {
      ...base, messages: [prompt, call],
      steps: [{ toolCallId: 'gone', offset: 0, text: 'On an older page.', reasoning: '' }, { toolCallId: 'c1', offset: 0, text: 'Ich prüfe. ', reasoning: 'Where is it?' }],
      live: { partId: 't1:text', offset: 12, text: 'There ' },
      reasoning: { partId: 't1:reasoning', offset: 12, text: 'Found it.' },
    })
    const shown = (state: typeof reloaded): unknown => [state.live, state.reasoning, state.items.map((item) => [item.kind, item.content || undefined, item.kind === 'tool' ? item.reasoning : undefined])]
    expect(shown(reloaded)).toEqual(shown(following))
    expect(reloaded.items[1]).toEqual(following.items[1])

    // The reply that repeats the step's text takes its row, after a reload too.
    run(reloaded, [ev('assistant.completed', { messageId: 'a1', content: 'Ich prüfe. There it is.', lengthStopped: false, stepsTruncated: false }, { turnId: 't1' })])
    expect(reloaded.items.map((item) => item.kind)).toEqual(['user', 'tool', 'assistant'])
  })

  it('a refused row keeps its denial', () => {
    const [item] = itemsFromRow({ role: 'assistant', content: 'x', toolResults: [{ name: 'Write', result: '', error: 'refused', id: 'c', denial: 'UserRejected' }] }, 0)
    expect(item).toMatchObject({ kind: 'tool', status: 'denied', denial: { kind: 'UserRejected', reason: 'refused' } })
  })

  it('open questions from a (re)subscribe are authoritative', () => {
    const state = createState('s1')
    applyPendingAsks(state, [{ askId: 'a', toolCallId: 'c', tool: 'Bash', arguments: {}, options: ['once'] }])
    expect(state.status).toBe('waiting_permission')
    expect(state.asks).toHaveLength(1)
  })
})

describe('reducer: stopText', () => {
  it('names the loop guard instead of echoing the raw reason (ISS-113)', () => {
    expect(stopText('loop_guard')).toBe('Turn stopped: the loop guard cut a repeating tool call.')
    expect(stopText('loop_guard')).not.toContain('(loop_guard)')
  })

  it('keeps the generic row only for unrecognised reasons', () => {
    expect(stopText('mystery_reason')).toBe('Turn ended (mystery_reason).')
  })
})

/**
 * CW-DBA-17 (reviews-1103): applyOlderPage deduped by taking the FIRST
 * key segment of every held item — but tool cards minted by events are
 * keyed `tool:<turn>:<callId>`, so the set collapsed toward literal
 * prefixes ('tool') and any page row whose id equalled one of those
 * prefixes was falsely reported as already shown. The law is now: one
 * place derives keys (itemsFromRow) and dedupe compares FULL keys.
 */
describe('older-page dedupe compares full item keys (CW-DBA-17)', () => {
  const page = (rows: Record<string, unknown>[]): SessionSnapshot =>
    ({ sessionId: 's1', status: 'idle', lastSeq: 9, pendingAsks: [], queue: [], messages: rows })

  it('a row whose id collides with a tool-card first segment still pages in', () => {
    const state = run(createState('s1'), [ev('tool.started', { toolCallId: 'c1', name: 'Bash', arguments: {} })])
    expect(state.items.map((item) => item.key)).toEqual(['tool:t1:c1'])

    const fetched = applyOlderPage(state, page([{ id: 'tool', role: 'assistant', content: 'a row literally named tool' }]), 0)
    expect(fetched).toBe(1)
    expect(state.items.map((item) => item.key)).toContain('tool')
  })

  it('the same tool row across a shifted page boundary adds no second card', () => {
    const state = createState('s1')
    const row = { id: 'abc', role: 'assistant', toolResults: [{ id: 'c1', name: 'Bash', result: 'ok', arguments: {} }] }
    expect(applyOlderPage(state, page([row]), 0)).toBe(1)
    expect(applyOlderPage(state, page([row]), 0)).toBe(0)
    expect(state.items).toHaveLength(1)
  })

  it('a plain row already present by id is still skipped, both ways', () => {
    const state = createState('s1')
    const row = { id: 'n7', role: 'system', content: 'note' }
    expect(applyOlderPage(state, page([row]), 0)).toBe(1)
    expect(applyOlderPage(state, page([row]), 0)).toBe(0)
    expect(state.items).toHaveLength(1)
  })
})

/**
 * CW-1 reducer half (reviews-1103): the assistant.completed fold read
 * data.content.includes() — a non-string content (the wire is untyped
 * after the cast) threw straight through the reducer and out the event
 * spine. The deref is guarded; a malformed reply still lands by its key.
 */
describe('assistant.completed content deref is guarded (CW-1)', () => {
  it('a non-string content neither crashes the fold nor skips the upsert', () => {
    const state = run(createState('s1'), [poisonEnvelope({ sessionId: 's1', seq: ++seq, type: 'assistant.completed', ts: 1, durable: true, turnId: 't1', data: { messageId: 'm9', content: 123 } })])
    expect(state.items.map((item) => item.key)).toContain('m9')
  })
})
