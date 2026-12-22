import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { BACKGROUND_POLL_MS, useAgentsStore } from '../../../stores/agents/agents'
import { usePanelsStore } from '../../../stores/agents/panels'
import { Wire } from '../../../stores/agents/__tests__/harness'
import { resetWebStrings, setWebStrings } from '../../../lib/i18n'
import AgentsPanel from '../AgentsPanel.vue'
import { READS_AFTER_END } from '../useFollowedTranscript'

/**
 * Background agents, `/bg` sessions and workflow runs are rows of the runs'
 * tree: kept fresh while one works, opened like any other, and a box that
 * nobody would read says so before anybody types.
 */

const SCOPES = { principal: { kind: 'owner', scopes: ['read', 'write'] } }
const row = (id: string, extra: Record<string, unknown> = {}) => ({
  id, name: id, op: 'progress', seq: 2, tail: '', parentCallId: '', kind: 'agent', acceptsMessages: true, refusal: null,
  messagesAs: 'user', controls: ['cancel', 'pause', 'resume'], workflowRunId: null, ...extra,
})
const workflow = row('sess_wf', { name: 'workflow', kind: 'workflow', workflowRunId: 'plan-1', acceptsMessages: false, refusal: 'workflow', messagesAs: null, controls: ['cancel'] })
const RUN = { runId: 'plan-1', name: 'release', status: 'running', stages: [{ name: 'port', status: 'started', round: 1, error: null }, { name: 'check', status: 'pending', round: 1, error: null }] }
const step = (stepId: string, extra: Record<string, unknown> = {}) => ({
  stepId, kind: 'agent', stage: 'port', topStage: 'port', topRound: 1, item: stepId, step: null, role: '', label: `port · ${stepId}`, round: 1, attempt: 1, agent: 'coder', model: 'm',
  status: 'running', tokens: 0, cost: 0, startedAt: 1, endedAt: null, error: null, hasTranscript: true, acceptsMessages: true, refusal: null, ...extra,
})

let pinia: ReturnType<typeof createPinia>
let wire: Wire

beforeEach(() => {
  pinia = createPinia()
  setActivePinia(pinia)
  wire = new Wire()
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'setTimeout', 'clearTimeout'], shouldAdvanceTime: true })
})
afterEach(() => {
  vi.useRealTimers()
})

/** The panel on session s1 whose runs outside its turns are $items. */
async function open(items: Record<string, unknown>[], hello: Record<string, unknown> = SCOPES) {
  await wire.connect(() => {}, hello)
  const wrapper = mount(AgentsPanel, { props: { sessionId: 's1' }, global: { plugins: [pinia] } })
  await flushPromises()
  await wire.answer('agents.subtree', { items })
  await wire.answer('agents.subtree', { items })
  await flushPromises()
  return wrapper
}
const pick = async (id: string) => {
  usePanelsStore().openAgent(id)
  await flushPromises()
}

