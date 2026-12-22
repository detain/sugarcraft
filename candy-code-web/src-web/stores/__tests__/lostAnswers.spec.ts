import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { flush, helloResult } from '../../__tests__/fakes'
import { Wire } from '../../components/grid/__tests__/harness'
import { ProtocolError } from '../../protocol/jsonrpc'
import { useLayoutStore } from '../layout'
import { useSessionStore } from '../session'

/** A message whose answer never came is asked for, and neither sent twice nor lost. */

let wire: Wire

beforeEach(async () => {
  setActivePinia(createPinia())
  globalThis.localStorage?.clear()
  wire = await Wire.connect()
})

function snapshot(status = 'idle', queue: unknown[] = []): Record<string, unknown> {
  return { reset: true, throughSeq: 0, pendingAsks: [], snapshot: { sessionId: 's1', status, lastSeq: 0, pendingAsks: [], queue, messages: [] } }
}

async function follow(status = 'idle'): Promise<ReturnType<typeof useSessionStore>> {
  const session = useSessionStore('s1')
  const subscribed = session.subscribe()
  wire.answer('session.subscribe', snapshot(status))
  await subscribed
  return session
}

async function reconnect(boot: string): Promise<void> {
  wire.socket.drop()
  wire.timers.advance(2_000)
  await flush()
  wire.socket.open()
  wire.socket.answer(helloResult({ server: { version: '1.0.0', connectionId: 'c2', root: '/repo', pid: 2, boot }, resumed: { s1: { fromSeq: 1, throughSeq: 0, pendingAsks: [] } } }), 'hello')
  await flush()
}

const keyOf = (frame?: Record<string, unknown>): unknown => (frame?.params as Record<string, unknown>).idempotencyKey

describe('a message under way when the server restarts', () => {
  it('counts as sent when the server has it, and says that its turn was cut off', async () => {
    const session = await follow()
    const sending = session.send('hello')
    const key = keyOf(wire.sent('session.send')[0])
    await reconnect('boot-2')
    expect(wire.sent('session.send')).toHaveLength(0)
    expect(wire.sent('session.received')[0]?.params).toEqual({ sessionId: 's1', keys: [key] })
    wire.answer('session.received', { stored: [key], held: [], interrupted: true })
    await expect(sending).resolves.toEqual({ admitted: 'pending' })
    expect(session.sendNotice).toContain('cut off')
    expect(wire.sent('session.send')).toHaveLength(0)
  })

  it('is refused, still in the box, when the server never got it', async () => {
    const session = await follow()
    const sending = session.send('hello')
    sending.catch(() => {})
    await reconnect('boot-2')
    wire.answer('session.received', { stored: [], held: [], interrupted: false })
    await expect(sending).rejects.toMatchObject({ kind: 'not_received', message: expect.stringContaining('still in the box') })
    expect(session.sendNotice).toBeNull()
  })

  it.each([['another text', 'another text\n\nhello'], ['', 'hello'], ['hello there', 'hello there']])(
    'is in the box when the server never got it, also when that holds %j by now', async (now, then) => {
      const session = await follow()
      const layout = useLayoutStore()
      layout.setDraft('s1', 'hello')
      const sending = session.send('hello', 'queue', [], [], 'hello')
      sending.catch(() => {})
      layout.setDraft('s1', now)
      await reconnect('boot-2')
      wire.answer('session.received', { stored: [], held: [], interrupted: false })
      await expect(sending).rejects.toMatchObject({ kind: 'not_received' })
      expect(layout.draft('s1')).toBe(then)
      expect(wire.sent('session.send')).toHaveLength(0)
    })

  it('is asked for only once the page is connected again, and says so meanwhile', async () => {
    const session = await follow()
    const sending = session.send('hello')
    const key = keyOf(wire.sent('session.send')[0])
    wire.socket.drop(4001, 'signed out')
    await flush()
    expect(session.sendNotice).toContain('stays in the box')
    const { useConnectionStore } = await import('../connection')
    useConnectionStore().start()
    await flush()
    wire.socket.open()
    wire.socket.answer(helloResult(), 'hello')
    await flush()
    wire.answer('session.received', { stored: [], held: [key], interrupted: false })
    await expect(sending).resolves.toEqual({ admitted: 'pending' })
    expect(session.sendNotice).toBeNull()
  })

  it('keeps the reason of a project process that failed, unless the message got in first', async () => {
    const session = await follow()
    const failed = session.send('hello')
    failed.catch(() => {})
    wire.socket.fail(-32603, 'workspace_failed', 'the workspace host failed: gone')
    await flush()
    wire.answer('session.received', { stored: [], held: [], interrupted: false })
    await expect(failed).rejects.toMatchObject({ kind: 'workspace_failed', message: 'the workspace host failed: gone' })

    const stored = session.send('hello again')
    const key = keyOf(wire.sent('session.send').at(-1))
    wire.socket.fail(-32603, 'workspace_failed', 'the workspace host failed: gone')
    await flush()
    wire.answer('session.received', { stored: [key], held: [], interrupted: false })
    await expect(stored).resolves.toEqual({ admitted: 'pending' })
  })

  it('is not looked up when the server answered with a refusal', async () => {
    const session = await follow()
    const refused = session.send('hello')
    wire.socket.fail(-32009, 'refused', 'no')
    await expect(refused).rejects.toBeInstanceOf(ProtocolError)
    expect(wire.sent('session.received')).toHaveLength(0)
  })
})

