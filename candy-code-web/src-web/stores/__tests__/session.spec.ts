import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { effectScope, type EffectScope } from 'vue'
import { FakeSocket, FakeTimers, flush, helloResult } from '../../__tests__/fakes'
import { Backoff } from '../../protocol/reconnect'
import { provideClientAction } from '../../lib/clientActions'
import { useApprovalsStore } from '../approvals'
import { useConnectionStore } from '../connection'
import { useSessionStore, type CommandInfo } from '../session'
import { useSessionsStore } from '../sessions'

let sockets: FakeSocket[]
let timers: FakeTimers

function socket(): FakeSocket {
  const last = sockets[sockets.length - 1]
  if (!last) throw new Error('no socket')
  return last
}

/** The frames sent with $method, newest last. */
function sent(method: string): Record<string, unknown>[] {
  return socket().sent.filter((frame) => frame.method === method)
}

async function connect(hello: Record<string, unknown> = {}): Promise<ReturnType<typeof useConnectionStore>> {
  const connection = useConnectionStore()
  connection.configure({
    connectUrl: async () => 'ws://x/ws?ticket=t',
    socket: (url, protocols) => {
      const created = new FakeSocket(url, protocols)
      sockets.push(created)
      return created
    },
    timers,
    backoff: new Backoff({ random: () => 0.5 }),
  }, (fn) => fn())
  useSessionsStore()
  useApprovalsStore()
  connection.start()
  await flush()
  socket().open()
  socket().answer(helloResult(hello), 'hello')
  return connection
}

function answer(method: string, result: unknown): void {
  const frame = sent(method).pop()
  if (!frame) throw new Error(`no ${method} sent`)
  socket().answer(result, frame.id)
}

let seq = 0
function event(type: string, data: Record<string, unknown>, durable = true): void {
  socket().event({ sessionId: 's1', ...(durable ? { seq: ++seq } : {}), type, ts: 1, durable, turnId: 't1', data })
}

// M-22 fixture: the success-shaped saved notice (SavedRules::append via
// chat.permission.persisted) names the config the grant landed in.
const SAVED = 'Allowed "Bash" anywhere inside this project — saved to your user config (~/.candy-code/config.json)'

beforeEach(() => {
  setActivePinia(createPinia())
  sockets = []
  timers = new FakeTimers()
  seq = 0
})

