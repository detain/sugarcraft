import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAgentsStore } from '../../../stores/agents/agents'
import { Wire } from '../../../stores/agents/__tests__/harness'
import AgentsPanel from '../AgentsPanel.vue'
import RunningAgentsLine from '../RunningAgentsLine.vue'

/** One action on several runs, and the moment a finished run stays in the running list. */

const SCOPES = { principal: { kind: 'owner', scopes: ['read', 'write'] } }
const ALL = ['cancel', 'pause', 'resume', 'background']
const row = (id: string, extra: Record<string, unknown> = {}) => ({
  id, name: id, op: 'progress', seq: 2, tail: '', parentCallId: 'c1', kind: 'agent', acceptsMessages: true, refusal: null, messagesAs: 'user', controls: ALL, workflowRunId: null, ...extra,
})
const ROWS = [
  row('a1'),
  row('a2', { parentAgentId: 'a1', controls: ['cancel', 'pause', 'resume'] }),
  row('wf', { kind: 'workflow', workflowRunId: 'plan-1', refusal: 'workflow', messagesAs: null, controls: ['cancel'] }),
  row('old', { op: 'finished', outcome: 'complete', controls: [] }),
]

let pinia: ReturnType<typeof createPinia>
let wire: Wire

beforeEach(() => {
  pinia = createPinia()
  setActivePinia(pinia)
  wire = new Wire()
  vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval', 'setTimeout', 'clearTimeout'], shouldAdvanceTime: true })
})
afterEach(() => {
  vi.useRealTimers()
})

async function panel(hello: Record<string, unknown> = SCOPES) {
  await wire.connect(() => {}, hello)
  const wrapper = mount(AgentsPanel, { props: { sessionId: 's1' }, global: { plugins: [pinia] } })
  await flushPromises()
  await wire.answer('agents.subtree', { items: ROWS })
  await wire.answer('agents.subtree', { items: [] })
  await flushPromises()
  return wrapper
}
type Panel = Awaited<ReturnType<typeof panel>>
const button = (wrapper: Panel, name: string) => wrapper.find(`[data-testid="agent-group-${name}"]`)
const targets = (method: string) => wire.sent(method).map((frame) => (frame.params as { agentId: string }).agentId)

