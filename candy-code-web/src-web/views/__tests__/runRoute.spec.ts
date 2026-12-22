import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, RouterView } from 'vue-router'
import AgentsPanel from '../../components/agents/AgentsPanel.vue'
import { flush } from '../../__tests__/fakes'
import { sessionIdOf } from '../../lib/route'
import { createAppRouter } from '../../router'
import { Wire } from '../../stores/agents/__tests__/harness'
import { usePanelsStore } from '../../stores/agents/panels'

/** `/s/:id/a/:runId`: a session with one of its runs open. */

let wire: Wire

beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
  wire = new Wire()
})

describe('the address of a run', () => {
  it('shows the session and opens the run; the address follows the panel', async () => {
    await wire.connect()
    const panels = usePanelsStore()
    panels.sessionId = 'other'
    panels.openAgent('old')
    const router = createAppRouter(createMemoryHistory())
    await router.push('/s/s1/a/r1')
    const wrapper = mount(RouterView, { global: { plugins: [router], stubs: { Composer: true, Transcript: true, StatusBar: true } } })
    await flush()
    expect(router.currentRoute.value.name).toBe('run')
    expect(sessionIdOf(router.currentRoute.value)).toBe('s1')
    expect([panels.open, panels.active, panels.sessionId, panels.agentId]).toEqual([true, 'agents', 's1', 'r1'])

    panels.openAgent('r2')
    await flush()
    expect(router.currentRoute.value.fullPath).toBe('/s/s1/a/r2')
    panels.closeAgent()
    await flush()
    expect(router.currentRoute.value.fullPath).toBe('/s/s1')
    wrapper.unmount()
  })
})

describe('leaving the address of a run', () => {
  it('closes the run when the session stays, and leaves the next session\'s own alone', async () => {
    await wire.connect()
    const panels = usePanelsStore()
    const router = createAppRouter(createMemoryHistory())
    await router.push('/s/s1')
    const wrapper = mount(RouterView, { global: { plugins: [router], stubs: { Composer: true, Transcript: true, StatusBar: true } } })
    await router.push('/s/s1/a/r1')
    await flush()
    expect(panels.agentId).toBe('r1')

    router.back()
    await flush()
    await flush()
    expect(router.currentRoute.value.fullPath).toBe('/s/s1')
    expect(panels.agentId).toBeNull()

    await router.push('/s/s1/a/r1')
    await flush()
    await router.push('/s/s2/a/r2')
    await flush()
    expect([panels.sessionId, panels.agentId]).toEqual(['s2', 'r2'])
    wrapper.unmount()
  })
})

describe('a run the session has no event of', () => {
  const record = { runId: 'r1', kind: 'background', agent: 'explore', description: 'look', status: 'running', startedAt: 1_000, finishedAt: null, childSessionId: null, children: 0, transcript: 'available' }

  it('is named as not found when there is no record of it either', async () => {
    await wire.connect()
    const panels = usePanelsStore()
    panels.openAgent('nope', 's1')
    const wrapper = mount(AgentsPanel, { props: { sessionId: 's1' } })
    await flush()
    expect(wrapper.find('[data-testid="agent-missing"]').exists()).toBe(false)
    await wire.answer('session.children', { items: [], nextCursor: null, total: 0, running: 0 })
    expect(wrapper.find('[data-testid="agent-missing"]').text()).toContain('nope')
    panels.closeAgent()
    await flush()
    expect(wrapper.find('[data-testid="agent-missing"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('is shown by its stored record, which is read again while it goes', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true, advanceTimeDelta: 1 })
    await wire.connect()
    const panels = usePanelsStore()
    panels.openAgent('r1', 's1')
    const wrapper = mount(AgentsPanel, { props: { sessionId: 's1' } })
    await flush()
    expect(wire.sent('session.children').at(-1)?.params).toEqual({ sessionId: 's1', runId: 'r1' })
    await wire.answer('session.children', { items: [record], nextCursor: null, total: 1, running: 1 })
    expect(wrapper.find('[data-testid="agent-view"]').attributes('data-status')).toBe('running')
    expect(wrapper.text()).toContain('explore')

    await vi.advanceTimersByTimeAsync(5100)
    await wire.answer('session.children', { items: [{ ...record, status: 'lost' }], nextCursor: null, total: 1, running: 0 })
    expect(wrapper.find('[data-testid="agent-view"]').attributes('data-status')).toBe('failed')
    const asked = wire.sent('session.children').length
    await vi.advanceTimersByTimeAsync(11_000)
    expect(wire.sent('session.children')).toHaveLength(asked)
    wrapper.unmount()
    vi.useRealTimers()
  })
})