describe('session store', () => {
  it('subscribes from a snapshot, then applies the live events in seq order', async () => {
    const connection = await connect()
    expect(connection.status).toBe('connected')
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    // ccweb-parity-001: the no-cursor form carries the ISS-058 page cap.
    expect(sent('session.subscribe').pop()?.params).toEqual({ sessionId: 's1', snapshotLimit: 500 })

    // An event that races ahead of the subscribe answer is held, then applied.
    seq = 3
    event('message.created', { messageId: 'm4', role: 'user', kind: 'user', content: 'late' })
    answer('session.subscribe', {
      reset: true,
      throughSeq: 3,
      pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 3, pendingAsks: [], queue: [], messages: [{ role: 'user', content: 'first' }] },
    })
    await subscribed
    expect(session.phase).toBe('live')
    expect(session.state.items.map((i) => i.kind === 'user' && i.content)).toEqual(['first', 'late'])

    // A replayed duplicate is dropped by the cursor.
    seq = 3
    event('message.created', { messageId: 'm4', role: 'user', kind: 'user', content: 'late' })
    expect(session.state.items).toHaveLength(2)
  })

  it('resumes from its cursor after a reconnect', async () => {
    await connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    answer('session.subscribe', {
      reset: true, throughSeq: 7, pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 7, pendingAsks: [], queue: [], messages: [] },
    })
    await subscribed

    socket().drop()
    timers.advance(500)
    await flush()
    socket().open()
    const hello = socket().last()
    expect((hello.params as Record<string, unknown>).resume).toEqual({ s1: 7 })
    socket().answer(helloResult({ resumed: { s1: { fromSeq: 8, throughSeq: 8, pendingAsks: [] } } }), 'hello')
    seq = 7
    event('message.created', { messageId: 'm8', role: 'user', kind: 'user', content: 'missed' })
    expect(session.state.items).toEqual([expect.objectContaining({ content: 'missed' })])
  })

  // ccweb-parity-001: the AFTERSEQ subscribe form carries the page cap too.
  // A resumed session whose hello answer comes back an error re-subscribes
  // from its cursor; when the log cannot serve that cursor the server answers
  // reset:true with a snapshot — unpaged, a fat transcript outgrew the server
  // frame and Dispatcher::answer replaced it with too_large, so this retry
  // was the second doomed route to a bricked tab. Mutation: dropping
  // snapshotLimit from the subscribe params reddens this pin and the
  // no-cursor pins above together with it.
  it('re-subscribes from the cursor with the page cap when the resume is refused', async () => {
    await connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    answer('session.subscribe', {
      reset: true, throughSeq: 7, pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 7, pendingAsks: [], queue: [], messages: [] },
    })
    await subscribed

    socket().drop()
    timers.advance(500)
    await flush()
    socket().open()
    socket().answer(helloResult({ resumed: { s1: { error: 'session_not_found' } } }), 'hello')
    await flush()

    const frame = sent('session.subscribe').pop()
    expect(frame?.params).toEqual({ sessionId: 's1', afterSeq: 7, snapshotLimit: 500 })
    answer('session.subscribe', {
      reset: true, throughSeq: 7, pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 7, pendingAsks: [], queue: [], messages: [] },
    })
  })

  it('routes a server-side built-in through command.exec, and a file or skill row as a prompt', async () => {
    await connect()
    const session = useSessionStore('s1')
    session.commands = [
      { name: 'clear', source: 'builtin', runsIn: 'server' },
      { name: 'review', source: 'file', runsIn: 'server' },
      { name: 'shipit', source: 'skill', runsIn: 'server' },
    ]
    void session.send('/clear')
    expect(sent('command.exec').pop()?.params).toMatchObject({ sessionId: 's1', name: 'clear' })
    expect(sent('command.exec').pop()?.params).not.toHaveProperty('args')
    void session.send('/review src/')
    expect(sent('session.send').pop()?.params).toMatchObject({ text: '/review src/' })
    // C-WEB-2.d: a skill row is the typed text going over `session.send` —
    // the host rewrites it through the slash gate. A listed skill name must
    // NEVER reach `command.exec`, so a spoofed row can no more become an
    // exec target than the server's own list admits it.
    void session.send('/shipit now')
    expect(sent('session.send').pop()?.params).toMatchObject({ text: '/shipit now' })
    expect(sent('command.exec').some((r) => (r.params as Record<string, unknown>).name === 'shipit')).toBe(false)
    void session.send('hello')
    expect(sent('session.send').pop()?.params).toMatchObject({ sessionId: 's1', text: 'hello' })
  })

  /** Answers the last command.exec with a refusal of $kind. */
  function refuse(kind: string, data: Record<string, unknown> = {}): void {
    socket().fail(-32030, kind, 'no', sent('command.exec').pop()?.id, data)
  }

  describe('a command the page answers', () => {
    const rows: CommandInfo[] = [
      { name: 'model', source: 'builtin', runsIn: 'server', action: 'pick-model' },
      { name: 'theme', source: 'builtin', runsIn: 'client', action: 'change-theme' },
      { name: 'exit', aliases: ['quit'], source: 'builtin', runsIn: 'client', instead: 'Close this page.' },
      { name: 'context', aliases: ['tokens'], source: 'builtin', runsIn: 'server' },
      { name: 'help', source: 'builtin', runsIn: 'server' },
    ]
    let scope: EffectScope
    const seen: [string, string][] = []

    beforeEach(() => {
      seen.length = 0
      scope = effectScope()
      scope.run(() => {
        for (const action of ['pick-model', 'change-theme'] as const) {
          provideClientAction(action, ({ args, sessionId }) => { seen.push([action, `${sessionId}:${args}`]); return `did ${action}` })
        }
      })
    })
    afterEach(() => scope.stop())

    it('does the bare command here, without asking the server', async () => {
      await connect()
      const session = useSessionStore('s1')
      session.commands = rows
      await session.send('/model')
      await session.send('/theme')
      expect(seen).toEqual([['pick-model', 's1:'], ['change-theme', 's1:']])
      expect(session.sendNotice).toBe('did change-theme')
      expect(sent('command.exec')).toHaveLength(0)
      expect(sent('session.send')).toHaveLength(0)
    })

    it('lets the server take the form with arguments, and does what it hands back', async () => {
      await connect()
      const session = useSessionStore('s1')
      session.commands = rows
      void session.send('/model gpt')
      expect(sent('command.exec').pop()?.params).toMatchObject({ sessionId: 's1', name: 'model', args: 'gpt' })
      const theme = session.send('/theme dracula')
      refuse('ui_only', { action: 'change-theme' })
      await theme
      expect(seen).toEqual([['change-theme', 's1:dracula']])
    })

    it('does with its argument what the server has no part in', async () => {
      await connect({ principal: { kind: 'viewer', scopes: ['read'] } })
      const session = useSessionStore('s1')
      session.commands = [
        { name: 'theme', source: 'builtin', runsIn: 'client', scope: 'read', action: 'change-theme' },
        { name: 'model', source: 'builtin', runsIn: 'server', scope: 'write', action: 'pick-model' },
      ]
      await session.send('/theme dracula')
      expect(seen, 'a viewer may not send it to the server').toEqual([['change-theme', 's1:dracula']])
      expect(sent('command.exec')).toHaveLength(0)
      void session.send('/model gpt').catch(() => undefined)
      expect(sent('command.exec'), 'the server says no').toHaveLength(1)
    })

    it('does a command that is not typed in the terminal here, whatever follows its name', async () => {
      await connect()
      const session = useSessionStore('s1')
      session.commands = [{ name: 'docs', source: 'builtin', runsIn: 'client', scope: 'read', slash: false, action: 'change-theme' }]
      await session.send('/docs hooks')
      expect(seen).toEqual([['change-theme', 's1:hooks']])
      expect(sent('command.exec')).toHaveLength(0)
    })

    it('says what to do instead of a command it cannot do, under every spelling', async () => {
      await connect()
      const session = useSessionStore('s1')
      session.commands = rows
      await expect(session.send('/exit')).rejects.toMatchObject({ kind: 'ui_only', message: 'Close this page.' })
      await expect(session.send('/quit')).rejects.toMatchObject({ message: 'Close this page.' })
      expect(sent('session.send')).toHaveLength(0)
      void session.send('/tokens')
      expect(sent('command.exec').pop()?.params).toMatchObject({ sessionId: 's1', name: 'tokens' })
    })

    it('sends a line the server says is no command as the message it is', async () => {
      await connect()
      const session = useSessionStore('s1')
      session.commands = rows
      const sending = session.send('/help me name this')
      refuse('not_a_command')
      await flush()
      expect(sent('session.send').pop()?.params).toMatchObject({ text: '/help me name this' })
      answer('session.send', { admitted: 'started', turnId: 't1' })
      await expect(sending).resolves.toMatchObject({ admitted: 'started' })
    })

    it('says where an action works when nothing on the page can do it', async () => {
      await connect()
      const session = useSessionStore('s1')
      session.commands = rows
      scope.stop()
      await expect(session.send('/theme')).rejects.toThrow('session’s own page')
    })
  })

  it('shows a built-in the server queued behind the running turn in the queue, without a refetch', async () => {
    await connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    answer('session.subscribe', {
      reset: true, throughSeq: 0, pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'busy', lastSeq: 0, pendingAsks: [], queue: [], messages: [] },
    })
    await subscribed
    session.commands = [{ name: 'compact', source: 'builtin', runsIn: 'server' }]
    const subscribes = sent('session.subscribe').length

    const sending = session.send('/compact')
    expect(sent('command.exec').pop()?.params).toMatchObject({ sessionId: 's1', name: 'compact' })
    event('turn.queued', { queueId: 'q1', text: '/compact', position: 1 })
    answer('command.exec', { rows: [], effects: [], admitted: 'queued', queuePosition: 1, queueId: 'q1' })
    await expect(sending).resolves.toMatchObject({ admitted: 'queued', queueId: 'q1' })

    expect(session.state.queue).toEqual([{ queueId: 'q1', text: '/compact', position: 1 }])
    expect(sent('session.subscribe')).toHaveLength(subscribes)
  })

  it('keeps what the running turn has streamed when a command only answers, and refetches when one rewrites the transcript', async () => {
    await connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    answer('session.subscribe', {
      reset: true, throughSeq: 0, pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'busy', lastSeq: 0, pendingAsks: [], queue: [], messages: [] },
    })
    await subscribed
    session.commands = [{ name: 'status', source: 'builtin', runsIn: 'server' }, { name: 'clear', source: 'builtin', runsIn: 'server' }]
    event('assistant.delta', { text: 'so far', offset: 0, partId: 't1:text' }, false)

    const asking = session.send('/status')
    event('message.created', { messageId: 'm1', role: 'user', kind: 'user', content: '/status', uiOnly: true })
    event('message.created', { messageId: 'm2', role: 'assistant', kind: 'assistant', content: 'App:', uiOnly: true })
    answer('command.exec', { rows: [{ role: 'user', content: '/status', uiOnly: true }, { role: 'assistant', content: 'App:', uiOnly: true }], effects: [] })
    await asking
    expect(sent('session.subscribe')).toHaveLength(1)
    expect(session.state.live?.text).toBe('so far')
    expect(session.state.items.map((item) => item.kind)).toEqual(['notice', 'assistant'])

    const clearing = session.send('/clear')
    answer('command.exec', { rows: [], effects: ['clear-transcript'] })
    await flush()
    expect(sent('session.subscribe')).toHaveLength(2)
    answer('session.subscribe', {
      reset: true, throughSeq: 2, pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 2, pendingAsks: [], queue: [], messages: [] },
    })
    await clearing
    expect(session.state.items).toEqual([])
  })

  it('sends with a delivery only while a turn runs', async () => {
    await connect()
    const session = useSessionStore('s1')
    session.state.status = 'busy'
    void session.send('more', 'steer')
    expect(sent('session.send').pop()?.params).toMatchObject({ text: 'more', delivery: 'steer' })
  })

  it('closes a question another client answered first', async () => {
    await connect()
    const session = useSessionStore('s1')
    session.state.asks = [{ askId: 'a1', toolCallId: 'c', tool: 'Bash', arguments: {}, options: ['once'] }]
    const answering = session.respond('a1', 'once')
    const frame = sent('permission.respond').pop()
    socket().fail(-32009, 'already_resolved', 'already answered', frame?.id)
    await answering
    expect(session.state.asks).toEqual([])
  })

  // M-22: the per-session answer path must carry the respond RESULT's
  // persistence verdict out to its surface, not await-discard it.
  it('resolves an answer that tried to persist with the server save-notice', async () => {
    await connect()
    const session = useSessionStore('s1')
    session.state.asks = [{ askId: 'a1', toolCallId: 'c', tool: 'Bash', arguments: {}, options: ['once', 'always', 'reject'] }]
    const answering = session.respond('a1', 'always', { remember: 'user' })
    answer('permission.respond', { applied: true, reply: 'always', saved: SAVED })
    await expect(answering).resolves.toBe(SAVED)
    expect(sent('permission.respond').pop()?.params).toMatchObject({ sessionId: 's1', askId: 'a1', reply: 'always', remember: 'user' })
  })

  it('resolves with no notice when nothing was generalisable to persist', async () => {
    await connect()
    const session = useSessionStore('s1')
    session.state.asks = [{ askId: 'a1', toolCallId: 'c', tool: 'Bash', arguments: {}, options: ['once'] }]
    const answering = session.respond('a1', 'once')
    answer('permission.respond', { applied: true, reply: 'once', saved: null })
    await expect(answering).resolves.toBeNull()
  })

  // n59 (CW-UX-B): loadCommands used to swallow command.list failures into an
  // empty list — a dead RPC left the palette blank, indistinguishable from a
  // session that genuinely has no commands. The list still degrades to [] so
  // typing never crashes, but the failure lands in visible store state.
  it('surfaces a failed command.list in commandsError and clears it on the next clean answer', async () => {
    await connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    answer('session.subscribe', {
      reset: true, throughSeq: 1, pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 1, pendingAsks: [], queue: [], messages: [] },
    })
    await subscribed
    socket().fail(-32601, 'method_not_found', 'unknown method', sent('command.list').pop()?.id)
    await flush()
    expect(session.commands).toEqual([])
    expect(session.commandsError).toBe('unknown method')

    const reloading = session.loadCommands()
    answer('command.list', { items: [{ name: 'clear', source: 'builtin', runsIn: 'server' }] })
    await reloading
    expect(session.commands).toEqual([{ name: 'clear', source: 'builtin', runsIn: 'server' }])
    expect(session.commandsError).toBeNull()
  })

  it('keeps a clean command.list unchanged: list fills and no error state appears', async () => {
    await connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    answer('session.subscribe', {
      reset: true, throughSeq: 1, pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 1, pendingAsks: [], queue: [], messages: [] },
    })
    await subscribed
    answer('command.list', { items: [{ name: 'clear', source: 'builtin', runsIn: 'server' }] })
    await flush()
    expect(session.commands).toEqual([{ name: 'clear', source: 'builtin', runsIn: 'server' }])
    expect(session.commandsError).toBeNull()
  })
})

