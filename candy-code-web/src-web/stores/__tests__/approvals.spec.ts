import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { flush } from '../../__tests__/fakes'
import { ask, Wire } from '../../components/grid/__tests__/harness'
import { answeredElsewhere } from '../../lib/respondNotice'
import { ProtocolError } from '../../protocol/jsonrpc'
import { useApprovalsStore } from '../approvals'

beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
})

async function connected(): Promise<Wire> {
  const wire = await Wire.connect()
  wire.answer('permission.pending', { items: [] })
  await flush()
  return wire
}

// M-22 fixtures: the server's saved notice is a translated sentence built in
// SavedRules::append (chat.permission.persisted / chat.permission.not_persisted),
// shape-identical between the saved and the refused-write verdicts.
const NOT_SAVED = 'Allowed "Bash" anywhere inside this project — not saved (config write failed: Disk quota exceeded)'

describe('approvals across sessions', () => {
  it('shows a question in a session nobody here follows the moment it is put', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    const seen: string[] = []
    approvals.onNew((item) => seen.push(item.askId))

    wire.serverEvent('permission.asked', ask('k1', 'elsewhere'))
    expect(approvals.total).toBe(1)
    expect(approvals.countFor('elsewhere')).toBe(1)
    expect(seen).toEqual(['k1'])

    // A follower also hears the session's own copy: one question, still.
    wire.event('elsewhere', 'permission.requested', ask('k1', 'elsewhere'))
    expect(approvals.total).toBe(1)
    expect(seen).toEqual(['k1'])

    wire.serverEvent('permission.settled', { sessionId: 'elsewhere', askId: 'k1', reply: 'once' })
    expect(approvals.total).toBe(0)
  })

  it('groups by session, the longest-waiting question first', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    wire.serverEvent('permission.asked', ask('k1', 'b'))
    wire.serverEvent('permission.asked', ask('k2', 'a'))
    wire.serverEvent('permission.asked', ask('k3', 'b'))

    expect(approvals.all.map((item) => item.askId)).toEqual(['k1', 'k2', 'k3'])
    expect(approvals.bySession.map((group) => [group.sessionId, group.asks.map((item) => item.askId)])).toEqual([
      ['b', ['k1', 'k3']],
      ['a', ['k2']],
    ])
  })

  it('answers from the drawer, and drops a question another client already answered', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    wire.serverEvent('permission.asked', ask('k1', 's1'))
    wire.serverEvent('permission.asked', ask('k2', 's2'))

    const answered = approvals.respond(approvals.all[0]!, 'once', { cascade: true })
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ sessionId: 's1', askId: 'k1', reply: 'once', cascade: true })
    expect(wire.sent('permission.respond').pop()?.params).not.toHaveProperty('byUser')
    wire.answer('permission.respond', { applied: true, reply: 'once' })
    await answered
    expect(approvals.all.map((item) => item.askId)).toEqual(['k2'])

    const late = approvals.respond(approvals.all[0]!, 'reject')
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ askId: 'k2', reply: 'reject', byUser: true })
    wire.socket.fail(-32009, 'already_resolved')
    await late
    expect(approvals.total).toBe(0)
  })

  it('echoes the asking a relayed background question names, and sends none for any other', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    wire.serverEvent('permission.asked', { ...ask('k1', 'sess_20261017000000_aaaa0001'), bgId: 'sess_20261017000000_aaaa0001', askToken: 't1' })
    wire.serverEvent('permission.asked', ask('k2', 's2'))

    void approvals.respond(approvals.all.find((item) => item.askId === 'k1')!, 'once')
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ askId: 'k1', askToken: 't1' })

    void approvals.respond(approvals.all.find((item) => item.askId === 'k2')!, 'once')
    expect(wire.sent('permission.respond').pop()?.params).not.toHaveProperty('askToken')
  })

  // M-22: the respond RESULT carries the server's persistence verdict — a
  // sentence naming where the always-allow patterns were saved, or why they
  // were not. Discarding it made a failed config write look like a silent
  // success (refusal-looks-success on the durability axis).
  it('resolves an answer that tried to persist with the server save-notice', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    wire.serverEvent('permission.asked', ask('k1', 's1'))

    const answered = approvals.respond(approvals.all[0]!, 'always', { remember: 'user' })
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ sessionId: 's1', askId: 'k1', reply: 'always', remember: 'user' })
    wire.answer('permission.respond', { applied: true, reply: 'always', saved: NOT_SAVED })
    await expect(answered).resolves.toBe(NOT_SAVED)
    // The card still leaves on a successful answer — the notice is additive.
    expect(approvals.total).toBe(0)
  })

  it('resolves with no notice for a plain answer, and with who won for one that came too late', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    wire.serverEvent('permission.asked', ask('k1', 's1'))
    wire.serverEvent('permission.asked', ask('k2', 's1'))

    const plain = approvals.respond(approvals.all[0]!, 'once')
    wire.answer('permission.respond', { applied: true, reply: 'once', saved: null })
    await expect(plain).resolves.toBeNull()

    const late = approvals.respond(approvals.all[0]!, 'always', { remember: 'user' })
    wire.socket.fail(-32009, 'already_resolved', undefined, undefined, { resolved: { askId: 'k2', reply: 'reject', note: '', cancelled: false } })
    await expect(late).resolves.toBe('Already answered elsewhere: rejected.')
    expect(approvals.total).toBe(0)
  })

  it('says how a question was answered elsewhere, or that it is gone', () => {
    const refusal = (kind: string, resolved?: unknown): string | null => answeredElsewhere(new ProtocolError(-32009, 'no', kind, { kind, resolved }))
    expect(refusal('already_resolved', { reply: 'once', cancelled: false })).toBe('Already answered elsewhere: allowed once.')
    expect(refusal('already_resolved', { reply: 'always', cancelled: false })).toBe('Already answered elsewhere: allowed for the session.')
    for (const gone of [refusal('already_resolved', { reply: null, cancelled: true }), refusal('already_resolved'), refusal('ask_not_found')]) {
      expect(gone).toBe('The question was closed before your answer arrived.')
    }
    expect(refusal('ask_expired')).toBeNull()
    expect(answeredElsewhere(new Error('socket'))).toBeNull()
  })

  it('sends the scope of an answer to a policy question', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    wire.serverEvent('permission.asked', ask('k1', 's1'))
    void approvals.respond(approvals.all[0]!, 'always', { scope: 'dir' })
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ askId: 'k1', reply: 'always', scope: 'dir' })
  })

  it('keeps the newest server list on a tick, announcing only what is new', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    const seen: string[] = []
    approvals.onNew((item) => seen.push(item.askId))
    wire.serverEvent('permission.asked', ask('k1', 's1'))

    wire.serverEvent('server.tick', { now: 1, turnsRunning: 1 })
    wire.answer('permission.pending', { items: [ask('k2', 's2'), ask('k1', 's1')] })
    await flush()

    expect(approvals.all.map((item) => item.askId)).toEqual(['k1', 'k2'])
    expect(seen).toEqual(['k1', 'k2'])
  })

  it('does not hold a project-trust prompt — the Context panel owns those (WEB-3b)', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    const seen: string[] = []
    approvals.onNew((item) => seen.push(item.askId))

    wire.serverEvent('permission.asked', {
      sessionId: 's1',
      askId: 'trust-9f0e1d2c3',
      kind: 'trust',
      target: 'mcp',
      root: '/repo/project',
      reason: 'nothing of it starts',
      status: 'asked',
      persisted: false,
    })
    expect(approvals.total).toBe(0)
    expect(seen).toEqual([])

    // The refresh backstop sees only permission.pending rows, never trust ids.
    wire.serverEvent('server.tick', { now: 1, turnsRunning: 1 })
    wire.answer('permission.pending', { items: [] })
    await flush()
    expect(approvals.total).toBe(0)
  })
})