describe('AgentsPanel and the runs outside the turns', () => {
  it('asks for them again while one works, and only then', async () => {
    const wrapper = await open([row('sess_a')])
    const asked = () => wire.sent('agents.subtree').length
    expect(wire.sent('agents.subtree').map((frame) => (frame.params as Record<string, unknown>).background)).toEqual([undefined, true])
    await vi.advanceTimersByTimeAsync(BACKGROUND_POLL_MS)
    expect(asked()).toBe(3)
    await wire.answer('agents.subtree', { items: [row('sess_a', { op: 'finished', outcome: 'complete', seq: 3, controls: [] })] })
    expect(wrapper.find('[data-agent-id="sess_a"]').attributes('data-status')).toBe('done')
    await vi.advanceTimersByTimeAsync(BACKGROUND_POLL_MS * 3)
    expect(asked()).toBe(3)

    // Another starts: the event of the session's own run asks at once, another session's does not.
    const started = (parent: string) => ({ bgId: 'sess_b', name: 'b', task: '', status: 'running', createdAt: '', outputBytes: 0, adopted: false, tags: [`parent:${parent}`] })
    wire.event(null, 'bg.started', started('s2'), false)
    await flushPromises()
    expect(asked()).toBe(3)
    wire.event(null, 'bg.started', started('s1'), false)
    await flushPromises()
    expect(asked()).toBe(4)
    // What the server lists no more stays as it ended.
    await wire.answer('agents.subtree', { items: [row('sess_b')] })
    expect(wrapper.findAll('[data-testid="agent-node"]').map((node) => node.attributes('data-agent-id')).sort()).toEqual(['sess_a', 'sess_b'])

    wrapper.unmount()
    await vi.advanceTimersByTimeAsync(BACKGROUND_POLL_MS * 3)
    expect(asked()).toBe(4)
  })

  it('names what is no agent, and offers the controls the run takes', async () => {
    const wrapper = await open([row('sess_a'), row('sess_bg', { kind: 'session', controls: ['cancel'] }), workflow])
    expect(wrapper.findAll('[data-testid="agent-kind"]').map((kind) => kind.text()).sort()).toEqual(['background session', 'workflow'])
    await pick('sess_a')
    expect(['pause', 'resume', 'background', 'cancel'].map((verb) => wrapper.find(`[data-testid="agent-${verb}"]`).exists())).toEqual([true, true, false, true])
    await pick('sess_bg')
    expect(['pause', 'resume', 'background', 'cancel'].map((verb) => wrapper.find(`[data-testid="agent-${verb}"]`).exists())).toEqual([false, false, false, true])
  })

  it('says before anybody types why a run reads no message, or what a message to it can do', async () => {
    const wrapper = await open([
      row('sess_new', { acceptsMessages: false, refusal: 'starting', messagesAs: null, controls: ['cancel'] }),
      row('sess_over', { op: 'finished', outcome: 'complete', kind: 'session', acceptsMessages: false, refusal: 'session_over', messagesAs: null, controls: [] }),
      row('sess_old', { messagesAs: 'parent' }),
      row('sess_done', { op: 'finished', outcome: 'complete', resumeId: 'res', messagesAs: null, controls: ['resume'] }),
      row('sess_ok'),
    ])
    for (const [id, words] of [['sess_new', 'has not started'], ['sess_over', 'result was reported']] as const) {
      await pick(id)
      expect(wrapper.find('[data-testid="agent-input"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="agent-unreachable"]').text()).toContain(words)
    }
    const limits = () => wrapper.find('[data-testid="agent-limits"]').text()
    await pick('sess_ok')
    expect(limits()).toContain('never in the middle of a call')
    expect(limits()).toContain('is marked as not delivered')
    expect(limits()).not.toContain('approves nothing')
    await pick('sess_old')
    expect(limits()).toContain('approves nothing')
    await wrapper.find('[data-testid="agent-input"]').setValue('hi')
    await wrapper.find('[data-testid="agent-send"]').trigger('click')
    await wire.answer('agents.message', { agentId: 'sess_old', status: 'queued', msgId: 'm1', from: 'parent' })
    expect(wrapper.find('[data-testid="agent-pending-badge"]').text()).toContain('as the main agent\'s')
    await pick('sess_done')
    expect(limits()).toContain('starts it again')
  })
})

