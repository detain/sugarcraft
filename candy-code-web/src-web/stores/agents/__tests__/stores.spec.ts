import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { flush } from '../../../__tests__/fakes'
import { useAgentsStore } from '../agents'
import { useBackgroundStore } from '../background'
import { useMemoryStore } from '../memory'
import { usePanelsStore } from '../panels'
import { useSchedulesStore } from '../schedules'
import { useTodosStore } from '../todos'
import { parseVars, useWorkflowsStore } from '../workflows'
import { Wire } from './harness'

let wire: Wire

beforeEach(() => {
  setActivePinia(createPinia())
  wire = new Wire()
  try {
    globalThis.localStorage?.clear()
  } catch {
    // no storage: nothing to clear
  }
})

const bg = (overrides: Record<string, unknown> = {}) => ({ bgId: 'bg1', name: 'lint', task: 'lint it', status: 'running', createdAt: '2026-10-05 10:00:00', outputBytes: 0, adopted: false, ...overrides })

describe('agents store', () => {
  it('reads the subtree, and a run\'s transcript page by page', async () => {
    await wire.connect()
    const agents = useAgentsStore()
    const refreshed = agents.refresh('s1')
    await wire.answer('agents.subtree', { items: [{ id: 'a1', op: 'started', name: 'reviewer', task: 'review' }] })
    await refreshed
    expect(agents.seed('s1')).toHaveLength(1)

    const loading = agents.loadTranscript('s1', 'a1')
    await flush()
    expect(wire.sent('agents.transcript').pop()?.params).toEqual({ sessionId: 's1', agentId: 'a1', offset: 0 })
    await wire.answer('agents.transcript', { agentId: 'a1', offset: 40, items: [{ t: 'user', text: 'review' }], more: true, finished: false })
    expect(wire.sent('agents.transcript').pop()?.params).toEqual({ sessionId: 's1', agentId: 'a1', offset: 40 })
    await wire.answer('agents.transcript', { agentId: 'a1', offset: 90, items: [{ t: 'assistant', text: 'ok' }], more: false, finished: false })
    await loading
    const view = agents.transcript('s1', 'a1')
    expect(view.items.map((i) => i.t)).toEqual(['user', 'assistant'])
    expect(view.offset).toBe(90)
    expect(view.loading).toBe(false)
  })

  it('reads a long transcript to its end, showing what it has on the way', async () => {
    await wire.connect()
    const agents = useAgentsStore()
    const loading = agents.loadTranscript('s1', 'a1')
    await flush()
    const pages = 40
    for (let page = 1; page <= pages; page++) {
      // One page holds nothing but a line that is no item.
      const items = page === 3 ? [] : [{ t: 'assistant', text: `page ${page}` }]
      await wire.answer('agents.transcript', { agentId: 'a1', offset: page * 10, items, more: page < pages, finished: true })
      if (page === 20) expect(agents.transcript('s1', 'a1').items.length).toBeGreaterThan(10)
    }
    await loading
    expect(agents.transcript('s1', 'a1').items.pop()?.text).toBe(`page ${pages}`)
    expect(agents.transcript('s1', 'a1').more).toBe(false)
  })

  it('drops a transcript with its last view, but not what was sent and is still open', async () => {
    await wire.connect()
    const agents = useAgentsStore()
    const page = { agentId: 'a1', offset: 10, items: [{ t: 'user', text: 'review' }], more: false, finished: false }
    const first = agents.viewTranscript('s1', 'a1')
    const second = agents.viewTranscript('s1', 'a1')
    void agents.loadTranscript('s1', 'a1')
    await flush()
    await wire.answer('agents.transcript', page)
    first()
    first()
    expect(agents.transcript('s1', 'a1').items).toHaveLength(1)
    second()
    expect(agents.transcripts).toEqual({})

    // Left while it is read: the answer brings nothing back.
    const again = agents.viewTranscript('s1', 'a1')
    void agents.loadTranscript('s1', 'a1')
    await flush()
    again()
    await wire.answer('agents.transcript', { ...page, more: true })
    expect(agents.transcripts).toEqual({})

    const last = agents.viewTranscript('s1', 'a1')
    void agents.loadTranscript('s1', 'a1')
    await flush()
    await wire.answer('agents.transcript', page)
    void agents.message('s1', 'a1', 'also the tests')
    await flush()
    await wire.answer('agents.message', { agentId: 'a1', status: 'queued', msgId: 'm1' })
    last()
    expect(agents.transcript('s1', 'a1')).toMatchObject({ items: [], offset: 0, pending: [{ text: 'also the tests', status: 'queued' }] })
  })

  it('shows a sent message as pending until the run reads it', async () => {
    await wire.connect()
    const agents = useAgentsStore()
    const sending = agents.message('s1', 'a1', 'also the tests')
    await flush()
    expect(agents.transcript('s1', 'a1').pending[0]?.status).toBe('sending')
    await wire.answer('agents.message', { agentId: 'a1', status: 'queued', msgId: 'm1' })
    expect((await sending).status).toBe('queued')
    expect(agents.transcript('s1', 'a1').pending).toEqual([{ text: 'also the tests', status: 'queued', msgId: 'm1' }])

    const loading = agents.loadTranscript('s1', 'a1')
    await flush()
    await wire.answer('agents.transcript', { agentId: 'a1', offset: 10, items: [{ t: 'inbox', text: 'also the tests', from: 'user', msgId: 'm1' }], more: false, finished: false })
    await loading
    expect(agents.transcript('s1', 'a1').pending).toEqual([])
  })

  it('knows a message as read however much the run wrote after it', async () => {
    await wire.connect()
    const agents = useAgentsStore()
    const read = { t: 'inbox', text: 'also the tests', from: 'user', msgId: 'm1' }
    const page = (offset: number, first: Record<string, unknown>[], more: boolean) => ({
      agentId: 'a1', offset, items: [...first, ...Array.from({ length: 800 }, (_, n) => ({ t: 'assistant', text: `${offset}.${n}` }))], more, finished: true,
    })
    const closed = agents.viewTranscript('s1', 'a1')
    const sending = agents.message('s1', 'a1', 'also the tests')
    await flush()
    await wire.answer('agents.message', { agentId: 'a1', status: 'queued', msgId: 'm1' })
    await sending
    closed()

    // Opened again after the end.
    agents.viewTranscript('s1', 'a1')
    void agents.loadTranscript('s1', 'a1', true)
    await flush()
    await wire.answer('agents.transcript', page(10, [read], true))
    await wire.answer('agents.transcript', page(20, [], true))
    await wire.answer('agents.transcript', page(30, [], false))
    await flush()
    const view = agents.transcript('s1', 'a1')
    expect(view.items).toHaveLength(2000)
    expect(view.items.some((item) => item.t === 'inbox')).toBe(false)
    expect(view.pending).toEqual([])
    agents.giveUpUnread('s1', 'a1')
    expect(agents.transcript('s1', 'a1').pending).toEqual([])
  })

  it('keeps a refused message with its reason, and sends controls', async () => {
    await wire.connect()
    const agents = useAgentsStore()
    const sending = agents.message('s1', 'a1', 'hi')
    await flush()
    await wire.fail('agents.message', -32009, 'not_resumable', 'reviewer cannot be continued')
    expect(await sending).toMatchObject({ status: 'failed', error: 'reviewer cannot be continued' })
    agents.dismissPending('s1', 'a1', 0)
    expect(agents.transcript('s1', 'a1').pending).toEqual([])

    const pausing = agents.control('s1', 'a1', 'pause')
    await flush()
    expect(wire.sent('agents.control').pop()?.params).toMatchObject({ sessionId: 's1', agentId: 'a1', verb: 'pause' })
    await wire.answer('agents.control', { agentId: 'a1', status: 'queued', msgId: 'm2' })
    await pausing
  })

  // Pairing law for the agents.message settle leg (m30): the wire carries no
  // client-side id, so a send is paired by its own entry object first and by
  // text+FIFO only when that object is gone. These pins drive the answers in
  // BOTH arrival orders; the pre-m30 text-equality map settled every same-text
  // twin at once, so a reversed arrival stranded one row (and dropped its
  // msgId from the pending view until the inbox item landed).

  it('pairs two same-text sends with their own answers, oldest first', async () => {
    await wire.connect()
    const agents = useAgentsStore()

    const first = agents.message('s1', 'a1', 'ship it')
    const second = agents.message('s1', 'a1', 'ship it')
    await flush()
    expect(agents.transcript('s1', 'a1').pending.map((p) => p.status)).toEqual(['sending', 'sending'])

    // The harness answers the newest frame first, so reach for the ids
    // directly: frame 0 is the first send, frame 1 the second.
    wire.socket().answer({ agentId: 'a1', status: 'queued', msgId: 'm1' }, wire.sent('agents.message')[0]!.id)
    await flush()
    wire.socket().answer({ agentId: 'a1', status: 'queued', msgId: 'm2' }, wire.sent('agents.message')[1]!.id)
    await flush()

    expect((await first).msgId).toBe('m1')
    expect((await second).msgId).toBe('m2')
    expect(agents.transcript('s1', 'a1').pending).toEqual([
      { text: 'ship it', status: 'queued', msgId: 'm1' },
      { text: 'ship it', status: 'queued', msgId: 'm2' },
    ])
  })

  it('pairs two same-text sends when the answers arrive reversed', async () => {
    await wire.connect()
    const agents = useAgentsStore()

    const first = agents.message('s1', 'a1', 'ship it')
    const second = agents.message('s1', 'a1', 'ship it')
    await flush()

    // Reversed arrival: the SECOND send's answer lands first.
    wire.socket().answer({ agentId: 'a1', status: 'queued', msgId: 'm2' }, wire.sent('agents.message')[1]!.id)
    await flush()
    wire.socket().answer({ agentId: 'a1', status: 'queued', msgId: 'm1' }, wire.sent('agents.message')[0]!.id)
    await flush()

    expect((await first).msgId).toBe('m1')
    expect((await second).msgId).toBe('m2')
    expect(agents.transcript('s1', 'a1').pending).toEqual([
      { text: 'ship it', status: 'queued', msgId: 'm1' },
      { text: 'ship it', status: 'queued', msgId: 'm2' },
    ])
  })

  it('settles a lost-row answer against the oldest same-text sender (FIFO by contract)', async () => {
    await wire.connect()
    const agents = useAgentsStore()

    const first = agents.message('s1', 'a1', 'again')
    const second = agents.message('s1', 'a1', 'again')
    const third = agents.message('s1', 'a1', 'again')
    await flush()
    const frames = wire.sent('agents.message')
    expect(frames).toHaveLength(3)

    // Drop the SECOND send's pending row (as a reset or hot reload would), then
    // let its answer land. With no object identity left it pairs against the
    // OLDEST same-text sender, never scanning backward.
    agents.dismissPending('s1', 'a1', 1)
    wire.socket().answer({ agentId: 'a1', status: 'queued', msgId: 'm_b' }, frames[1]!.id)
    await flush()
    expect((await second).msgId).toBe('m_b')
    expect(agents.transcript('s1', 'a1').pending).toEqual([
      { text: 'again', status: 'queued', msgId: 'm_b' },
      { text: 'again', status: 'sending' },
    ])

    // The FIRST send's own row is gone too (replaced by the settled copy just
    // now), so its answer falls through to the only remaining sender.
    wire.socket().answer({ agentId: 'a1', status: 'queued', msgId: 'm_a' }, frames[0]!.id)
    await flush()
    expect((await first).msgId).toBe('m_a')

    // Nothing is sending any more: the third answer settles no row.
    wire.socket().answer({ agentId: 'a1', status: 'queued', msgId: 'm_c' }, frames[2]!.id)
    await flush()
    expect((await third).msgId).toBe('m_c')
    expect(agents.transcript('s1', 'a1').pending).toEqual([
      { text: 'again', status: 'queued', msgId: 'm_b' },
      { text: 'again', status: 'queued', msgId: 'm_a' },
    ])
  })
})

