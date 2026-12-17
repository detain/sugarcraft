import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { nextTick } from 'vue'
import StatusBar from '../../components/StatusBar.vue'
import { summary as sessionSummary } from '../../components/grid/__tests__/harness'
import { FakeSocket, FakeTimers, flush, helloResult } from '../../__tests__/fakes'
import type { SessionSummary } from '../../protocol/generated'
import type { PermissionMode, ProtocolEventOf } from '../../protocol/generated'
import { Backoff } from '../../protocol/reconnect'
import { applyEvent, createState } from '../reducer'
import { useConnectionStore } from '../connection'
import { useSessionStore } from '../session'

/**
 * ccweb-parity-003: an EXTERNAL permission-mode change — the TUI pressing
 * shift+tab, another client answering through `session.setMode` — is
 * announced by the host as a server-scope `session.updated` carrying the
 * whole SessionSummary (ServerContext::summaryOf → EventEnvelope::server).
 * That envelope's `sessionId` is NULL and the id rides inside `data.id`, so
 * the flush() follower gate (keyed on `envelope.sessionId`) can never route
 * it: before this step the pane's `state.permissionMode` — and the StatusBar
 * select bound to it — froze at whatever the last snapshot vouched for,
 * while the sidebar index (its own sessions-store listener) moved on. The
 * spine now forwards the envelope by `data.id` to that session's follower,
 * and the reducer fold gates on `data.id === state.sessionId`.
 *
 * Mutation proof: gate the spine forward on `envelope.sessionId` instead of
 * `data.id` (the shape that never fires on this wire) and the followed-pane
 * pin below reddens — the mode never lands.
 */

let sockets: FakeSocket[]
let timers: FakeTimers

function socket(): FakeSocket {
  const last = sockets[sockets.length - 1]
  if (!last) throw new Error('no socket')
  return last
}

function sent(method: string): Record<string, unknown>[] {
  return socket().sent.filter((frame) => frame.method === method)
}

async function connect(): Promise<ReturnType<typeof useConnectionStore>> {
  const connection = useConnectionStore()
  connection.configure(
    {
      connectUrl: async () => 'ws://x/ws?ticket=t',
      socket: (url, protocols) => {
        const created = new FakeSocket(url, protocols)
        sockets.push(created)
        return created
      },
      timers,
      backoff: new Backoff({ random: () => 0.5 }),
    },
    (fn) => fn(),
  )
  connection.start()
  await flush()
  socket().open()
  socket().answer(helloResult(), 'hello')
  return connection
}

function answer(method: string, result: unknown): void {
  const frame = sent(method).pop()
  if (!frame) throw new Error(`no ${method} sent`)
  socket().answer(result, frame.id)
}

const SNAPSHOT = {
  reset: true,
  throughSeq: 7,
  pendingAsks: [],
  snapshot: { sessionId: 'x', status: 'idle', lastSeq: 7, pendingAsks: [], queue: [], messages: [] },
} as const

/** The host's exact shape: server-scope envelope, null sessionId, summary in data. */
function serverScopeUpdated(id: string, permissionMode: PermissionMode | null): void {
  socket().event({
    sessionId: null,
    type: 'session.updated',
    ts: 1,
    durable: false,
    data: { id, open: true, status: 'idle', permissionMode },
  })
}

/** Subscribe a session to `throughSeq` and park it live. */
async function followLive(sessionId: string): Promise<ReturnType<typeof useSessionStore>> {
  const session = useSessionStore(sessionId)
  const subscribed = session.subscribe()
  answer('session.subscribe', { ...SNAPSHOT, throughSeq: 7, snapshot: { ...SNAPSHOT.snapshot, sessionId } })
  await subscribed
  return session
}

beforeEach(() => {
  setActivePinia(createPinia())
  sockets = []
  timers = new FakeTimers()
})

describe('server-scope session.updated reaches the followed pane (ccweb-parity-003)', () => {
  it('a mode flip announced elsewhere updates the pane state and re-pins the select', async () => {
    const connection = await connect()
    const session = await followLive('s1')
    expect(session.state.permissionMode, 'the snapshot vouched for no mode').toBe(null)

    const wrapper = mount(StatusBar, {
      props: {
        // The pane's chrome reads the SAME reactive state the fold writes.
        state: session.state,
        summary: sessionSummary('s1') as unknown as SessionSummary,
        contextPct: null,
        connection: 'live',
      },
    })
    await flushPromises()
    expect((wrapper.find('[data-testid="mode-select"]').element as HTMLSelectElement).value).toBe('default')

    serverScopeUpdated('s1', 'plan')
    connection.flushNow()
    await nextTick()

    expect(session.state.permissionMode, 'the external flip landed on the pane fold').toBe('plan')
    expect((wrapper.find('[data-testid="mode-select"]').element as HTMLSelectElement).value, 'the select re-pins without a resubscribe').toBe('plan')
    wrapper.unmount()
  })

  it('routes by data.id: only the named session moves, an unfollowed id stays inert', async () => {
    const connection = await connect()
    const s1 = await followLive('s1')
    const s2 = await followLive('s2')
    const before = sent('session.subscribe').length

    serverScopeUpdated('s2', 'bypass-permissions')
    connection.flushNow()
    expect(s2.state.permissionMode).toBe('bypass-permissions')
    expect(s1.state.permissionMode, 'the sibling pane hears nothing').toBe(null)

    // An id nobody follows moves no pane and triggers no resubscribe — the
    // forward is a delivery, not a staleness alarm.
    serverScopeUpdated('ghost', 'plan')
    connection.flushNow()
    expect(s1.state.permissionMode).toBe(null)
    expect(s2.state.permissionMode).toBe('bypass-permissions')
    expect(sent('session.subscribe')).toHaveLength(before)
  })

  it('a summary without a permissionMode key leaves the pane mode alone', async () => {
    const connection = await connect()
    const session = await followLive('s1')
    serverScopeUpdated('s1', 'auto')
    connection.flushNow()
    expect(session.state.permissionMode).toBe('auto')

    // A status-only summary (no permissionMode key at all) must not blank
    // the mode the last announcement established.
    socket().event({ sessionId: null, type: 'session.updated', ts: 2, durable: false, data: { id: 's1', open: true, status: 'busy' } })
    connection.flushNow()
    expect(session.state.permissionMode).toBe('auto')
  })
})

/**
 * The reducer key fix, folded in the same seat: the old arm read a
 * top-level `data.permissionMode` gated on nothing, and the identity it
 * would have needed (the envelope's sessionId) is null on the real
 * server-scope wire — so the fold now matches on `data.id` and writes from
 * `data.permissionMode`. A summary naming ANOTHER session can never move
 * this pane's chip even if a future spine forwards too broadly.
 */
describe('session.updated reducer fold keys on data.id (ccweb-parity-003)', () => {
  it('folds the mode of a summary that names this session, not of one that does not', () => {
    const state = createState('s1')
    applyEvent(state, {
      sessionId: null,
      type: 'session.updated',
      ts: 1,
      durable: false,
      data: { id: 's2', open: true, status: 'idle', permissionMode: 'plan' },
    } as ProtocolEventOf<'session.updated'>)
    expect(state.permissionMode, 'a summary for s2 leaves s1 alone').toBe(null)

    applyEvent(state, {
      sessionId: null,
      type: 'session.updated',
      ts: 2,
      durable: false,
      data: { id: 's1', open: true, status: 'idle', permissionMode: 'plan' },
    } as ProtocolEventOf<'session.updated'>)
    expect(state.permissionMode).toBe('plan')
  })
})