describe('one action on several runs', () => {
  it('counts for each action the ticked runs that take it', async () => {
    const wrapper = await panel()
    expect(wrapper.findAll('[data-testid="agent-tick"]').map((box) => box.attributes('data-tick-id')).sort()).toEqual(['a1', 'a2', 'wf'])
    expect(button(wrapper, 'stop').exists()).toBe(false)
    await wrapper.find('[data-testid="agent-tick-all"]').setValue(true)
    expect(['message', 'background', 'stop'].map((name) => button(wrapper, name).text())).toEqual(['Message (2)', 'Background (1)', 'Stop (3)'])
    await wrapper.find('[data-tick-id="a1"]').trigger('change')
    expect(button(wrapper, 'background').exists()).toBe(false)
    expect(button(wrapper, 'stop').text()).toBe('Stop (2)')
  })

  it('asks once more before it stops them, and names the ones that refused', async () => {
    const wrapper = await panel()
    await wrapper.find('[data-testid="agent-tick-all"]').setValue(true)
    await button(wrapper, 'stop').trigger('click')
    expect(targets('agents.control')).toEqual([])
    expect(button(wrapper, 'stop').text()).toBe('Really stop 3?')
    await button(wrapper, 'stop').trigger('click')
    await wire.answer('agents.control', { agentId: 'a1', status: 'queued' })
    // The nested one ended with the run that made it: no failure to speak of.
    await wire.fail('agents.control', -32009, 'agent_finished', 'a2 has already finished')
    await wire.fail('agents.control', -32009, 'agent_control_refused', 'no such daemon')
    expect(targets('agents.control')).toEqual(['a1', 'a2', 'wf'])
    expect(wrapper.find('[data-testid="agent-group-refused"]').text()).toBe('wf: no such daemon')
  })

  it('does not take a double click for the question and its answer', async () => {
    const wrapper = await panel()
    await wrapper.find('[data-testid="agent-tick-all"]').setValue(true)
    await button(wrapper, 'stop').trigger('click', { detail: 1 })
    await button(wrapper, 'stop').trigger('click', { detail: 2 })
    expect(targets('agents.control')).toEqual([])
    expect(button(wrapper, 'stop').text()).toBe('Really stop 3?')
  })

  it('takes the question back when the choice changes', async () => {
    const wrapper = await panel()
    await wrapper.find('[data-testid="agent-tick-all"]').setValue(true)
    await button(wrapper, 'stop').trigger('click')
    await wrapper.find('[data-tick-id="a1"]').trigger('change')
    expect(button(wrapper, 'stop').text()).toBe('Stop (2)')
    expect(targets('agents.control')).toEqual([])
  })

  it('sends one message to each that reads one', async () => {
    const wrapper = await panel()
    await wrapper.find('[data-testid="agent-tick-all"]').setValue(true)
    await button(wrapper, 'message').trigger('click')
    expect(wrapper.find('[data-testid="agent-limits"]').text()).toContain('never in the middle of a call')
    expect(wrapper.find('[data-testid="agent-group-silent"]').text(), 'said before anybody types').toBe('Not sent to wf: A message goes to one step of a workflow, not to the workflow. Open its steps.')
    await wrapper.find('[data-testid="agent-input"]').setValue('leave the changelog alone')
    await wrapper.find('[data-testid="agent-send"]').trigger('click')
    await wire.answer('agents.message', { agentId: 'a1', status: 'queued', msgId: 'm1', from: 'user' })
    await wire.fail('agents.message', -32009, 'run_finished', 'it has finished')
    expect(targets('agents.message')).toEqual(['a1', 'a2'])
    expect(wrapper.find('[data-testid="agent-input"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="agent-group-refused"]').text()).toBe('a2: it has finished')
    expect(useAgentsStore().transcript('s1', 'a1').pending).toHaveLength(1)
    expect(useAgentsStore().transcript('s1', 'a2').pending).toHaveLength(0)
  })

  it('offers nothing of it without write scope', async () => {
    const wrapper = await panel({ principal: { kind: 'viewer', scopes: ['read'] } })
    expect(wrapper.findAll('[data-testid="agent-node"]')).toHaveLength(4)
    expect(wrapper.find('[data-testid="agent-group"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid="agent-tick"]')).toHaveLength(0)
  })
})

describe('a finished run in the running list', () => {
  it('stays for the time the setting gives it, then only in the tree', async () => {
    await wire.connect(() => {}, SCOPES)
    const wrapper = mount(RunningAgentsLine, { props: { sessionId: 's1' }, global: { plugins: [pinia] } })
    await flushPromises()
    await wire.answer('agents.subtree', { items: ROWS })
    await wire.answer('agents.subtree', { items: [] })
    await wire.answer('settings.get', { scope: 'effective', values: { agentListLingerSeconds: { value: 3 } } })
    const listed = () => wrapper.findAll('[data-testid="running-agents-row"]').map((one) => `${one.attributes('data-agent-id')}:${one.attributes('data-status')}`).sort()
    expect(listed()).toEqual(['a1:running', 'a2:running', 'wf:running'])

    const agents = useAgentsStore()
    agents.seeds = { s1: ROWS.map((one) => (one.id === 'a2' ? { ...one, op: 'finished', outcome: 'failed', seq: 3, controls: [] } : one)) }
    await flushPromises()
    expect(listed()).toEqual(['a1:running', 'a2:failed', 'wf:running'])
    expect(wrapper.find('[data-testid="running-agents-count"]').text()).toContain('2')
    await vi.advanceTimersByTimeAsync(2500)
    expect(listed()).toContain('a2:failed')
    await vi.advanceTimersByTimeAsync(1000)
    expect(listed()).toEqual(['a1:running', 'wf:running'])
    expect(agents.seed('s1').map((one) => one.id)).toContain('a2')
  })
})