describe('todos store', () => {
  it('loads a session\'s list, then follows todo.updated without going backwards', async () => {
    await wire.connect(() => useTodosStore())
    const todos = useTodosStore()
    const loading = todos.load('s1')
    await flush()
    await wire.answer('todo.get', { items: [{ content: 'a', status: 'pending' }] })
    await loading
    expect(todos.forSession('s1').items).toEqual([{ content: 'a', status: 'pending' }])

    wire.event('s1', 'todo.updated', { toolCallId: 't1', items: [{ content: 'a', status: 'completed' }] }, true, 7)
    expect(todos.forSession('s1')).toMatchObject({ seq: 7, items: [{ content: 'a', status: 'completed' }] })
    wire.event('s1', 'todo.updated', { toolCallId: 't0', items: [{ content: 'old', status: 'pending' }] }, true, 3)
    expect(todos.forSession('s1').items[0]?.content).toBe('a')
  })
})

describe('background store', () => {
  it('lists on hello and follows the bg events', async () => {
    await wire.connect(() => useBackgroundStore())
    const background = useBackgroundStore()
    await wire.answer('bg.list', { items: [bg()] })
    expect(background.running).toBe(1)

    wire.event(null, 'bg.status', { bgId: 'bg1', status: 'stalled', previous: 'running' }, false)
    expect(background.byId.bg1?.status).toBe('stalled')
    wire.event(null, 'bg.completed', bg({ status: 'completed', outputBytes: 5 }), false)
    expect(background.running).toBe(0)

    const reading = background.loadOutput('bg1')
    await flush()
    await wire.answer('bg.output', { bgId: 'bg1', offset: 0, text: 'héllo', total: 6, status: 'completed' })
    await reading
    expect(background.output('bg1')).toMatchObject({ text: 'héllo', offset: 6, total: 6 })

    const injecting = background.inject('bg1', 's1')
    await flush()
    expect(wire.sent('bg.inject').pop()?.params).toMatchObject({ bgId: 'bg1', sessionId: 's1', delivery: 'queue' })
    await wire.answer('bg.inject', { bgId: 'bg1', sessionId: 's1', admitted: 'started' })
    await injecting
  })
})

