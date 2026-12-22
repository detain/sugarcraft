import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, type Router } from 'vue-router'
import SessionSidebar from '../SessionSidebar.vue'
import { flush } from '../../__tests__/fakes'
import { createAppRouter } from '../../router'
import { Wire } from '../../stores/agents/__tests__/harness'
import { usePanelsStore } from '../../stores/agents/panels'
import { useConnectionStore } from '../../stores/connection'
import { useSessionsStore } from '../../stores/sessions'
import { useSessionTreeStore } from '../../stores/sessionTree'
import { readJson, writeJson } from '../../stores/storage'

/** The sidebar's "Show sub-agents": sessions as a tree, read as it is unfolded. */

function session(id: string, extra: Record<string, unknown> = {}): Record<string, unknown> {
  return { id, name: `name ${id}`, status: 'closed', kind: 'chat', parentId: null, updatedAt: '2026-10-17 00:00:00', children: { total: 0, running: 0 }, ...extra }
}

function run(runId: string, extra: Record<string, unknown> = {}): Record<string, unknown> {
  return { runId, kind: 'subagent', agent: 'explore', description: `look at ${runId}`, status: 'complete', startedAt: 1_000, finishedAt: 4_000, childSessionId: null, children: 0, transcript: 'available', ...extra }
}

function page(items: Record<string, unknown>[], extra: Record<string, unknown> = {}): Record<string, unknown> {
  return { items, nextCursor: null, total: items.length, running: 0, ...extra }
}

let wire: Wire
let router: Router

async function open(items: Record<string, unknown>[], nested = true) {
  if (nested) writeJson('sessions.showNested', true)
  await wire.connect(() => useSessionsStore())
  await wire.answer('session.list', { items, nextCursor: null })
  router = createAppRouter(createMemoryHistory())
  await router.push('/')
  const wrapper = mount(SessionSidebar, { props: { activeId: null }, global: { plugins: [router] }, attachTo: document.body })
  const keys = (): (string | undefined)[] => wrapper.findAll('[data-tree-key]').map((line) => line.attributes('data-tree-key'))
  const focused = (): string | undefined => (document.activeElement as HTMLElement | null)?.dataset.treeKey
  const press = async (key: string, options: Record<string, unknown> = {}): Promise<void> => {
    document.activeElement?.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...options }))
    await flush()
  }
  const expand = async (id: string, answer: Record<string, unknown>): Promise<void> => {
    await wrapper.find(`[data-testid="expand-${id}"]`).trigger('click')
    await wire.answer('session.children', answer)
  }
  return { wrapper, keys, focused, press, expand }
}

beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
  wire = new Wire()
})

afterEach(() => {
  vi.useRealTimers()
  document.body.innerHTML = ''
})

describe('the switch', () => {
  it('is off until ticked, leaves the list as it was, and is remembered', async () => {
    const { wrapper } = await open([session('s1', { children: undefined })], false)
    const list = wrapper.find('[data-testid="session-list"]')
    expect(list.attributes('role')).toBeUndefined()
    expect(wrapper.find('[data-testid="expand-s1"]').exists()).toBe(false)
    expect(wire.sent('session.list').map((frame) => frame.params)).toEqual([{ limit: 200, pinnedFirst: true }])

    // Counting is work for the server, so it is asked for only now.
    await wrapper.find('[data-testid="show-nested"]').setValue(true)
    expect(wire.sent('session.list').at(-1)?.params).toEqual({ limit: 200, pinnedFirst: true, runs: true })
    await wire.answer('session.list', { items: [session('s1', { children: { total: 3, running: 1 } })], nextCursor: null })
    expect(list.attributes('role')).toBe('tree')
    expect(wrapper.find('[data-testid="expand-s1"]').text()).toContain('3')
    expect(wrapper.find('[data-testid="runs-going"]').exists()).toBe(true)
    expect(readJson('sessions.showNested', false)).toBe(true)
    expect(wire.sent('session.children')).toHaveLength(0)
  })

  it('makes a search find sub-agents, which name their session', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true, advanceTimeDelta: 1 })
    const { wrapper } = await open([session('s1')])
    await wrapper.find('input[type="search"]').setValue('token')
    await vi.advanceTimersByTimeAsync(300)
    expect(wire.sent('session.list').at(-1)?.params).toMatchObject({ find: 'token', nested: true })
    await wire.answer('session.list', { items: [session('c1', { kind: 'subagent', parentId: 's1', parentName: 'name s1' })], nextCursor: null })
    expect(wrapper.find('[data-testid="session-parent"]').text()).toContain('name s1')

    await wrapper.find('[data-testid="show-nested"]').setValue(false)
    await vi.advanceTimersByTimeAsync(300)
    expect(wire.sent('session.list').at(-1)?.params).not.toHaveProperty('nested')
  })
})

