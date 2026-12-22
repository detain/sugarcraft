import { defineStore } from 'pinia'
import { ref, watch } from 'vue'
import type { MethodParams, MethodResult, SessionSummary } from '../protocol/generated'
import { useConnectionStore } from './connection'
import { readJson, writeJson } from './storage'

export type SessionRun = MethodResult<'session.children'>['items'][number]

/** What one session, or one run, started, as far as it was read. */
export interface Branch {
  items: SessionRun[]
  /** Where the next page starts; null when everything was read. */
  cursor: string | null
  total: number
  running: number
  /** A page is being read because somebody asked for it (not a refresh). */
  loading: boolean
  failed: boolean
}

/** One visible line below a session of the tree. */
export interface TreeRow {
  key: string
  kind: 'run' | 'more' | 'failed'
  /** 2 is what the session itself started. */
  level: number
  /** The branch the line is in: what "more" and "failed" load. */
  sessionId: string
  parentRunId: string | null
  run: SessionRun | null
  /** Whether the run is unfolded; undefined when it started nothing. */
  expanded?: boolean
  /** Runs left to show, on a "more" line. */
  left?: number
}

/** Runs read at a time. */
export const PAGE = 50
/** Most runs the server answers with at once; a refresh re-reads no more. */
const REFRESH_MAX = 200
/** Pages one "show more" reads when everything on a page was listed already. */
const MAX_PAGES_PER_CLICK = 20

/** The key of a session's own line, or of one of its runs. */
export function treeKey(sessionId: string, runId: string | null = null): string {
  return runId === null ? sessionId : `${sessionId}/${runId}`
}

function emptyBranch(): Branch {
  return { items: [], cursor: null, total: 0, running: 0, loading: false, failed: false }
}

/**
 * The sidebar's sessions as a tree: which are unfolded and what each started
 * (`session.children`). Nothing is read before its parent is unfolded, and
 * reading never opens the session. Whether the tree shows at all is a
 * preference of this browser; what is unfolded is not kept.
 */
