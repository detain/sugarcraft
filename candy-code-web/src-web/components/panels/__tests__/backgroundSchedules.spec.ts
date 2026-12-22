import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { everyLabel } from '../../../stores/agents/schedules'
import { Wire } from '../../../stores/agents/__tests__/harness'
import { useBackgroundStore } from '../../../stores/agents/background'
import type { Schedule } from '../../../protocol/generated'
import BackgroundPanel from '../BackgroundPanel.vue'

/**
 * The panel's Schedules section: the project's rows as `schedules.list` gives
 * them, changed with `schedules.set`. It never runs `/schedules`, which would
 * write the listing into the conversation each time the panel opens.
 */
const row = (name: string, over: Partial<Schedule> = {}): Schedule => ({ name, enabled: true, kind: 'task', bound: true, everySeconds: 86_400, nextDue: 1_792_000_000, prompt: `do ${name}`, last: null, busy: null, ...over })

const LIST = {
  items: [
    row('nightly', { last: { action: 'fired', at: 1_791_900_000 } }),
    row('parked', { enabled: false, everySeconds: 21_600, kind: 'heartbeat' }),
    row('homeless', { bound: false, prompt: '' }),
  ],
  elsewhere: 2,
  problems: 1,
}

let pinia: ReturnType<typeof createPinia>
let wire: Wire

beforeEach(() => {
  pinia = createPinia()
  setActivePinia(pinia)
  wire = new Wire()
})

async function openPanel(scopes: string[] = ['read', 'write', 'approve', 'admin'], sessionId: string | null = 's1') {
  await wire.connect(() => useBackgroundStore(), { principal: { kind: 'owner', scopes } })
  await wire.answer('bg.list', { items: [] })
  const wrapper = mount(BackgroundPanel, { props: { sessionId }, global: { plugins: [pinia] } })
  await flushPromises()
  await wire.answer('schedules.list', LIST)
  await flushPromises()
  return wrapper
}

const names = (wrapper: Awaited<ReturnType<typeof openPanel>>) => wrapper.findAll('[data-testid="bg-schedule"]').map((item) => item.attributes('data-name'))

