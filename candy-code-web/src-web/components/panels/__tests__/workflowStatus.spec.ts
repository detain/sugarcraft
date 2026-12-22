import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { Wire } from '../../../stores/agents/__tests__/harness'
import { useWorkflowsStore } from '../../../stores/agents/workflows'
import { resetWebStrings, setWebStrings } from '../../../lib/i18n'
import WorkflowPanel from '../WorkflowPanel.vue'

/**
 * C-WEB-3.c: while a workflow run is open, the panel polls its live status
 * (`workflow.status`) every 2 s; a terminal status reloads the session's runs
 * so the finished row carries its report; close/unmount stops the poll. A
 * running `tool` row without a `workflowId` stays unpolled — by design.
 */

const RUNNING = { source: 'command', name: 'review', status: 'running', running: true, workflowId: 'wf1' }
const SETTLED = { source: 'command', name: 'review', status: 'completed', running: false, workflowId: 'wf1', report: "Workflow 'review' completed" }
const TOOL_LIVE = { source: 'tool', name: 'survey', status: 'running', running: true, toolCallId: 't1' }

let pinia: ReturnType<typeof createPinia>
let wire: Wire

beforeEach(() => {
  pinia = createPinia()
  setActivePinia(pinia)
  wire = new Wire()
  // Fake only the interval calls the panel arms; the Wire harness flushes its
  // request/response flow through a real setTimeout(0).
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
})

afterEach(() => {
  vi.useRealTimers()
})

/** Mount the panel on $items' run rows (the mount's workflow.runs answered). */
async function openPanel(items: Record<string, unknown>[]) {
  await wire.connect(() => {}, {})
  const wrapper = mount(WorkflowPanel, { props: { sessionId: 's1' }, global: { plugins: [pinia] } })
  await flushPromises()
  await wire.answer('workflow.runs', { items })
  await flushPromises()
  return wrapper
}

describe('WorkflowPanel live status poll', () => {
  it('polls an open running row every 2 s, only while it runs', async () => {
    await openPanel([SETTLED])
    // A settled row arms nothing: the panel was open with no run at all.
    await vi.advanceTimersByTimeAsync(6000)
    expect(wire.sent('workflow.status')).toHaveLength(0)

    // The turn-end reload brings the open running row; now the poll arms.
    wire.event('s1', 'turn.completed', {})
    await flushPromises()
    await wire.answer('workflow.runs', { items: [RUNNING] })
    await flushPromises()

    await vi.advanceTimersByTimeAsync(1999)
    expect(wire.sent('workflow.status')).toHaveLength(0)
    await vi.advanceTimersByTimeAsync(1)
    expect(wire.sent('workflow.status')).toHaveLength(1)
    expect(wire.sent('workflow.status')[0]?.params).toMatchObject({ workflowId: 'wf1' })

    // Still running: the poll keeps its cadence.
    await wire.answer('workflow.status', { workflowId: 'wf1', status: 'running' })
    await vi.advanceTimersByTimeAsync(2000)
    expect(wire.sent('workflow.status')).toHaveLength(2)
    await wire.answer('workflow.status', { workflowId: 'wf1', status: 'running' })
  })

  it('stops on a terminal status and reloads the runs', async () => {
    await openPanel([RUNNING])
    await vi.advanceTimersByTimeAsync(2000)
    expect(wire.sent('workflow.status')).toHaveLength(1)

    const runsBefore = wire.sent('workflow.runs').length
    await wire.answer('workflow.status', { workflowId: 'wf1', status: 'completed' })
    await flushPromises()
    expect(wire.sent('workflow.runs')).toHaveLength(runsBefore + 1)
    await wire.answer('workflow.runs', { items: [SETTLED] })

    // Settled: no further status reads, however long the panel stays open.
    await vi.advanceTimersByTimeAsync(6000)
    expect(wire.sent('workflow.status')).toHaveLength(1)
  })

  it('stops when the panel unmounts (close)', async () => {
    const wrapper = await openPanel([RUNNING])
    await vi.advanceTimersByTimeAsync(2000)
    await wire.answer('workflow.status', { workflowId: 'wf1', status: 'running' })

    wrapper.unmount()
    await flushPromises()
    const seen = wire.sent('workflow.status').length
    await vi.advanceTimersByTimeAsync(6000)
    expect(wire.sent('workflow.status')).toHaveLength(seen)
  })

  it('leaves a running tool row without a workflowId unpolled', async () => {
    await openPanel([TOOL_LIVE, SETTLED])
    await vi.advanceTimersByTimeAsync(6000)
    expect(wire.sent('workflow.status')).toHaveLength(0)
  })

  it('skips the newest idless row and polls the older running one', async () => {
    // Rows arrive oldest-first; reversed, the newest is the running `tool` row
    // with no workflowId — nothing to ask the engine about. The id filter in
    // `polled` must carry past it to the older `/workflow` run that answers:
    // without the filter the idless newest row wins and nothing arms.
    await openPanel([RUNNING, TOOL_LIVE])
    await vi.advanceTimersByTimeAsync(2000)
    const statusSends = wire.sent('workflow.status')
    expect(statusSends).toHaveLength(1)
    expect(statusSends[0]?.params).toMatchObject({ workflowId: 'wf1' })
  })

  it('stops polling on a session change whose rows keep the same id polled', async () => {
    // s2's rows are read into the store BEFORE the switch and carry the same
    // workflowId, so `polled` never changes value and its watch stays silent:
    // clearing the interval at the switch is the sessionId watch's stopPolling
    // alone. Without it the stale timer keeps polling into the next session.
    const wrapper = await openPanel([RUNNING])
    await vi.advanceTimersByTimeAsync(2000)
    expect(wire.sent('workflow.status')).toHaveLength(1)
    await wire.answer('workflow.status', { workflowId: 'wf1', status: 'running' })

    void useWorkflowsStore().loadRuns('s2')
    await flushPromises()
    await wire.answer('workflow.runs', { items: [RUNNING] })
    await flushPromises()

    await wrapper.setProps({ sessionId: 's2' })
    await flushPromises()

    await vi.advanceTimersByTimeAsync(6000)
    expect(wire.sent('workflow.status')).toHaveLength(1)
  })
})

