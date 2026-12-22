import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { useAgentsStore } from '../../../stores/agents/agents'
import { usePanelsStore } from '../../../stores/agents/panels'
import { Wire } from '../../../stores/agents/__tests__/harness'
import { createState } from '../../../stores/reducer'
import WorkflowChip from '../WorkflowChip.vue'

/** The status bar's chip for the workflows that work. */

const row = (id: string, extra: Record<string, unknown> = {}) => ({
  id, name: 'workflow', op: 'progress', seq: 2, tail: '', parentCallId: '', kind: 'workflow', acceptsMessages: false, refusal: 'workflow',
  messagesAs: null, controls: ['cancel'], workflowRunId: `run-${id}`, ...extra,
})
const stage = (name: string, status: string) => ({ name, status, round: 1, error: null })
const RUN = { runId: 'run-w1', name: 'release', status: 'running', stages: [stage('port', 'started'), stage('check', 'pending')] }

let pinia: ReturnType<typeof createPinia>
let wire: Wire

beforeEach(() => {
  pinia = createPinia()
  setActivePinia(pinia)
  wire = new Wire()
})

async function chip(items: Record<string, unknown>[]) {
  await wire.connect(() => {}, { principal: { kind: 'viewer', scopes: ['read'] } })
  const wrapper = mount(WorkflowChip, { props: { state: createState('s1') }, global: { plugins: [pinia] } })
  await flushPromises()
  await wire.answer('agents.subtree', { items })
  await wire.answer('agents.subtree', { items })
  await flushPromises()
  return wrapper
}

describe('WorkflowChip', () => {
  it('names the one that works, moves with it, and opens it', async () => {
    const wrapper = await chip([row('w1')])
    await wire.answer('workflow.steps', { run: RUN, items: [], cursor: 0, more: false, messagesAs: 'user' })
    const button = wrapper.find('[data-testid="workflow-chip"]')
    expect(button.text()).toBe('⚙ wf release: port, stage 1 of 2')
    wire.event('s1', 'workflow.progress', { runId: 'run-w1', run: { ...RUN, stages: [stage('port', 'completed'), stage('check', 'started')] }, steps: [] }, false)
    await flushPromises()
    expect(button.text()).toBe('⚙ wf release: check, stage 2 of 2')
    wire.event('s1', 'workflow.progress', { runId: 'run-w1', run: { ...RUN, optionalFailed: 1, stages: [stage('port', 'failed'), stage('check', 'started')] }, steps: [] }, false)
    await flushPromises()
    expect(button.text()).toBe('⚙ wf release: check, stage 2 of 2 · 1 optional failed')
    await button.trigger('click')
    expect(usePanelsStore().active).toBe('agents')
    expect(usePanelsStore().agentId).toBe('w1')
  })

  it('counts several, follows none of them, and opens their list', async () => {
    const wrapper = await chip([row('w1'), row('w2')])
    expect(wrapper.text()).toBe('⚙ 2 workflows')
    expect(wire.sent('workflow.steps')).toHaveLength(0)
    await wrapper.find('[data-testid="workflow-chip"]').trigger('click')
    expect(usePanelsStore().active).toBe('workflows')
  })

  it('is not there without a working workflow, and goes when the last one ends', async () => {
    const wrapper = await chip([row('w1'), row('a1', { kind: 'agent', workflowRunId: null })])
    expect(wrapper.find('[data-testid="workflow-chip"]').exists()).toBe(true)
    useAgentsStore().seeds = { s1: [row('w1', { op: 'finished', outcome: 'complete', seq: 3 }), row('a1', { kind: 'agent', workflowRunId: null })] } as never
    await flushPromises()
    expect(wrapper.find('[data-testid="workflow-chip"]').exists()).toBe(false)
  })
})