describe('sessions and approvals stores', () => {
  it('loads the index on the handshake and follows server-scope events', async () => {
    await connect()
    const sessions = useSessionsStore()
    answer('session.list', { items: [{ id: 'a', open: false, status: 'closed', updatedAt: '2026-01-01 00:00:00' }], nextCursor: null })
    await flush()
    expect(sessions.items.map((s) => s.id)).toEqual(['a'])
    socket().event({ sessionId: null, type: 'session.created', ts: 1, durable: false, data: { id: 'b', open: true, status: 'idle', updatedAt: '2026-02-01 00:00:00' } })
    expect(sessions.items.map((s) => s.id)).toEqual(['b', 'a'])
    socket().event({ sessionId: null, type: 'session.deleted', ts: 1, durable: false, data: { id: 'a' } })
    expect(sessions.items.map((s) => s.id)).toEqual(['b'])
  })

  it('counts open questions across sessions', async () => {
    await connect()
    const approvals = useApprovalsStore()
    answer('permission.pending', { items: [{ askId: 'x', sessionId: 'other', toolCallId: 'c', tool: 'Bash', arguments: {}, options: ['once'] }] })
    await flush()
    expect(approvals.countFor('other')).toBe(1)
    socket().event({ sessionId: 's1', seq: 1, type: 'permission.requested', ts: 1, durable: true, data: { askId: 'y', toolCallId: 'c', tool: 'Write', arguments: {}, options: ['once'] } })
    expect(approvals.total).toBe(2)
    socket().event({ sessionId: 's1', seq: 2, type: 'permission.resolved', ts: 1, durable: true, data: { askId: 'y', reply: 'once' } })
    expect(approvals.total).toBe(1)
  })
})