describe('WorkflowPanel and a run of the background', () => {
  const BG = { source: 'tool', name: 'survey', status: 'running', running: true, toolCallId: 't1', workflowId: 'plan-1', bgId: 'sess_1', pausable: true }
  const session = (parent: string, tags = ['workflow', 'workflow-run:plan-1']) => ({ bgId: 'sess_1', name: 'survey', task: '', status: 'running', createdAt: '', outputBytes: 0, adopted: false, tags: [...tags, `parent:${parent}`] })
  const SCOPES = { principal: { kind: 'owner', scopes: ['read', 'write'] } }

  it('has every word of a row in the reader\'s language', async () => {
    setWebStrings({ 'web.panels.wf_unnamed_plan': 'Plan des Modells', 'web.panels.wf_unnamed': 'Ablauf', 'web.panels.wf_source_tool': 'Workflow-Tool', 'web.panels.wf_source_command': 'Befehl', 'web.state.completed': 'fertig', 'web.state.running': 'läuft' })
    await wire.connect(() => useWorkflowsStore(), SCOPES)
    const wrapper = mount(WorkflowPanel, { props: { sessionId: 's1' }, global: { plugins: [pinia] } })
    await flushPromises()
    await wire.answer('workflow.runs', { items: [{ ...BG, name: '' }, { source: 'command', name: '', status: 'completed', running: false }] })
    expect(wrapper.findAll('[data-testid="workflow-runitem"] .head').map((head) => head.text())).toEqual(['fertigAblaufBefehl', 'läuftPlan des ModellsWorkflow-Tool'])
    resetWebStrings()
  })

  it('is paused once however often it is asked for, in the list and in its own view', async () => {
    await wire.connect(() => useWorkflowsStore(), SCOPES)
    const wrapper = mount(WorkflowPanel, { props: { sessionId: 's1' }, global: { plugins: [pinia] } })
    await flushPromises()
    await wire.answer('workflow.runs', { items: [BG] })
    const button = wrapper.find('[data-testid="workflow-pause"]')
    void button.trigger('click')
    void button.trigger('click')
    await flushPromises()
    expect(wire.sent('workflow.pause')).toHaveLength(1)
    expect(button.attributes('disabled')).toBeDefined()

    await wrapper.find('[data-testid="workflow-steps"]').trigger('click')
    await flushPromises()
    await wire.answer('workflow.steps', { run: { runId: 'plan-1', name: 'survey', status: 'running', stages: [] }, items: [], cursor: 0, more: false, messagesAs: 'user' })
    const own = () => wrapper.find('[data-testid="workflow-run-pause"]')
    expect(own().attributes('disabled'), 'the same pause is under way').toBeDefined()
    await wire.fail('workflow.pause', -32009, 'workflow_refused', 'could not be stopped')
    expect(own().attributes('disabled')).toBeUndefined()

    await own().trigger('click')
    const reads = wire.sent('workflow.runs').length
    await wire.answer('workflow.pause', { workflowId: 'plan-1', status: 'paused' })
    await flushPromises()
    expect(own().exists()).toBe(false)
    expect(wrapper.find('[data-testid="workflow-run-view"] header .figures').text(), 'as the server answered').toBe('paused')
    expect(wire.sent('workflow.runs')).toHaveLength(reads + 1)
  })

  it('shows where it is, pauses it, and offers to resume it once it stopped', async () => {
    await wire.connect(() => useWorkflowsStore(), SCOPES)
    const wrapper = mount(WorkflowPanel, { props: { sessionId: 's1' }, global: { plugins: [pinia] } })
    await flushPromises()
    await wire.answer('workflow.runs', { items: [BG] })
    await wire.answer('workflow.steps', { run: { runId: 'plan-1', name: 'survey', status: 'running', stages: [{ name: 'look', status: 'started', round: 1, error: null }] }, items: [], cursor: 0, more: false })
    expect(wrapper.find('[data-testid="workflow-progress"]').text()).toBe('look, stage 1 of 1')
    expect(wrapper.find('[data-testid="workflow-resume"]').exists()).toBe(false)

    await wrapper.find('[data-testid="workflow-pause"]').trigger('click')
    expect(wire.sent('workflow.pause')[0]?.params).toMatchObject({ sessionId: 's1', workflowId: 'plan-1' })
    wire.event(null, 'bg.completed', session('s1'))
    await flushPromises()
    await wire.answer('workflow.runs', { items: [{ ...BG, status: 'failed', running: false, pausable: undefined, report: 'stopped' }] })
    expect(wrapper.find('[data-testid="workflow-pause"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="workflow-progress"]').exists()).toBe(false)
    await wrapper.find('.head').trigger('click')
    expect(wrapper.find('[data-testid="workflow-resume"]').exists(), 'the server does not say it can go on').toBe(false)
    wire.event(null, 'bg.completed', session('s1'))
    await flushPromises()
    await wire.answer('workflow.runs', { items: [{ ...BG, status: 'failed', running: false, pausable: undefined, resumable: true, report: 'stopped' }] })
    await wrapper.find('[data-testid="workflow-resume"]').trigger('click')
    expect(wire.sent('workflow.resume')[0]?.params).toMatchObject({ sessionId: 's1', workflowId: 'plan-1' })
  })

  it('reloads for the workflows of its session only', async () => {
    await openPanel([SETTLED])
    wire.event(null, 'bg.completed', session('s2'))
    wire.event(null, 'bg.started', session('s1', ['agent:coder']))
    await flushPromises()
    expect(wire.sent('workflow.runs')).toHaveLength(1)
    wire.event(null, 'bg.started', session('s1'))
    await flushPromises()
    expect(wire.sent('workflow.runs')).toHaveLength(2)
  })

  it('tells a run that completed without an optional stage from a clean one and from a failed one', async () => {
    const wrapper = await openPanel([
      { ...SETTLED, status: 'failed' },
      { ...SETTLED, workflowId: 'wf2', optionalFailed: 1 },
      { ...SETTLED, workflowId: 'wf3', optionalFailed: 2 },
      { ...SETTLED, workflowId: 'wf4' },
    ])
    const rows = wrapper.findAll('[data-testid="workflow-runitem"]')
    expect(rows.map((row) => row.find('[data-testid="workflow-without"]').exists() ? row.find('[data-testid="workflow-without"]').text() : null))
      .toEqual([null, '2 optional stages failed', '1 optional stage failed', null])
    expect(rows.map((row) => row.find('.status').classes().join(' '))).toEqual(['status completed', 'status completed without', 'status completed without', 'status failed'])
  })

  it('says of a stage and a step that failed that the run went on without them', async () => {
    const stage = (name: string, status: string, extra = {}) => ({ name, status, round: 1, error: status === 'failed' ? 'it broke' : null, ...extra })
    const step = (stepId: string, top: string, status: string, extra = {}) => ({
      stepId, kind: 'agent', stage: top, topStage: top, topRound: 1, item: null, step: null, role: '', label: top, round: 1, attempt: 1, agent: 'coder', model: '', status,
      tokens: 0, cost: 0, startedAt: 1, endedAt: 2, error: status === 'failed' ? 'it broke' : null, hasTranscript: false, acceptsMessages: false, refusal: 'finished', ...extra,
    })
    const wrapper = await openPanel([{ ...BG, status: 'completed', running: false, pausable: undefined }])
    await wrapper.find('[data-testid="workflow-steps"]').trigger('click')
    await flushPromises()
    await wire.answer('workflow.steps', {
      run: { runId: 'plan-1', name: 'survey', status: 'completed', optionalFailed: 1, stages: [stage('lint', 'failed', { optional: true }), stage('try', 'failed'), stage('work', 'completed')] },
      items: [step('a', 'lint', 'failed', { optional: true }), step('b', 'try', 'failed')], cursor: 2, more: false, messagesAs: 'user',
    })
    expect(wrapper.find('[data-testid="workflow-run-state"]').text()).toBe('completed, 1 optional stage failed')
    const stages = wrapper.findAll('[data-testid="workflow-stage"]')
    expect(stages.map((one) => one.find('.stage .figures').text())).toEqual(['failed · optional', 'failed', 'completed'])
    expect(stages.map((one) => one.find('.stage .icon').classes('optional'))).toEqual([true, false, false])
    expect(stages.slice(0, 2).map((one) => one.find('.stage + .error').classes('optional'))).toEqual([true, false])
    const steps = wrapper.findAll('[data-testid="workflow-step"]')
    expect(steps.map((one) => one.find('.figures').text())).toEqual(['failed · optional', 'failed'])
    await steps[0]?.trigger('click')
    expect(wrapper.find('[data-testid="workflow-step-view"] .figures').text()).toContain('failed · optional')
    expect(wrapper.find('[data-testid="workflow-step-view"] .error').classes('optional')).toBe(true)
  })

  it('opens a run the Run button started once it is over too, and one without a record not', async () => {
    const wrapper = await openPanel([
      { source: 'command', name: 'gone', status: 'completed', running: false },
      { source: 'command', name: 'survey', status: 'completed', running: false, workflowId: 'plan-1', bgId: 'sess_1' },
    ])
    expect(wrapper.findAll('[data-testid="workflow-runitem"]').map((row) => row.find('[data-testid="workflow-steps"]').exists())).toEqual([true, false])
    await wrapper.find('[data-testid="workflow-steps"]').trigger('click')
    expect(wire.sent('workflow.steps')[0]?.params).toMatchObject({ sessionId: 's1', runId: 'plan-1' })
  })

  it('offers no pause for a run it cannot reach', async () => {
    const wrapper = await openPanel([{ ...BG, pausable: undefined }])
    expect(wrapper.find('[data-testid="workflow-pause"]').exists()).toBe(false)
  })
})