describe('a workflow row', () => {
  it('opens the run\'s steps, one step\'s transcript, and messages its agent', async () => {
    const wrapper = await open([workflow])
    await wrapper.find('[data-agent-id="sess_wf"]').trigger('click')
    await flushPromises()
    await wire.answer('workflow.steps', {
      run: RUN, cursor: 3, more: false, messagesAs: 'user',
      items: [step('docs', { status: 'completed', refusal: 'finished', acceptsMessages: false }), step('tests'), step('make', { stage: 'build', kind: 'command', agent: 'make', hasTranscript: false, refusal: 'command', acceptsMessages: false })],
    })
    expect(wrapper.findAll('[data-testid="workflow-stage"]').map((stage) => [stage.attributes('data-stage'), stage.findAll('[data-testid="workflow-step"]').length])).toEqual([['port', 3], ['check', 0]])
    expect(wrapper.find('[data-stage="port"] .stage').text(), 'a stage that works looks it').toBe('● port started')
    expect(wrapper.find('[data-step-id="make"] .name').text(), 'a step of an included workflow says which').toBe('build · make')

    await wrapper.find('[data-step-id="tests"]').trigger('click')
    await flushPromises()
    expect(wire.sent('workflow.transcript')[0]?.params).toMatchObject({ sessionId: 's1', runId: 'plan-1', stepId: 'tests', offset: 0 })
    await wire.answer('workflow.transcript', { agentId: 'tests', offset: 9, items: [{ t: 'user', text: 'port the tests' }], more: false, finished: false })
    expect(wrapper.find('[data-testid="agent-transcript"]').text()).toContain('port the tests')
    expect(wrapper.find('[data-testid="agent-limits"]').text()).toContain('it waits for the agent that resumes this step')
    await wrapper.find('[data-testid="agent-input"]').setValue('only the unit tests')
    await wrapper.find('[data-testid="agent-send"]').trigger('click')
    expect(wire.sent('workflow.message')[0]?.params).toMatchObject({ sessionId: 's1', runId: 'plan-1', stepId: 'tests', text: 'only the unit tests' })
    await wire.answer('workflow.message', { agentId: 'tests', status: 'queued', msgId: 'm1', from: 'user' })
    expect(wrapper.find('[data-testid="agent-pending"]').text()).toContain('only the unit tests')

    // It ends while it is on screen: the box goes, the reason stands in its place, and what was being typed stays to read.
    await wrapper.find('[data-testid="agent-input"]').setValue('and the slow ones')
    wire.event('s1', 'workflow.progress', { runId: 'plan-1', run: RUN, steps: [step('tests', { status: 'completed', refusal: 'finished', acceptsMessages: false })] }, false)
    await flushPromises()
    expect(wrapper.find('[data-testid="agent-input"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="agent-unreachable"]').text()).toContain('cannot be continued')
    const kept = wrapper.find<HTMLTextAreaElement>('[data-testid="agent-draft-kept"] textarea')
    expect(kept.element.value).toBe('and the slow ones')
    expect(kept.attributes('readonly')).toBeDefined()
    await wrapper.find('[data-testid="agent-draft-drop"]').trigger('click')
    expect(wrapper.find('[data-testid="agent-draft-kept"]').exists()).toBe(false)

    await wrapper.find('[data-testid="workflow-step-back"]').trigger('click')
    const read = wire.sent('workflow.transcript').length
    await wrapper.find('[data-step-id="make"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="agent-unreachable"]').text()).toContain('is a command')
    expect(wire.sent('workflow.transcript')).toHaveLength(read)
  })

  it('shows everything and sends nothing without write scope', async () => {
    const wrapper = await open([workflow, row('sess_a')], { principal: { kind: 'viewer', scopes: ['read'] } })
    await pick('sess_a')
    expect(wrapper.findAll('.controls, .message-box')).toHaveLength(0)
    await pick('sess_wf')
    await wire.answer('workflow.steps', { run: RUN, items: [step('tests')], cursor: 1, more: false, messagesAs: 'user' })
    expect(wrapper.find('[data-testid="workflow-run-pause"]').exists()).toBe(false)
    await wrapper.find('[data-step-id="tests"]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-testid="workflow-step-view"]').exists()).toBe(true)
    expect(wrapper.find('.message-box').exists()).toBe(false)
    const sent = wire.socket().sent.map((frame) => String(frame.method))
    expect(sent.filter((method) => /message|control|pause|resume/.test(method))).toEqual([])
  })
})

