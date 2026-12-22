import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { Events, MethodResult } from '../../protocol/generated'
import { useConnectionStore } from '../connection'
import { describe } from '../session'
import { backgroundRunOf } from './bgParent'

export type WorkflowRun = MethodResult<'workflow.runs'>['items'][number]

/**
 * The workflows a session can run and the runs it has seen (roadmap O-6c):
 * `workflow.list` on every handshake and for each session a panel shows, since
 * the workflows are its project's; `workflow.runs` for a session while a
 * panel shows it, and again whenever a watched session's turn ends or a
 * `Workflow` tool call starts or finishes — a `/workflow` run is a turn, and
 * the model's own `Workflow` tool runs are tool calls, which go on in the
 * background: a background session that runs a workflow of the session reloads
 * them too when it starts or ends. The watch lives exactly
 * as long as the panel: closing or switching drops it (`unwatch`), so a session
 * no open panel shows never keeps a live event subscription reloading its rows
 * — or failing into the shared `error` ref — for the rest of the page's life.
 * While a run is open, the panel polls its live status with `workflow.status`
 * (a run's transcript-derived row goes stale mid-flight, so the engine answers
 * this one directly).
 */
export const useWorkflowsStore = defineStore('workflows', () => {
  const connection = useConnectionStore()
  const available = ref(false)
  const names = ref<string[]>([])
  const runs = ref<Record<string, WorkflowRun[]>>({})
  const error = ref<string | null>(null)
  const watched = new Set<string>()
  /** The session whose project's workflows are listed; null is the server's own. */
  let shown: string | null = null

  async function load(sessionId: string | null = shown): Promise<void> {
    if (sessionId !== shown) names.value = []
    shown = sessionId
    try {
      const result = await connection.request('workflow.list', sessionId === null ? {} : { sessionId })
      if (sessionId !== shown) return
      available.value = result.available
      names.value = result.items.map((item) => item.name)
      error.value = null
    } catch (failure) {
      if (sessionId === shown) error.value = describe(failure)
    }
  }

  function runsFor(sessionId: string): WorkflowRun[] {
    return runs.value[sessionId] ?? []
  }

  /** Read $sessionId's runs, and keep them current from its events from now on. */
  async function loadRuns(sessionId: string): Promise<void> {
    watched.add(sessionId)
    try {
      const result = await connection.request('workflow.runs', { sessionId })
      runs.value = { ...runs.value, [sessionId]: result.items }
    } catch (failure) {
      error.value = describe(failure)
    }
  }

  /**
   * Stop refreshing $sessionId from its events — the mirror of {@link loadRuns},
   * called by the panel that watched it when it closes or switches away. The
   * rows already read stay in `runs`; a later re-open re-watches.
   */
  function unwatch(sessionId: string): void {
    watched.delete(sessionId)
  }

  /**
   * Run $workflowId's live status, or null when the read fails or the run is
   * gone. A background poll's failure deliberately does not set `error`: the
   * next event-driven `loadRuns` re-derives the row, and a panel left open
   * through a flaky moment would otherwise repeat the notice every poll.
   */
  async function status(sessionId: string, workflowId: string): Promise<MethodResult<'workflow.status'>['status'] | null> {
    try {
      return (await connection.request('workflow.status', { sessionId, workflowId })).status
    } catch {
      return null
    }
  }

  /** Start workflow $name in $sessionId; $vars become its `key=value` context. */
  async function run(sessionId: string, name: string, vars: Record<string, string> = {}): Promise<void> {
    await connection.request('workflow.run', Object.keys(vars).length === 0 ? { sessionId, name } : { sessionId, name, vars })
    void loadRuns(sessionId)
  }

  /** The pauses under way, by session and run: whoever asks again meanwhile gets the same answer. */
  const pausing = ref<Record<string, Promise<string>>>({})
  const pauseKey = (sessionId: string, workflowId: string): string => `${sessionId}/${workflowId}`

  function isPausing(sessionId: string, workflowId: string): boolean {
    return pauseKey(sessionId, workflowId) in pausing.value
  }

  /** Pause the run; the answer is how it stands then. */
  function pause(sessionId: string, workflowId: string): Promise<string> {
    const id = pauseKey(sessionId, workflowId)
    const under = pausing.value[id]
    if (under !== undefined) return under
    const asked = (async () => {
      try {
        const { status } = await connection.request('workflow.pause', { sessionId, workflowId })
        if (watched.has(sessionId)) void loadRuns(sessionId)
        return status
      } finally {
        pausing.value = Object.fromEntries(Object.entries(pausing.value).filter(([other]) => other !== id))
      }
    })()
    pausing.value = { ...pausing.value, [id]: asked }
    return asked
  }

  async function resume(sessionId: string, workflowId: string): Promise<void> {
    await connection.request('workflow.resume', { sessionId, workflowId })
    void loadRuns(sessionId)
  }

  connection.onHello(() => {
    void load()
    // What moved while nothing arrived.
    for (const sessionId of watched) void loadRuns(sessionId)
  })

  connection.onEvent((envelope) => {
    const background = backgroundRunOf(envelope)
    if (background !== null) {
      if (background.workflow && background.parent !== null && watched.has(background.parent)) void loadRuns(background.parent)
      return
    }
    const sessionId = envelope.sessionId
    if (sessionId === null || !watched.has(sessionId)) return
    if (envelope.type === 'turn.completed') {
      void loadRuns(sessionId)
    } else if (envelope.type === 'tool.started' || envelope.type === 'tool.finished') {
      if ((envelope.data as unknown as Events['tool.started']).name === 'Workflow') void loadRuns(sessionId)
    } else if (envelope.type === 'subagent.started' && !runsFor(sessionId).some((run) => run.running && run.workflowId)) {
      // The first agent of a run is the first word of it: from here on it can be named.
      void loadRuns(sessionId)
    }
  })

  return { available, names, runs, error, load, runsFor, loadRuns, unwatch, status, run, isPausing, pause, resume }
})

/**
 * `key=value` pairs from what a user typed (whitespace-separated), or the
 * reason they cannot be sent: a workflow's context values are single words.
 */
export function parseVars(text: string): Record<string, string> | string {
  const vars: Record<string, string> = {}
  for (const pair of text.trim().split(/\s+/).filter((part) => part !== '')) {
    const at = pair.indexOf('=')
    if (at <= 0 || at === pair.length - 1) return `"${pair}" is not key=value`
    const name = pair.slice(0, at)
    if (!/^[A-Za-z_][A-Za-z0-9_.-]{0,63}$/.test(name)) return `"${name}" is not a valid name`
    vars[name] = pair.slice(at + 1)
  }
  return vars
}