describe('unfolding', () => {
  it('reads a level when it is unfolded and not before', async () => {
    const { wrapper, keys, expand } = await open([session('s1', { children: { total: 2, running: 0 } }), session('s2')])
    expect(wrapper.find('[data-testid="expand-s2"]').exists()).toBe(false)
    await expand('s1', page([run('r1', { children: 1 }), run('r2')]))
    expect(wire.sent('session.children').map((frame) => frame.params)).toEqual([{ sessionId: 's1', limit: 50 }])
    expect(keys()).toEqual(['s1', 's1/r1', 's1/r2', 's2'])

    await wrapper.find('[data-testid="tree-toggle"]').trigger('click')
    expect(wire.sent('session.children').at(-1)?.params).toEqual({ sessionId: 's1', limit: 50, parentRunId: 'r1' })
    await wire.answer('session.children', page([run('r3')]))
    expect(keys()).toEqual(['s1', 's1/r1', 's1/r3', 's1/r2', 's2'])
    expect(wrapper.findAll('[data-tree-key]').map((line) => line.attributes('aria-level'))).toEqual(['1', '2', '3', '2', '1'])
  })

  it('shows 50 at a time and says how many are left', async () => {
    const { wrapper, expand, focused } = await open([session('s1', { children: { total: 60, running: 0 } })])
    const runs = Array.from({ length: 60 }, (_, i) => run(`r${i}`))
    await expand('s1', page(runs.slice(0, 50), { nextCursor: 'r49', total: 60 }))
    const more = wrapper.find('[data-kind="more"]')
    expect(more.text()).toBe('Show 10 more')
    ;(more.element as HTMLElement).focus()
    await more.find('button').trigger('click')
    expect(wire.sent('session.children').at(-1)?.params).toMatchObject({ cursor: 'r49' })
    // One of them moved and comes again: it is listed once.
    await wire.answer('session.children', page([run('r3'), ...runs.slice(50)], { total: 60 }))
    await flush()
    expect(wrapper.findAll('[data-kind="run"]')).toHaveLength(60)
    expect(wrapper.find('[data-kind="more"]').exists()).toBe(false)
    expect(focused()).toBe('s1/r50')
  })

  it('offers to try again where a level could not be read, and leaves the rest alone', async () => {
    const { wrapper, keys } = await open([session('s1', { children: { total: 1, running: 0 } }), session('s2')])
    await wrapper.find('[data-testid="expand-s1"]').trigger('click')
    await wire.fail('session.children', -32000, 'internal')
    expect(keys()).toEqual(['s1', 's1#failed', 's2'])
    expect(wrapper.find('[data-testid="sidebar-error"]').exists()).toBe(false)
    await wrapper.find('[data-kind="failed"] button').trigger('click')
    await wire.answer('session.children', page([run('r1')]))
    expect(keys()).toEqual(['s1', 's1/r1', 's2'])
  })
})

describe('keeping up', () => {
  it('re-reads what is unfolded every 5 seconds while the page is visible', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true, advanceTimeDelta: 1 })
    const { wrapper, keys, expand } = await open([session('s1', { children: { total: 1, running: 1 } })])
    await expand('s1', page([run('r1', { status: 'running', finishedAt: null })], { running: 1 }))
    const asked = wire.sent('session.children').length
    await vi.advanceTimersByTimeAsync(5100)
    expect(wire.sent('session.children')).toHaveLength(asked + 1)
    await wire.answer('session.children', page([run('r2'), run('r1')]))
    expect(keys()).toEqual(['s1', 's1/r2', 's1/r1'])
    expect(wrapper.find('[data-testid="runs-going"]').exists()).toBe(false)

    const hidden = vi.spyOn(document, 'visibilityState', 'get').mockReturnValue('hidden')
    await vi.advanceTimersByTimeAsync(11_000)
    expect(wire.sent('session.children')).toHaveLength(asked + 1)
    hidden.mockRestore()
  })

  it('hears of a run at once: the level when it is unfolded, the count when it is not', async () => {
    const { wrapper, expand } = await open([session('s1', { children: { total: 1, running: 0 } }), session('s2')])
    await expand('s1', page([run('r1')]))
    wire.event('s1', 'subagent.started', { id: 'r2' })
    await flush()
    expect(wire.sent('session.children').at(-1)?.params).toEqual({ sessionId: 's1', limit: 50 })
    await wire.answer('session.children', page([run('r2', { status: 'running' }), run('r1')], { running: 1 }))
    expect(wrapper.findAll('[data-kind="run"]')).toHaveLength(2)

    wire.event('s2', 'subagent.started', { id: 'r9' })
    await flush()
    expect(wire.sent('session.children').at(-1)?.params).toEqual({ sessionId: 's2', limit: 1 })
    await wire.answer('session.children', page([run('r9')], { running: 1 }))
    expect(wrapper.find('[data-testid="expand-s2"]').text()).toContain('1')
  })

  it('forgets everything at sign-out', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{"ok":true}', { status: 200 })))
    const { expand } = await open([session('s1', { children: { total: 1, running: 0 } })])
    await expand('s1', page([run('r1')]))
    await useConnectionStore().signOut()
    expect(useSessionTreeStore().branches).toEqual({})
    expect(useSessionTreeStore().showNested).toBe(true)
    vi.unstubAllGlobals()
  })
})