describe('remembering a verdict (C-SEC-6.c)', () => {
  it('carries the save verdict to the wire as remember:"user", and nothing else does', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    wire.serverEvent('permission.asked', ask('k1', 's1'))

    const answered = approvals.respond(approvals.all[0]!, 'always', { remember: 'user' })
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({
      sessionId: 's1',
      askId: 'k1',
      reply: 'always',
      remember: 'user',
    })
    wire.answer('permission.respond', { applied: true, reply: 'always' })
    await answered

    // The plain once answer rides no remember at all — the field is opt-in.
    wire.serverEvent('permission.asked', ask('k2', 's1'))
    const plain = approvals.respond(approvals.all[0]!, 'once')
    expect(wire.sent('permission.respond').pop()?.params).not.toHaveProperty('remember')
    wire.answer('permission.respond', { applied: true, reply: 'once' })
    await plain
  })
})

/**
 * CW-DBA-12 (reviews-1103): refresh() swapped the whole map for the server's
 * answer, so a permission.asked that arrived WHILE the pending read was in
 * flight blinked out until the next tick backstop. The before-keys law from
 * the sessions index applies: a row that appeared during the request
 * survives the refresh, and a pre-existing row the server omits is still
 * retired.
 */
describe('approvals refresh preserves in-flight asks (CW-DBA-12)', () => {
  it('keeps a question that arrived while the pending read was in flight', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    const seen: string[] = []
    approvals.onNew((item) => seen.push(item.askId))

    const pending = approvals.refresh()
    wire.serverEvent('permission.asked', ask('k9', 'midflight'))
    wire.answer('permission.pending', { items: [] })
    await pending

    expect(approvals.total).toBe(1)
    expect(approvals.countFor('midflight')).toBe(1)
    // The arrival was notified once by its event; the refresh must not
    // re-notify the survivor as fresh.
    expect(seen).toEqual(['k9'])

    // The tick backstop confirms it from the server and it stays exactly once.
    const second = approvals.refresh()
    wire.answer('permission.pending', { items: [ask('k9', 'midflight')] })
    await second
    expect(approvals.total).toBe(1)
    expect(seen).toEqual(['k9'])
  })

  it('still retires a pre-existing question the server omits', async () => {
    const wire = await connected()
    const approvals = useApprovalsStore()
    wire.serverEvent('permission.asked', ask('gone', 's1'))

    const pending = approvals.refresh()
    wire.answer('permission.pending', { items: [] })
    await pending
    expect(approvals.total).toBe(0)
  })
})