describe('workflows store', () => {
  it('lists on hello, runs one with its context, and re-reads the runs when the turn ends', async () => {
    await wire.connect(() => useWorkflowsStore())
    const workflows = useWorkflowsStore()
    await wire.answer('workflow.list', { available: true, items: [{ name: 'review' }] })
    expect(workflows.names).toEqual(['review'])

    const listing = workflows.loadRuns('s1')
    await flush()
    await wire.answer('workflow.runs', { items: [] })
    await listing

    const running = workflows.run('s1', 'review', { branch: 'main' })
    await flush()
    expect(wire.sent('workflow.run').pop()?.params).toMatchObject({ sessionId: 's1', name: 'review', vars: { branch: 'main' } })
    await wire.answer('workflow.run', { rows: [], effects: ['occupy_turn'] })
    await running
    await wire.answer('workflow.runs', { items: [] })

    wire.event('s1', 'turn.completed', { stopReason: 'end_turn' })
    await flush()
    await wire.answer('workflow.runs', { items: [{ source: 'command', name: 'review', status: 'completed', running: false, workflowId: 'wf1' }] })
    expect(workflows.runsFor('s1')[0]).toMatchObject({ name: 'review', workflowId: 'wf1' })
  })

  it('parses key=value context, and says why it cannot', () => {
    expect(parseVars('  branch=main strict=true ')).toEqual({ branch: 'main', strict: 'true' })
    expect(parseVars('')).toEqual({})
    expect(parseVars('branch')).toBe('"branch" is not key=value')
    expect(parseVars('9x=1')).toBe('"9x" is not a valid name')
  })
})