export const useSessionTreeStore = defineStore('sessionTree', () => {
  const connection = useConnectionStore()
  // Strict read, as in transcriptView: only a stored `true` turns it on.
  const showNested = ref<boolean>(readJson<unknown>('sessions.showNested', false) === true)
  const expanded = ref<Record<string, { sessionId: string; runId: string | null }>>({})
  const branches = ref<Record<string, Branch>>({})
  /** What an event said about a session that is folded, newer than its listing. */
  const counts = ref<Record<string, { total: number; running: number }>>({})
  /** Branches being re-read, and those that changed again meanwhile. */
  const refreshing = new Map<string, boolean>()
  /** Raised when the principal goes: an answer still on its way is not the next one's. */
  let generation = 0

  watch(showNested, (on) => writeJson('sessions.showNested', on))

  function branch(sessionId: string, runId: string | null = null): Branch | undefined {
    return branches.value[treeKey(sessionId, runId)]
  }

  function put(key: string, next: Branch): void {
    branches.value = { ...branches.value, [key]: next }
  }

  function isExpanded(sessionId: string, runId: string | null = null): boolean {
    return expanded.value[treeKey(sessionId, runId)] !== undefined
  }

  /** How many runs a session has, and how many are going, by the newest word on it. */
  function tally(summary: SessionSummary): { total: number; running: number } {
    const listed = summary.children ?? { total: 0, running: 0 }
    const newer = branches.value[summary.id]?.items.length ? branches.value[summary.id] : counts.value[summary.id]
    return newer === undefined ? listed : { total: Math.max(listed.total, newer.total), running: newer.running }
  }

  function params(sessionId: string, runId: string | null, limit: number, cursor: string | null): MethodParams<'session.children'> {
    return { sessionId, limit, ...(runId === null ? {} : { parentRunId: runId }), ...(cursor === null ? {} : { cursor }) }
  }

  /** Read the next page of what a session, or run $runId of it, started. */
  async function more(sessionId: string, runId: string | null = null): Promise<void> {
    const key = treeKey(sessionId, runId)
    if (branches.value[key]?.loading) return
    const mine = generation
    put(key, { ...(branches.value[key] ?? emptyBranch()), loading: true })
    try {
      let cursor = branches.value[key]?.cursor ?? null
      for (let page = 0; page < MAX_PAGES_PER_CLICK; page++) {
        const result = await connection.request('session.children', params(sessionId, runId, PAGE, cursor))
        if (mine !== generation) return
        const before = branches.value[key] ?? emptyBranch()
        const known = new Set(before.items.map((run) => run.runId))
        const fresh = result.items.filter((run) => !known.has(run.runId))
        cursor = result.nextCursor
        put(key, { ...before, items: [...before.items, ...fresh], cursor, total: result.total, running: result.running, failed: false })
        // Runs moved between the pages: go on until the click showed something.
        if (fresh.length > 0 || cursor === null) break
      }
    } catch {
      if (mine === generation) put(key, { ...(branches.value[key] ?? emptyBranch()), failed: true })
    } finally {
      const now = branches.value[key]
      if (mine === generation && now !== undefined) put(key, { ...now, loading: false })
    }
  }

  function toggle(sessionId: string, runId: string | null = null): void {
    const key = treeKey(sessionId, runId)
    if (expanded.value[key] !== undefined) {
      expanded.value = Object.fromEntries(Object.entries(expanded.value).filter(([other]) => other !== key))
      return
    }
    expanded.value = { ...expanded.value, [key]: { sessionId, runId } }
    if (branches.value[key] === undefined || branches.value[key]?.failed) void more(sessionId, runId)
    else void refresh(sessionId, runId)
  }

  /**
   * Bring an unfolded branch up to date: what was read is read again, a run
   * already listed is updated, and one past the bound of a single answer stays
   * as it was read. A failure leaves the branch alone; the next one tries again.
   */
  async function refresh(sessionId: string, runId: string | null = null): Promise<void> {
    const key = treeKey(sessionId, runId)
    if (refreshing.has(key)) {
      refreshing.set(key, true)
      return
    }
    const before = branches.value[key]
    if (before === undefined || before.loading || before.failed) return
    const mine = generation
    refreshing.set(key, false)
    try {
      const limit = Math.min(REFRESH_MAX, Math.max(PAGE, before.items.length))
      const result = await connection.request('session.children', params(sessionId, runId, limit, null))
      const now = branches.value[key]
      if (mine !== generation || now === undefined) return
      const fresh = new Set(result.items.map((run) => run.runId))
      const rest = result.nextCursor === null ? [] : now.items.filter((run) => !fresh.has(run.runId))
      put(key, {
        ...now,
        items: [...result.items, ...rest],
        cursor: rest.length > 0 ? now.cursor : result.nextCursor,
        total: result.total,
        running: result.running,
      })
    } catch {
      // Best effort: see above.
    } finally {
      const again = refreshing.get(key) === true
      refreshing.delete(key)
      if (again && mine === generation) void refresh(sessionId, runId)
    }
  }

  /** Re-read every branch on screen below $sessionIds, the sessions listed. */
  function refreshVisible(sessionIds: string[]): void {
    if (!showNested.value || !connection.connected) return
    for (const sessionId of sessionIds) {
      if (!isExpanded(sessionId)) continue
      void refresh(sessionId)
      for (const row of rowsOf(sessionId)) {
        if (row.expanded && row.run !== null) void refresh(sessionId, row.run.runId)
      }
    }
  }

  /** The server's word on run $runId alone, whoever started it; null when it knows none, or cannot say. */
  async function lookup(sessionId: string, runId: string): Promise<SessionRun | null> {
    try {
      return (await connection.request('session.children', { sessionId, runId })).items[0] ?? null
    } catch {
      return null
    }
  }

  /** A run of $sessionId started or ended: only its count matters while it is folded. */
  async function recount(sessionId: string): Promise<void> {
    const mine = generation
    try {
      const { total, running } = await connection.request('session.children', { sessionId, limit: 1 })
      if (mine === generation) counts.value = { ...counts.value, [sessionId]: { total, running } }
    } catch {
      // The listing's own count stands.
    }
  }

  /** The visible lines below session $sessionId, top to bottom. */
  function rowsOf(sessionId: string, runId: string | null = null, level = 2): TreeRow[] {
    if (!isExpanded(sessionId, runId)) return []
    const read = branch(sessionId, runId)
    if (read === undefined) return []
    const own = { level, sessionId, parentRunId: runId }
    const rows: TreeRow[] = read.items.flatMap((run) => {
      const open = run.children > 0 ? isExpanded(sessionId, run.runId) : undefined
      return [
        { ...own, key: treeKey(sessionId, run.runId), kind: 'run' as const, run, expanded: open },
        ...(open ? rowsOf(sessionId, run.runId, level + 1) : []),
      ]
    })
    const key = treeKey(sessionId, runId)
    if (read.failed) rows.push({ ...own, key: `${key}#failed`, kind: 'failed', run: null })
    else if (read.cursor !== null && read.items.length > 0) {
      rows.push({ ...own, key: `${key}#more`, kind: 'more', run: null, left: Math.min(PAGE, Math.max(1, read.total - read.items.length)) })
    }
    return rows
  }

  /** Forget everything read: the next principal may not see it. */
  function clear(): void {
    generation++
    refreshing.clear()
    expanded.value = {}
    branches.value = {}
    counts.value = {}
  }

  connection.onEvent((envelope) => {
    if (!showNested.value || envelope.sessionId === null) return
    if (envelope.type !== 'subagent.started' && envelope.type !== 'subagent.finished') return
    const sessionId = envelope.sessionId
    if (!isExpanded(sessionId)) {
      void recount(sessionId)
      return
    }
    for (const open of Object.values(expanded.value)) {
      if (open.sessionId === sessionId) void refresh(sessionId, open.runId)
    }
  })

  return { showNested, expanded, branches, branch, isExpanded, tally, more, toggle, refresh, refreshVisible, lookup, rowsOf, clear }
})