describe('WorkflowPanel event watch lifecycle', () => {
  it('stops refreshing a session once its panel closes', async () => {
    // F-n46 (CW-QUAL-A F-NIT-6): the store's event watch must not outlive the
    // panel that opened it — one live `workflow.runs` subscription per session
    // EVER opened was the zombie leak. A closed panel leaves nothing to
    // refresh: neither the turn-end reload nor a `Workflow` tool call may
    // reach the unwatched session again.
    const wrapper = await openPanel([SETTLED])
    wrapper.unmount()
    await flushPromises()
    const closed = wire.sent('workflow.runs').length

    wire.event('s1', 'turn.completed', {})
    wire.event('s1', 'tool.finished', { name: 'Workflow' })
    await flushPromises()
    expect(wire.sent('workflow.runs')).toHaveLength(closed)
  })

  it('watches a reopened panel again — exactly one reload per event', async () => {
    // Re-open re-watches (the store keeps one Set, so re-watching is idempotent),
    // and one watch means one reload per event — a leaked double-watch would
    // send twice per turn completion.
    const first = await openPanel([SETTLED])
    first.unmount()
    await flushPromises()

    const reopened = wire.sent('workflow.runs').length
    mount(WorkflowPanel, { props: { sessionId: 's1' }, global: { plugins: [pinia] } })
    await flushPromises()
    await wire.answer('workflow.runs', { items: [SETTLED] })
    expect(wire.sent('workflow.runs')).toHaveLength(reopened + 1)

    wire.event('s1', 'turn.completed', {})
    await flushPromises()
    await wire.answer('workflow.runs', { items: [SETTLED] })
    expect(wire.sent('workflow.runs')).toHaveLength(reopened + 2)
  })

  it('drops the previous session from the watch on a switch', async () => {
    // Switching the panel's session must drop the session left behind: its
    // events reload rows no open panel shows, and a failure poisons the shared
    // store's `error` ref that the visible session's header reads.
    const wrapper = await openPanel([SETTLED])
    await wrapper.setProps({ sessionId: 's2' })
    await flushPromises()
    await wire.answer('workflow.runs', { items: [SETTLED] })

    const switched = wire.sent('workflow.runs').length
    wire.event('s1', 'turn.completed', {})
    await flushPromises()
    expect(wire.sent('workflow.runs')).toHaveLength(switched)

    wire.event('s2', 'turn.completed', {})
    await flushPromises()
    await wire.answer('workflow.runs', { items: [SETTLED] })
    expect(wire.sent('workflow.runs')).toHaveLength(switched + 1)
  })
})