describe('memory store', () => {
  it('lists a scope, searches every scope, adds into the scope shown, deletes', async () => {
    await wire.connect()
    const memory = useMemoryStore()
    const listing = memory.load('user')
    await flush()
    expect(wire.sent('memory.list').pop()?.params).toEqual({ scope: 'user' })
    await wire.answer('memory.list', { items: [{ id: 'n1', scope: 'user', content: 'tabs' }] })
    await listing
    expect(memory.entries).toHaveLength(1)

    const adding = memory.add('spaces', ['style'])
    await flush()
    expect(wire.sent('memory.add').pop()?.params).toMatchObject({ content: 'spaces', scope: 'user', tags: ['style'] })
    await wire.answer('memory.add', { id: 'n2', source: 'home', fellBackToHome: false })
    await wire.answer('memory.list', { items: [{ id: 'n1', scope: 'user', content: 'tabs', source: 'home' }, { id: 'n2', scope: 'user', content: 'spaces', source: 'home' }] })
    const receipt = await adding
    expect(receipt).toMatchObject({ id: 'n2', source: 'home' })
    expect(memory.entries).toHaveLength(2)

    const searching = memory.search('tab')
    await flush()
    expect(wire.sent('memory.search').pop()?.params).toEqual({ query: 'tab', limit: 100 })
    await wire.answer('memory.search', { items: [{ id: 'n1', scope: 'user', content: 'tabs', source: 'home' }] })
    await searching

    const removing = memory.remove('n1')
    await flush()
    await wire.answer('memory.delete', { deleted: true })
    await removing
    expect(memory.entries).toEqual([])
  })

  it('names the session in every request, so the notes are those of its project', async () => {
    await wire.connect()
    const memory = useMemoryStore()
    const params = (method: string) => {
      const sent = { ...(wire.sent(method).pop()?.params as Record<string, unknown>) }
      delete sent.idempotencyKey
      return sent
    }
    void memory.show('s1')
    await flush()
    expect(params('memory.list')).toEqual({ sessionId: 's1', scope: 'project' })
    await wire.answer('memory.list', { items: [{ id: 'n1', scope: 'project', content: 'tabs', source: 'repo' }] })
    void memory.search('tab')
    void memory.add('spaces')
    void memory.edit('n1', 'both')
    void memory.remove('n1')
    void memory.log(5)
    void memory.undo()
    await flush()
    expect(params('memory.search')).toEqual({ sessionId: 's1', query: 'tab', limit: 100 })
    expect(params('memory.add')).toEqual({ sessionId: 's1', content: 'spaces', scope: 'project' })
    expect(params('memory.edit')).toEqual({ sessionId: 's1', id: 'n1', content: 'both' })
    expect(params('memory.delete')).toEqual({ sessionId: 's1', id: 'n1' })
    expect(params('memory.log')).toEqual({ sessionId: 's1', limit: 5 })
    expect(params('memory.undo')).toEqual({ sessionId: 's1' })
  })

  it('takes the notes of the project left behind off the screen, and drops its late answer', async () => {
    await wire.connect()
    const memory = useMemoryStore()
    void memory.show('s1')
    await flush()
    await wire.answer('memory.list', { items: [{ id: 'n1', scope: 'project', content: 'project one', source: 'repo' }] })
    expect(memory.entries).toHaveLength(1)

    void memory.load()
    await flush()
    const late = wire.sent('memory.list').pop()
    void memory.show('s2')
    await flush()
    expect(memory.entries).toEqual([])
    await wire.answer('memory.list', { items: [{ id: 'n2', scope: 'project', content: 'project two', source: 'repo' }] })
    wire.socket().answer({ items: [{ id: 'n1', scope: 'project', content: 'project one', source: 'repo' }] }, late?.id)
    await flush()
    expect(memory.entries.map((entry) => entry.content)).toEqual(['project two'])
  })
})

