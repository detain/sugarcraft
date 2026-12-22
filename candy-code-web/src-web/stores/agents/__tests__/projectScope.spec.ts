import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import type { BackgroundSession } from '../../../protocol/generated'
import { flush } from '../../../__tests__/fakes'
import { useAgentsStore } from '../agents'
import { useBackgroundStore } from '../background'
import { useWorkflowsStore } from '../workflows'
import { Wire } from './harness'

/**
 * Background runs, workflows and agents belong to a project, and the session
 * on screen may be of any project the server hosts: each list is that
 * session's, and one left behind never shows through.
 */
const bg = (bgId: string, over: Partial<BackgroundSession> = {}): BackgroundSession => ({ bgId, name: bgId, task: bgId, status: 'running', createdAt: '2026-12-22T00:00:00Z', outputBytes: 0, adopted: false, ...over })

let wire: Wire

beforeEach(() => {
  setActivePinia(createPinia())
  wire = new Wire()
})

describe('the background store', () => {
  it('asks for the project of the session shown, for its list and for everything done to a run', async () => {
    const store = useBackgroundStore()
    await wire.connect()
    expect(wire.sent('bg.list').map((frame) => frame.params)).toEqual([{}])
    await wire.answer('bg.list', { items: [bg('servers-own')] })
    void store.show('s1')
    expect(store.items).toEqual([])
    expect(wire.sent('bg.list')[1]?.params).toEqual({ sessionId: 's1' })
    await wire.answer('bg.list', { items: [bg('b1')] })
    expect(store.items.map((item) => item.bgId)).toEqual(['b1'])
    void store.loadOutput('b1')
    void store.stop('b1')
    void store.spawn('go')
    await flush()
    expect(wire.sent('bg.output')[0]?.params).toMatchObject({ sessionId: 's1', bgId: 'b1' })
    expect(wire.sent('bg.stop')[0]?.params).toMatchObject({ sessionId: 's1', bgId: 'b1' })
    expect(wire.sent('bg.spawn')[0]?.params).toMatchObject({ sessionId: 's1', task: 'go' })
  })

  it('drops the late list of the project left behind', async () => {
    const store = useBackgroundStore()
    await wire.connect()
    void store.show('s1')
    void store.show('s2')
    await flush()
    const [, first, second] = wire.sent('bg.list')
    wire.socket().answer({ items: [bg('two')] }, second?.id)
    wire.socket().answer({ items: [bg('one')] }, first?.id)
    await flush()
    expect(store.items.map((item) => item.bgId)).toEqual(['two'])
  })

  /** Events come from every project the server hosts and do not say which. */
  it('folds an event about a run it lists and asks again about one it does not', async () => {
    const store = useBackgroundStore()
    await wire.connect()
    void store.show('s1')
    await wire.answer('bg.list', { items: [bg('b1')] })
    wire.event(null, 'bg.status', { bgId: 'b1', status: 'stalled', previous: 'running' }, false)
    expect(store.byId.b1?.status).toBe('stalled')
    expect(wire.sent('bg.list')).toHaveLength(2)

    for (const id of ['x1', 'x2', 'x3']) wire.event(null, 'bg.started', { ...bg(id) }, false)
    expect(store.items.map((item) => item.bgId)).toEqual(['b1'])
    expect(wire.sent('bg.list')).toHaveLength(3)
    await wire.answer('bg.list', { items: [bg('b1'), bg('x1')] })
    expect(wire.sent('bg.list')).toHaveLength(4)
    await wire.answer('bg.list', { items: [bg('b1'), bg('x1')] })
    expect(store.items.map((item) => item.bgId)).toEqual(['b1', 'x1'])
    expect(wire.sent('bg.list')).toHaveLength(4)
  })
})

describe('the workflow and agent stores', () => {
  it('list the workflows of the session shown and name it for a run\'s status and pause', async () => {
    const store = useWorkflowsStore()
    await wire.connect()
    await wire.answer('workflow.list', { available: true, items: [{ name: 'servers-own' }] })
    void store.load('s1')
    expect(store.names).toEqual([])
    void store.load('s2')
    await flush()
    const [, first, second] = wire.sent('workflow.list')
    expect([first?.params, second?.params]).toEqual([{ sessionId: 's1' }, { sessionId: 's2' }])
    wire.socket().answer({ available: true, items: [{ name: 'two' }] }, second?.id)
    wire.socket().answer({ available: true, items: [{ name: 'one' }] }, first?.id)
    await flush()
    expect(store.names).toEqual(['two'])
    void store.status('s2', 'wf-1')
    void store.pause('s2', 'wf-1')
    await flush()
    expect(wire.sent('workflow.status')[0]?.params).toEqual({ sessionId: 's2', workflowId: 'wf-1' })
    expect(wire.sent('workflow.pause')[0]?.params).toMatchObject({ sessionId: 's2', workflowId: 'wf-1' })
  })

  it('offers the agents of the session shown, asked for once per session', async () => {
    const store = useAgentsStore()
    await wire.connect()
    void store.refreshCatalogue('s1')
    void store.refreshCatalogue('s1')
    await wire.answer('agents.list', { items: [{ name: 'one', mode: 'primary', color: '#112233' }] })
    expect(wire.sent('agents.list').map((frame) => frame.params)).toEqual([{ sessionId: 's1' }])
    void store.refreshCatalogue('s2')
    await wire.answer('agents.list', { items: [{ name: 'two', mode: 'primary' }] })
    expect(store.primaryRoster).toEqual(['two'])
    expect(store.colorFor('x', 'one')).toBeNull()

    void store.refreshCatalogue('gone')
    await wire.fail('agents.list', -32004, 'session_root_missing')
    expect(store.primaryRoster).toEqual([])
  })
})
