import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { useBackgroundStore } from '../../../stores/agents/background'
import { Wire } from '../../../stores/agents/__tests__/harness'
import BackgroundPanel from '../BackgroundPanel.vue'

/** A run started here belongs to the session on screen, whose agent gets its result unless told otherwise. */
const bg = (bgId: string, tags: string[]) => ({ bgId, name: bgId, task: bgId, status: 'running', createdAt: '2026-12-22T00:00:00Z', outputBytes: 0, adopted: false, tags })

let pinia: ReturnType<typeof createPinia>
let wire: Wire

beforeEach(() => {
  pinia = createPinia()
  setActivePinia(pinia)
  wire = new Wire()
})

async function open(scopes: string[], sessionId: string | null = 's1') {
  await wire.connect(() => useBackgroundStore(), { principal: { kind: 'owner', scopes } })
  void useBackgroundStore().show(sessionId)
  await flushPromises()
  await wire.answer('bg.list', { items: [bg('mine', ['parent:s1']), bg('other', ['parent:s2'])] })
  const wrapper = mount(BackgroundPanel, { props: { sessionId }, global: { plugins: [pinia] } })
  await flushPromises()
  return wrapper
}

const box = (wrapper: Awaited<ReturnType<typeof open>>) => wrapper.find('[data-testid="bg-auto-deliver"]')

describe('BackgroundPanel and the session on screen', () => {
  it('starts a run from the session shown and marks the runs it started', async () => {
    const wrapper = await open(['read', 'write'])
    expect(wrapper.findAll('[data-testid="bg-item"]').map((item) => item.find('[data-testid="bg-own"]').exists())).toEqual([true, false])
    await wrapper.find('[data-testid="bg-task"]').setValue('look around')
    await wrapper.find('form.spawn').trigger('submit')
    expect(wire.sent('bg.spawn')[0]?.params).toMatchObject({ sessionId: 's1', task: 'look around' })
  })

  it('shows and changes whether results reach the agent on their own', async () => {
    const wrapper = await open(['read', 'write'])
    expect(wire.sent('bg.autoDeliver')[0]?.params).toMatchObject({ sessionId: 's1' })
    expect(wire.sent('bg.autoDeliver')[0]?.params).not.toHaveProperty('enabled')
    expect(box(wrapper).exists()).toBe(false)
    await wire.answer('bg.autoDeliver', { sessionId: 's1', enabled: true })
    await flushPromises()
    expect((box(wrapper).element as HTMLInputElement).checked).toBe(true)

    await box(wrapper).setValue(false)
    expect(wire.sent('bg.autoDeliver')[1]?.params).toMatchObject({ sessionId: 's1', enabled: false })
    await wire.fail('bg.autoDeliver', -32010, 'draining', 'the server is shutting down')
    await flushPromises()
    expect((box(wrapper).element as HTMLInputElement).checked).toBe(true)
    expect(wrapper.find('[role="alert"]').text()).toContain('shutting down')
  })

  it('asks for the setting of each session it shows, and never without write scope', async () => {
    const wrapper = await open(['read', 'write'])
    await wire.answer('bg.autoDeliver', { sessionId: 's1', enabled: false })
    await wrapper.setProps({ sessionId: 's2' })
    await flushPromises()
    expect(box(wrapper).exists()).toBe(false)
    expect(wire.sent('bg.autoDeliver').at(-1)?.params).toMatchObject({ sessionId: 's2' })
  })

  it('hides the switch from a client that may only read', async () => {
    const wrapper = await open(['read'])
    expect(wire.sent('bg.autoDeliver')).toHaveLength(0)
    expect(box(wrapper).exists()).toBe(false)
    expect(wrapper.find('form.spawn').exists()).toBe(false)
  })
})
