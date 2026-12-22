import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { progressOf, useWorkflowStepsStore, type WorkflowStep } from '../workflowSteps'
import { Wire } from './harness'

/** A run's steps are read once and then follow the server's events, while somebody looks at them. */
const step = (stepId: string, status = 'running', extra: Partial<WorkflowStep> = {}): WorkflowStep => ({
  stepId, kind: 'agent', stage: 'build', topStage: 'build', topRound: 1, item: stepId, step: '', role: '', label: `build · ${stepId}`, round: 1, attempt: 1, agent: 'coder', model: 'm',
  status, tokens: 0, cost: 0, startedAt: 1, endedAt: null, error: null, hasTranscript: true, acceptsMessages: status === 'running', refusal: status === 'running' ? null : 'finished', ...extra,
})
const run = (status = 'running', stage = 'started') => ({ runId: 'r1', name: 'release', status, stages: [{ name: 'plan', status: 'completed', round: 1, error: null }, { name: 'build', status: stage, round: 1, error: null }, { name: 'ship', status: 'pending', round: 1, error: null }] })

let wire: Wire
beforeEach(() => {
  setActivePinia(createPinia())
  wire = new Wire()
})

const ids = () => useWorkflowStepsStore().followed('s1', 'r1').steps.map((s) => `${s.stepId}:${s.status}`)

describe('workflow steps store', () => {
  it('reads every page, then folds what the events say changed', async () => {
    await wire.connect(() => useWorkflowStepsStore())
    useWorkflowStepsStore().follow('s1', 'r1')
    await wire.answer('workflow.steps', { run: run(), items: [step('a'), step('b')], cursor: 2, more: true })
    // The step of the next page is heard of before that page is read.
    wire.event('s1', 'workflow.progress', { runId: 'r1', run: run(), steps: [step('d'), step('a', 'completed')] }, false)
    expect(wire.sent('workflow.steps')[1]?.params).toMatchObject({ sessionId: 's1', runId: 'r1', cursor: 2 })
    await wire.answer('workflow.steps', { run: run(), items: [step('c'), step('d')], cursor: 4, more: false })
    expect(ids()).toEqual(['a:completed', 'b:running', 'c:running', 'd:running'])

    wire.event('s1', 'workflow.progress', { runId: 'r1', run: run('completed', 'completed'), steps: [step('b', 'failed')] }, false)
    wire.event('s1', 'workflow.progress', { runId: 'r2', run: run(), steps: [step('x')] }, false)
    expect(ids()).toEqual(['a:completed', 'b:failed', 'c:running', 'd:running'])
    expect(useWorkflowStepsStore().followed('s1', 'r1').run?.status).toBe('completed')
  })

  it('reads a run once for all its views and forgets it with the last', async () => {
    await wire.connect(() => useWorkflowStepsStore())
    const store = useWorkflowStepsStore()
    const first = store.follow('s1', 'r1')
    const second = store.follow('s1', 'r1')
    expect(wire.sent('workflow.steps')).toHaveLength(1)
    await wire.answer('workflow.steps', { run: run(), items: [step('a')], cursor: 1, more: false })
    first()
    first()
    expect(ids()).toEqual(['a:running'])
    second()
    expect(ids()).toEqual([])
  })

  it('says what stage a run is in and what its agents do', () => {
    const followed = { run: run(), steps: [step('a', 'completed'), step('b'), step('c'), step('d', 'failed'), step('late', 'timed_out'), step('cut', 'interrupted'), step('old', 'completed', { topRound: 2 })], messagesAs: null, loading: false, error: null }
    expect(progressOf(followed)).toEqual({ stage: 'build', index: 2, total: 3, optionalFailed: 0, running: 2, done: 1, failed: 2 })
    expect(progressOf({ run: run('paused', 'pending'), steps: [], messagesAs: null, loading: false, error: null })).toMatchObject({ stage: 'plan', index: 1 })
    // A second round of a review-fix loop, and a step of a workflow the stage includes, count to the stage all the same.
    const inner = [step('fix', 'running', { round: 2 }), step('cut', 'running', { stage: 'cut' })]
    expect(progressOf({ ...followed, steps: inner })).toMatchObject({ stage: 'build', running: 2 })
    expect(progressOf({ run: null, steps: [], messagesAs: null, loading: true, error: null })).toBeNull()
  })
})