describe('a message nobody read', () => {
  const working = row('sess_a')
  const ended = row('sess_a', { op: 'finished', outcome: 'complete', controls: [], acceptsMessages: false, refusal: 'session_over' })
  const page = (items: Record<string, unknown>[]) => ({ agentId: 'sess_a', offset: 10, items, more: false, finished: true })
  const badge = (wrapper: Awaited<ReturnType<typeof open>>) => wrapper.find('[data-testid="agent-pending-badge"]').text()

  /** The run ended after it was sent a message, before it read it. */
  async function endedUnread() {
    const wrapper = await open([working])
    await pick('sess_a')
    await wire.answer('agents.transcript', { ...page([]), finished: false })
    await wrapper.find('[data-testid="agent-input"]').setValue('skip the changelog')
    await wrapper.find('[data-testid="agent-send"]').trigger('click')
    setWebStrings({ 'web.agents.pending_sending': 'wird gesendet' })
    await flushPromises()
    expect(badge(wrapper)).toBe('wird gesendet')
    resetWebStrings()
    await wire.answer('agents.message', { agentId: 'sess_a', status: 'queued', msgId: 'm1', from: 'user' })
    expect(badge(wrapper)).toBe('⧗ waiting for its next step')
    await vi.advanceTimersByTimeAsync(BACKGROUND_POLL_MS)
    await wire.answer('agents.subtree', { items: [ended] })
    await flushPromises()
    return wrapper
  }

  it('is marked as not delivered when the transcript says so, after the end too', async () => {
    const wrapper = await endedUnread()
    await wire.answer('agents.transcript', page([{ t: 'status', outcome: 'complete' }]))
    expect(badge(wrapper)).toBe('⧗ waiting for its next step')
    await vi.advanceTimersByTimeAsync(1600)
    await wire.answer('agents.transcript', page([{ t: 'status', status: 'inbox', outcome: 'dropped a message', msgId: 'm1' }]))
    expect(badge(wrapper)).toBe('✗ not delivered: it ended before reading this')
    const reads = wire.sent('agents.transcript').length
    await vi.advanceTimersByTimeAsync(20_000)
    expect(wire.sent('agents.transcript')).toHaveLength(reads)
    await wrapper.find('.pending button').trigger('click')
    expect(wrapper.find('[data-testid="agent-pending"]').exists()).toBe(false)
  })

  it('says that the one who resumes the step reads it', async () => {
    const wrapper = await endedUnread()
    await wire.answer('agents.transcript', page([{ t: 'status', status: 'inbox', outcome: 'left a message unread', msgId: 'm1' }]))
    expect(badge(wrapper)).toBe('⧗ not read: waiting for the workflow to be resumed')
  })

  it('counts as not delivered when the transcript never mentions it', async () => {
    const wrapper = await endedUnread()
    await wire.answer('agents.transcript', page([]))
    for (let read = 0; read < READS_AFTER_END; read++) {
      expect(badge(wrapper)).toBe('⧗ waiting for its next step')
      await vi.advanceTimersByTimeAsync(1500)
      await wire.answer('agents.transcript', page([]))
    }
    expect(badge(wrapper)).toBe('✗ not delivered: it ended before reading this')
  })
})

describe('a finished run that goes on', () => {
  const page = (offset: number, items: Record<string, unknown>[]) => ({ agentId: 'sess_a', offset, items, more: false, finished: true })
  const done = row('sess_a', { op: 'finished', outcome: 'complete', resumeId: 'r1', controls: [] })
  const reads = () => wire.sent('agents.transcript').length

  async function opened() {
    const wrapper = await open([done])
    await pick('sess_a')
    await wire.answer('agents.transcript', page(10, [{ t: 'user', text: 'first' }, { t: 'status', outcome: 'complete' }]))
    return wrapper
  }

  it('has its transcript read until the continuation ended', async () => {
    const wrapper = await opened()
    const before = reads()
    await vi.advanceTimersByTimeAsync(4000)
    expect(reads()).toBe(before)

    await wrapper.find('[data-testid="agent-input"]').setValue('and once more')
    await wrapper.find('[data-testid="agent-send"]').trigger('click')
    await wire.answer('agents.message', { agentId: 'sess_a', status: 'resuming' })
    await vi.advanceTimersByTimeAsync(1600)
    // A pause on the way is not the end.
    await wire.answer('agents.transcript', page(20, [{ t: 'user', text: 'and once more' }, { t: 'status', outcome: 'paused by the user' }]))
    expect(wrapper.find('[data-testid="agent-transcript"]').text()).toContain('and once more')
    expect(wrapper.findAll('[data-testid="agent-pending-badge"]')).toHaveLength(1)
    await vi.advanceTimersByTimeAsync(1600)
    await wire.answer('agents.transcript', page(30, [{ t: 'assistant', text: 'done again' }, { t: 'status', outcome: 'complete' }]))
    expect(wrapper.find('[data-testid="agent-transcript"]').text()).toContain('done again')
    expect(wrapper.findAll('[data-testid="agent-pending-badge"]')).toHaveLength(0)
    await wire.answer('agents.transcript', page(30, []))
    const after = reads()
    await vi.advanceTimersByTimeAsync(4000)
    expect(reads()).toBe(after)
  })

  it('stops waiting for a continuation that never came to be', async () => {
    const wrapper = await opened()
    await wrapper.find('[data-testid="agent-continue"]').trigger('click')
    await wire.answer('agents.control', { agentId: 'sess_a', status: 'resuming' })
    expect(useAgentsStore().transcript('s1', 'sess_a').continuedUntil).toBe(2)
    useAgentsStore().seeds = { s1: [{ ...done, seq: 3, outcome: 'failed', error: 'no record left' }] }
    await flushPromises()
    expect(useAgentsStore().transcript('s1', 'sess_a').continuedUntil).toBeNull()
  })
})