describe('after a reconnect', () => {
  const next = { name: 'nightly', intervalSeconds: 60 }

  it('the runs of each session on screen are read again, and no other\'s', async () => {
    await wire.connect(() => useWorkflowsStore())
    const workflows = useWorkflowsStore()
    for (const id of ['s1', 's2']) {
      void workflows.loadRuns(id)
      await flush()
      await wire.answer('workflow.runs', { items: [] })
    }
    workflows.unwatch('s2')
    await wire.reconnect()
    expect(wire.sent('workflow.runs').map((frame) => (frame.params as { sessionId: string }).sessionId)).toEqual(['s1'])
    await wire.answer('workflow.runs', { items: [{ source: 'command', name: 'review', status: 'completed', running: false }] })
    expect(workflows.runsFor('s1')).toHaveLength(1)
  })

  it('the schedules are read again while they are on screen', async () => {
    await wire.connect(() => useSchedulesStore())
    const schedules = useSchedulesStore()
    void schedules.show('s1')
    await flush()
    await wire.answer('schedules.list', { items: [], elsewhere: 0, problems: 0 })
    await wire.reconnect()
    expect(wire.sent('schedules.list')).toHaveLength(1)
    await wire.answer('schedules.list', { items: [next], elsewhere: 0, problems: 0 })
    expect(schedules.items).toHaveLength(1)
    schedules.hide()
    await wire.reconnect()
    expect(wire.sent('schedules.list')).toHaveLength(0)
  })
})

describe('panels store', () => {
  it('opens a run in the Agents panel, and closes it when the session changes', async () => {
    const panels = usePanelsStore()
    panels.sessionId = 's1'
    await flush()
    panels.openAgent('a1')
    expect(panels.open).toBe(true)
    expect(panels.active).toBe('agents')
    expect(panels.agentId).toBe('a1')
    panels.sessionId = 's2'
    await flush()
    expect(panels.agentId).toBeNull()
  })
})
