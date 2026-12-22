import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { Events, MethodResult } from '../../protocol/generated'
import { useConnectionStore } from '../connection'
import { describe } from '../session'

export type WorkflowRunState = MethodResult<'workflow.steps'>['run']
export type WorkflowStep = MethodResult<'workflow.steps'>['items'][number]

/** One run as its viewers see it: how it stands, and its steps in the order they started. */
export interface FollowedRun {
  run: WorkflowRunState | null
  steps: WorkflowStep[]
  /** Whose word a message to one of its steps counts as. */
  messagesAs: 'user' | 'parent' | null
  loading: boolean
  error: string | null
}

/** Pages one read of a run asks for at most (200 steps each). */
const MAX_PAGES = 50

const NONE: FollowedRun = { run: null, steps: [], messagesAs: null, loading: false, error: null }

function key(sessionId: string, runId: string): string {
  return `${sessionId}/${runId}`
}

/** $current with each step of $changed in its place, new ones at the end. */
function merged(current: WorkflowStep[], changed: WorkflowStep[]): WorkflowStep[] {
  const byId = new Map(current.map((step) => [step.stepId, step]))
  for (const step of changed) byId.set(step.stepId, step)
  return [...byId.values()]
}

/** Where a run stands: the stage it is in, how far that is, and what that stage's steps do. */
export interface RunProgress {
  stage: string
  index: number
  total: number
  /** Optional stages of the whole run that failed, which it went on without. */
  optionalFailed: number
  running: number
  done: number
  failed: number
}

/** What the server says of a stage that works. */
export const STAGE_WORKS = 'started'

const RUNNING = 'running'
const DONE = 'completed'
/** Its process ended, not its work: neither done nor failed. */
const INTERRUPTED = 'interrupted'

/** Counted by the stage of the run itself and its round: a step's own may be those of an included workflow or an inner loop. */
export function progressOf(followed: FollowedRun): RunProgress | null {
  const stages = followed.run?.stages ?? []
  const at = stages.findIndex((stage) => stage.status === STAGE_WORKS)
  const index = at !== -1 ? at : stages.filter((stage) => stage.status !== 'pending').length - 1
  const stage = stages[index]
  if (stage === undefined) return null
  const steps = followed.steps.filter((step) => step.topStage === stage.name && step.topRound === stage.round)
  return {
    stage: stage.name,
    index: index + 1,
    total: stages.length,
    optionalFailed: followed.run?.optionalFailed ?? 0,
    running: steps.filter((step) => step.status === RUNNING).length,
    done: steps.filter((step) => step.status === DONE).length,
    failed: steps.filter((step) => ![RUNNING, DONE, INTERRUPTED].includes(step.status)).length,
  }
}

/**
 * The steps of the workflow runs somebody is looking at: `workflow.steps`
 * once, then the `workflow.progress` events, which carry what changed. The
 * server follows a run from the first time it is asked for it, and the event is
 * not stored: a new connection asks again. Looking never touches the run.
 */
export const useWorkflowStepsStore = defineStore('workflowSteps', () => {
  const connection = useConnectionStore()
  const runs = ref<Record<string, FollowedRun>>({})
  /** How many views show each run; a run none shows is forgotten. */
  const viewers = new Map<string, { sessionId: string; runId: string; count: number; read: number }>()

  function followed(sessionId: string, runId: string): FollowedRun {
    return runs.value[key(sessionId, runId)] ?? NONE
  }

  function put(id: string, change: Partial<FollowedRun>): void {
    runs.value = { ...runs.value, [id]: { ...(runs.value[id] ?? NONE), ...change } }
  }

  /** Read every step of the run; an event that comes in between is newer than the page before it. */
  async function load(sessionId: string, runId: string): Promise<void> {
    const id = key(sessionId, runId)
    const viewer = viewers.get(id)
    if (viewer === undefined) return
    const read = ++viewer.read
    const current = (): boolean => viewers.get(id) === viewer && viewer.read === read
    put(id, { loading: true })
    const order: string[] = []
    let cursor = 0
    try {
      for (let page = 0; page < MAX_PAGES; page++) {
        const answer = await connection.request('workflow.steps', { sessionId, runId, cursor })
        if (!current()) return
        order.push(...answer.items.map((step) => step.stepId))
        put(id, { run: answer.run, messagesAs: answer.messagesAs, steps: merged(followed(sessionId, runId).steps, answer.items), error: null })
        cursor = answer.cursor
        if (!answer.more) break
      }
      const place = new Map(order.map((stepId, index) => [stepId, index]))
      const after = order.length
      put(id, {
        loading: false,
        steps: [...followed(sessionId, runId).steps].sort((a, b) => (place.get(a.stepId) ?? after) - (place.get(b.stepId) ?? after)),
      })
    } catch (failure) {
      if (current()) put(id, { loading: false, error: describe(failure) })
    }
  }

  /** Show the run's steps from now on; the answer stops that. */
  function follow(sessionId: string, runId: string): () => void {
    const id = key(sessionId, runId)
    const viewer = viewers.get(id) ?? { sessionId, runId, count: 0, read: 0 }
    viewers.set(id, viewer)
    if (++viewer.count === 1) void load(sessionId, runId)
    let released = false
    return () => {
      if (released) return
      released = true
      if (--viewer.count > 0) return
      viewers.delete(id)
      runs.value = Object.fromEntries(Object.entries(runs.value).filter(([other]) => other !== id))
    }
  }

  connection.onHello(() => {
    for (const { sessionId, runId } of viewers.values()) void load(sessionId, runId)
  })

  connection.onEvent((envelope) => {
    if (envelope.type !== 'workflow.progress' || envelope.sessionId === null) return
    const data = envelope.data as unknown as Events['workflow.progress']
    const id = key(envelope.sessionId, data.runId)
    if (!viewers.has(id)) return
    put(id, { run: data.run, steps: merged(followed(envelope.sessionId, data.runId).steps, data.steps) })
  })

  return { runs, followed, follow, load }
})