describe('what a session was doing when its process went away', () => {
  it('goes back to the box when nobody will answer it, below what is typed there', async () => {
    const session = await follow('busy')
    useLayoutStore().setDraft('s1', 'typed since')
    const image = { name: 'a.png', mime: 'image/png', data: 'AAAA' } as const
    for (const [text, id] of [['one', 'q1'], ['two', 'q2'], ['three', 'q3']] as const) {
      const sending = session.send(text, 'queue', text === 'three' ? [image] as never : [])
      wire.answer('session.send', { admitted: 'queued', queuePosition: 1, queueId: id })
      await sending
      wire.event('s1', 'turn.queued', { queueId: id, text, position: 1 })
    }
    const keys = wire.sent('session.send').map(keyOf)
    wire.event('s1', 'turn.dequeued', { queueId: 'q1', reason: 'removed' })

    await reconnect('boot-2')
    wire.answer('session.subscribe', snapshot())
    await flush()
    expect(session.busy).toBe(false)
    expect(session.state.queue).toEqual([])
    expect(wire.sent('session.received')[0]?.params).toEqual({ sessionId: 's1', keys: [keys[1], keys[2]] })
    wire.answer('session.received', { stored: [keys[1]], held: [], interrupted: true })
    await flush()
    expect(useLayoutStore().draft('s1')).toBe('typed since\n\nthree')
    expect(session.sendNotice).toMatch(/cut off.*message box: 1\..*added again/)
  })

  it('asks nothing about a session that was idle, and nothing after a mere break of the line', async () => {
    const session = await follow()
    await reconnect('boot-2')
    wire.answer('session.subscribe', snapshot())
    await flush()
    expect(wire.sent('session.received')).toHaveLength(0)

    const sending = session.send('hello')
    wire.answer('session.send', { admitted: 'pending' })
    await sending
    await reconnect('boot-2')
    expect(wire.sent('session.subscribe')).toHaveLength(0)
    expect(wire.sent('session.received')).toHaveLength(0)
  })

  it('is asked for as well when only the process of its project went away', async () => {
    const session = await follow('busy')
    wire.serverEvent('server.overflow', { sessionId: 's1', dropped: 0, action: 'host-lost' })
    wire.answer('session.subscribe', snapshot())
    await flush()
    wire.answer('session.received', { stored: [], held: [], interrupted: true })
    await flush()
    expect(session.sendNotice).toContain('cut off')
  })

  it('waits for what the killed process left running to let go of the session', async () => {
    const session = await follow('busy')
    session.retain()
    await reconnect('boot-2')
    wire.socket.fail(-32009, 'session_locked', 'open in another candy-code', wire.sent('session.subscribe').at(-1)?.id)
    await flush()
    expect(session.error).toContain('another candy-code')
    await vi.waitFor(() => expect(wire.sent('session.subscribe')).toHaveLength(2), { timeout: 3_000 })
    wire.answer('session.subscribe', snapshot())
    await vi.waitFor(() => expect(wire.sent('session.received')).toHaveLength(1))
    wire.answer('session.received', { stored: [], held: [], interrupted: true })
    await flush()
    expect(session.error).toBeNull()
    expect(session.phase).toBe('live')
    expect(session.sendNotice).toContain('cut off')
    session.release()
  })
})