describe('the keys', () => {
  async function unfolded() {
    const tree = await open([session('s1', { children: { total: 2, running: 0 } }), session('s2', { updatedAt: '2026-10-16 00:00:00' })])
    await tree.expand('s1', page([run('r1', { children: 1 }), run('r2')]))
    ;(tree.wrapper.find('[data-tree-key="s1"]').element as HTMLElement).focus()
    return tree
  }

  it('has one tab stop, which follows the keys', async () => {
    const { wrapper, press } = await unfolded()
    const stops = (): (string | undefined)[] => wrapper.findAll('[data-testid="session-list"] [tabindex="0"]').map((line) => line.attributes('data-tree-key'))
    expect(stops()).toEqual(['s1'])
    await press('ArrowDown')
    expect(stops()).toEqual(['s1/r1'])
    expect(wrapper.findAll('[data-testid="session-list"] a:not([tabindex="-1"]), [data-testid="session-list"] button:not([tabindex="-1"])')).toHaveLength(0)
  })

  it('moves over what is visible with Up, Down, Home and End', async () => {
    const { press, focused } = await unfolded()
    await press('ArrowUp')
    expect(focused()).toBe('s1')
    await press('ArrowDown')
    await press('ArrowDown')
    expect(focused()).toBe('s1/r2')
    await press('End')
    expect(focused()).toBe('s2')
    await press('ArrowDown')
    expect(focused()).toBe('s2')
    await press('Home')
    expect(focused()).toBe('s1')
  })

  it('unfolds and enters with Right, folds and leaves with Left', async () => {
    const { press, focused, keys, wrapper } = await unfolded()
    await press('ArrowRight')
    expect(focused()).toBe('s1/r1')
    await press('ArrowRight')
    await wire.answer('session.children', page([run('r3')]))
    expect(focused()).toBe('s1/r1')
    await press('ArrowRight')
    expect(focused()).toBe('s1/r3')
    await press('ArrowRight')
    expect(focused()).toBe('s1/r3')
    await press('ArrowLeft')
    expect(focused()).toBe('s1/r1')
    await press('ArrowLeft')
    expect(keys()).toEqual(['s1', 's1/r1', 's1/r2', 's2'])
    await press('ArrowLeft')
    expect(focused()).toBe('s1')
    await press('ArrowLeft')
    expect(keys()).toEqual(['s1', 's2'])
    expect(wrapper.find('[data-tree-key="s1"]').attributes('aria-expanded')).toBe('false')
  })

  it('opens with Enter, and the row menu with Shift+F10', async () => {
    const { press, wrapper, focused } = await unfolded()
    await press('Enter')
    expect(router.currentRoute.value.fullPath).toBe('/s/s1')
    await press('F10', { shiftKey: true })
    expect(wrapper.find('[data-testid="row-actions"]').exists()).toBe(true)
    await press('Escape')
    expect(wrapper.find('[data-testid="row-actions"]').exists()).toBe(false)
    expect(focused()).toBe('s1')
    await press('ArrowDown')
    await press('Enter')
    expect(router.currentRoute.value.fullPath).toBe('/s/s1/a/r1')
  })

  it('leaves j and k to the sessions', async () => {
    const { press, wrapper } = await unfolded()
    await wrapper.setProps({ activeId: 's1' })
    await press('ArrowDown')
    await press('j')
    expect(router.currentRoute.value.fullPath).toBe('/s/s2')
  })
})

describe('opening a run', () => {
  it('shows it in the Agents panel of its session, and closes the drawer', async () => {
    const { wrapper, expand } = await open([session('s1', { children: { total: 1, running: 0 } })])
    await expand('s1', page([run('r1')]))
    const panels = usePanelsStore()
    await wrapper.find('[data-kind="run"] a').trigger('click')
    await flush()
    expect(router.currentRoute.value.fullPath).toBe('/s/s1/a/r1')
    expect([panels.open, panels.active, panels.sessionId, panels.agentId]).toEqual([true, 'agents', 's1', 'r1'])

    // Closed meanwhile, and the address still the same.
    panels.closeAgent()
    await wrapper.find('[data-kind="run"] a').trigger('click')
    await flush()
    expect(panels.agentId).toBe('r1')
  })

  it('opens the saved session of a run whose log is gone, and the Workflows panel for a workflow', async () => {
    const { wrapper, expand } = await open([session('s1', { children: { total: 2, running: 0 } })])
    await expand('s1', page([run('r1', { transcript: 'expired', childSessionId: 'c1' }), run('w1', { kind: 'workflow', agent: '', transcript: 'none' })]))
    const links = wrapper.findAll('[data-kind="run"] a')
    await links[0]?.trigger('click')
    await flush()
    expect(router.currentRoute.value.fullPath).toBe('/s/c1')
    await links[1]?.trigger('click')
    await flush()
    expect(router.currentRoute.value.fullPath).toBe('/s/s1')
    expect(usePanelsStore().active).toBe('workflows')
  })
})