/**
 * ISS-058, the client paging consumer. The server lane has not landed its
 * schema yet, so every pin here is about the defensive shape: the client asks
 * nothing of a server that never mentions paging, adopts the cursor when it
 * does, dedupes a shifted boundary, refuses to loop, and turns a refusal into
 * `olderError` instead of a broken follow.
 */
describe('session paging (ISS-058)', () => {
  function pagedSnapshot(snapshotExtras: Record<string, unknown>, messages: unknown[] = [{ id: 'm1', role: 'user', content: 'one' }]): Record<string, unknown> {
    return {
      reset: true,
      throughSeq: 3,
      pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 3, pendingAsks: [], queue: [], messages, ...snapshotExtras },
    }
  }

  async function subscribePaged(snapshotExtras: Record<string, unknown> = {}, messages?: unknown[]) {
    await connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    answer('session.subscribe', pagedSnapshot(snapshotExtras, messages))
    await subscribed
    return session
  }

  it('asks nothing of a server that never mentions paging', async () => {
    const session = await subscribePaged()
    expect(session.state.hasMoreOlder).toBe(false)
    expect(session.state.olderCursor).toBeNull()
    await expect(session.loadOlder()).resolves.toBe(false)
    expect(sent('session.get')).toHaveLength(0)
  })

  it('adopts the cursor a paged snapshot names', async () => {
    const session = await subscribePaged({ hasMoreOlder: true, oldestIndex: 40 })
    expect(session.state.hasMoreOlder).toBe(true)
    expect(session.state.olderCursor).toBe(40)
  })

  it('still adopts the defensive alias spellings', async () => {
    const session = await subscribePaged({ hasMore: true, beforeIndex: 12 })
    expect(session.state.hasMoreOlder).toBe(true)
    expect(session.state.olderCursor).toBe(12)
  })

  it('sends the held cursor and prepends the page it answers', async () => {
    const session = await subscribePaged({ hasMoreOlder: true, oldestIndex: 40 })
    const loading = session.loadOlder()
    expect(sent('session.get').pop()?.params).toEqual({ sessionId: 's1', beforeIndex: 40, limit: 200 })
    answer('session.get', {
      sessionId: 's1', status: 'idle', lastSeq: 3, pendingAsks: [], queue: [],
      messages: [{ id: 'm0', role: 'user', content: 'older' }],
      hasMoreOlder: true, oldestIndex: 20,
    })
    await expect(loading).resolves.toBe(true)
    expect(session.state.items.map((item) => item.key)).toEqual(['m0', 'm1'])
    expect(session.state.olderCursor).toBe(20)
    expect(session.state.hasMoreOlder).toBe(true)
    expect(session.olderError).toBeNull()
  })

  it('skips a row the boundary shift already showed the client', async () => {
    const session = await subscribePaged({ hasMoreOlder: true, oldestIndex: 40 })
    const loading = session.loadOlder()
    answer('session.get', {
      sessionId: 's1', status: 'idle', lastSeq: 3, pendingAsks: [], queue: [],
      messages: [{ id: 'm0', role: 'user', content: 'older' }, { id: 'm1', role: 'user', content: 'one' }],
    })
    await loading
    expect(session.state.items.map((item) => item.key)).toEqual(['m0', 'm1'])
    // A page that names no further cursor ends the walk.
    expect(session.state.hasMoreOlder).toBe(false)
    expect(session.state.olderCursor).toBeNull()
  })

  it('refuses to loop on a stuck page that adds nothing', async () => {
    const session = await subscribePaged({ hasMoreOlder: true, oldestIndex: 40 })
    const loading = session.loadOlder()
    answer('session.get', {
      sessionId: 's1', status: 'idle', lastSeq: 3, pendingAsks: [], queue: [],
      messages: [{ id: 'm1', role: 'user', content: 'one' }],
      hasMoreOlder: true, oldestIndex: 40,
    })
    await loading
    expect(session.state.hasMoreOlder).toBe(false)
    await expect(session.loadOlder()).resolves.toBe(false)
    expect(sent('session.get')).toHaveLength(1)
  })

  it('lands a refusal in olderError and leaves the walk where it was', async () => {
    const session = await subscribePaged({ hasMoreOlder: true, oldestIndex: 40 })
    const loading = session.loadOlder()
    const frame = sent('session.get').pop()
    socket().fail(-32601, 'method_not_found', 'unknown method', frame?.id)
    await expect(loading).resolves.toBe(false)
    expect(session.olderError).toBe('unknown method')
    expect(session.state.hasMoreOlder).toBe(true)
    expect(session.state.olderCursor).toBe(40)
    expect(session.state.items.map((item) => item.key)).toEqual(['m1'])
  })

  it('a RESET clears the paging refusal and the gauge inputs the snapshot contradicts (candy-code-web-011)', async () => {
    const session = await subscribePaged({ hasMoreOlder: true, oldestIndex: 40 })
    event('turn.step', { step: 2, maxSteps: 8, context: { tokens: 50000, window: 100000 } }, false)
    expect(session.contextPct, 'the gauge reads the live step frame').toBe(50)
    const loading = session.loadOlder()
    const frame = sent('session.get').pop()
    socket().fail(-32601, 'method_not_found', 'unknown method', frame?.id)
    await loading
    expect(session.olderError).toBe('unknown method')

    // The overflow-style escape: a fresh subscription answers reset:true with
    // a snapshot that carries none of it. The refusal named a walk of the
    // transcript just replaced — it must not outlive the RESET.
    const resubscribed = session.subscribe(true, true)
    answer('session.subscribe', pagedSnapshot({}))
    await resubscribed
    expect(session.olderError, 'the contradicting snapshot retires the refusal').toBeNull()
    expect(session.contextPct, 'the gauge falls back with its inputs nulled').toBeNull()
    expect(session.state).toMatchObject({ step: 0, maxSteps: 0, contextTokens: null, contextWindow: null, lastStop: null })
  })
})