describe('BackgroundPanel schedules section', () => {
  it('shows the rows of the session on screen and runs no command for them', async () => {
    const wrapper = await openPanel()
    expect(wire.sent('schedules.list').map((frame) => frame.params)).toEqual([{ sessionId: 's1' }])
    expect(wire.sent('command.exec')).toHaveLength(0)
    expect(names(wrapper)).toEqual(['nightly', 'parked', 'homeless'])
    const [nightly, parked, homeless] = wrapper.findAll('[data-testid="bg-schedule"]').map((item) => item.text())
    expect(nightly).toContain('every 1d, next')
    expect(nightly).toContain('do nightly')
    expect(nightly).toContain('last run')
    expect(parked).toContain('quiet check')
    expect(parked).toContain('off, every 6h')
    expect(homeless).toContain('never runs')
    expect(wrapper.find('[data-testid="bg-schedules-elsewhere"]').text()).toContain('2')
    expect(wrapper.find('[data-testid="bg-schedules-problems"]').text()).toContain('1')
  })

  it('disables, enables and deletes a row and shows the list the server answers', async () => {
    const wrapper = await openPanel()
    expect(wrapper.find('[data-testid="bg-schedule-toggle-parked"]').text()).toBe('Enable')
    await wrapper.find('[data-testid="bg-schedule-toggle-nightly"]').trigger('click')
    expect(wire.sent('schedules.set')[0]?.params).toMatchObject({ sessionId: 's1', action: 'disable', name: 'nightly' })
    await wire.answer('schedules.set', { ...LIST, message: 'ok', items: [row('nightly', { enabled: false })] })
    await flushPromises()
    expect(names(wrapper)).toEqual(['nightly'])
    expect(wrapper.find('[data-testid="bg-schedule-toggle-nightly"]').text()).toBe('Enable')

    await wrapper.find('[data-testid="bg-schedule-delete-nightly"]').trigger('click')
    expect(wire.sent('schedules.set')[1]?.params).toMatchObject({ action: 'delete', name: 'nightly' })
    await wire.fail('schedules.set', -32004, 'schedule_not_found', 'no schedule nightly')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('no schedule nightly')
    expect(names(wrapper)).toEqual(['nightly'])
  })

  it('adds a schedule and keeps what was typed when it is refused', async () => {
    const wrapper = await openPanel()
    await wrapper.find('[data-testid="bg-schedules-add"]').trigger('click')
    await wrapper.find('[data-testid="bg-schedule-name"]').setValue('hourly')
    await wrapper.find('[data-testid="bg-schedule-interval"]').setValue('15x')
    await wrapper.find('[data-testid="bg-schedule-prompt"]').setValue(' look around ')
    await wrapper.find('[data-testid="bg-schedule-form"]').trigger('submit')
    expect(wire.sent('schedules.set')[0]?.params).toMatchObject({ sessionId: 's1', action: 'add', name: 'hourly', interval: '15x', prompt: 'look around', heartbeat: false })
    await wire.fail('schedules.set', -32602, 'schedule_refused', 'Not an interval: 15x')
    await flushPromises()
    expect((wrapper.find('[data-testid="bg-schedule-prompt"]').element as HTMLTextAreaElement).value).toBe(' look around ')
    await wrapper.find('[data-testid="bg-schedule-interval"]').setValue('1h')
    await wrapper.find('[data-testid="bg-schedule-form"]').trigger('submit')
    await wire.answer('schedules.set', { ...LIST, message: 'ok', items: [row('hourly')] })
    await flushPromises()
    expect(names(wrapper)).toEqual(['hourly'])
    expect(wrapper.find('[data-testid="bg-schedule-form"]').exists()).toBe(false)
  })

  it('reads the list again when a schedule\'s run starts or ends, and not for other runs or once closed', async () => {
    const wrapper = await openPanel()
    const run = { bgId: 'b1', name: 'x', task: 'x', status: 'running', createdAt: '2026-12-22T00:00:00Z', outputBytes: 0, adopted: false }
    wire.event(null, 'bg.started', { ...run, tags: [] }, false)
    expect(wire.sent('schedules.list')).toHaveLength(1)
    wire.event(null, 'bg.started', { ...run, tags: ['schedule', 'schedule:nightly'] }, false)
    expect(wire.sent('schedules.list')).toHaveLength(2)
    wire.event(null, 'bg.completed', { ...run, status: 'completed', tags: ['schedule', 'schedule:nightly'] }, false)
    expect(wire.sent('schedules.list')).toHaveLength(3)
    wrapper.unmount()
    wire.event(null, 'bg.started', { ...run, tags: ['schedule'] }, false)
    expect(wire.sent('schedules.list')).toHaveLength(3)
  })

  it('drops the answer for the session left behind', async () => {
    const wrapper = await openPanel()
    await wrapper.setProps({ sessionId: 's2' })
    const late = wire.sent('schedules.list')[1]
    expect(late?.params).toEqual({ sessionId: 's2' })
    expect(names(wrapper)).toEqual([])
    await wrapper.setProps({ sessionId: 's3' })
    await wire.answer('schedules.list', { items: [row('three')], elsewhere: 0, problems: 0 })
    wire.socket().answer({ items: [row('two')], elsewhere: 0, problems: 0 }, late?.id)
    await flushPromises()
    expect(names(wrapper)).toEqual(['three'])
  })

  it('without a session shows the server\'s own project; without write scope the rows carry no buttons', async () => {
    const wrapper = await openPanel(['read'], null)
    expect(wire.sent('schedules.list')[0]?.params).toEqual({})
    expect(names(wrapper)).toHaveLength(3)
    expect(wrapper.find('[data-testid="bg-schedule-toggle-nightly"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="bg-schedule-delete-nightly"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="bg-schedules-add"]').exists()).toBe(false)
  })

  it('writes a cadence the way the server reads one', () => {
    expect([90, 900, 7200, 86_400, 86_460].map(everyLabel)).toEqual(['90s', '15m', '2h', '1d', '1441m'])
  })
})
