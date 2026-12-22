import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { MethodResult } from '../../protocol/generated'
import { ProtocolError } from '../../protocol/jsonrpc'
import { describe } from '../session'
import { useConnectionStore } from '../connection'
import { backgroundRunOf } from './bgParent'
import { isLive, normalizeRun, type AgentRun } from './tree'
import { isStalled, observeStall, stallSeconds, type StallTrack } from './stall'

export type TranscriptEntry = MethodResult<'agents.transcript'>['items'][number]
export type ControlVerb = 'cancel' | 'pause' | 'resume' | 'background'
/** How a message rides to a running run: at its next step (`steer`, the wire
 * default) or skipping that step's unstarted sequential calls (`interrupt`). */
export type MessageMode = 'steer' | 'interrupt'

/** A message sent to a run that its transcript has not shown arriving yet. */
export interface PendingMessage {
  text: string
  msgId?: string
  /** `undelivered`: what it was for ended before reading it; `kept`: the same, and whoever resumes the workflow step reads it. */
  status: 'sending' | 'queued' | 'resuming' | 'failed' | 'undelivered' | 'kept'
  error?: string
  /** The delivery mode the message was sent with; `interrupt` rows badge `⚡`. */
  mode?: MessageMode
  /** Whose word it counts as where it is read; `parent` is the main agent's. */
  from?: 'user' | 'parent'
}

/** What has a transcript and takes messages: a run of the session by its id, or a step of a workflow run. */
export type RunTarget = string | { runId: string; stepId: string }

/** One run's agent view: its own transcript as read so far, and what was sent to it. */
export interface RunTranscript {
  items: TranscriptEntry[]
  offset: number
  more: boolean
  finished: boolean
  /** The run ended and its log was swept since: there is nothing to show, and nothing went wrong. */
  expired: boolean
  loading: boolean
  error: string | null
  pending: PendingMessage[]
  /** How often the log says that a run ended: once for the run, once for each continuation. */
  ends: number
  /** The end that the continuation asked for here will write; null while none is under way. */
  continuedUntil: number | null
  /** What the log read so far says became of a message, by its id: an item that says so may have fallen off since. */
  fates: Record<string, MessageFate>
}

type MessageFate = 'read' | 'undelivered' | 'kept'

/** What $items say became of messages; the last word about one holds. */
function fatesIn(items: TranscriptEntry[]): Record<string, MessageFate> {
  const fates: Record<string, MessageFate> = {}
  for (const item of items) {
    if (typeof item.msgId !== 'string') continue
    if (item.t === 'inbox') fates[item.msgId] = 'read'
    else if (item.t === 'status' && item.status === 'inbox') fates[item.msgId] = item.outcome === LEFT_UNREAD ? 'kept' : 'undelivered'
  }
  return fates
}

/** How a run can end; a status line with another outcome is a note on the way. */
const OUTCOMES: readonly unknown[] = ['complete', 'empty', 'failed', 'cancelled', 'backgrounded', 'step_cap']

/** The outcome of a note in a transcript about a message its run did not read, but whoever resumes the work will. */
const LEFT_UNREAD = 'left a message unread'

/** Pages {@see useAgentsStore.loadTranscript} reads before it shows what it has, and reads on. */
const PAGES_PER_STEP = 16

/** How often the runs outside the session's turns are asked again while one of them works. */
export const BACKGROUND_POLL_MS = 4000

/** Items a view keeps; older ones fall off the front. */
const MAX_ITEMS = 2000

function key(sessionId: string, target: RunTarget): string {
  return typeof target === 'string' ? `${sessionId}/${target}` : `${sessionId}/${target.runId}#${target.stepId}`
}

function emptyTranscript(): RunTranscript {
  return { items: [], offset: 0, more: false, finished: false, expired: false, loading: false, error: null, pending: [], ends: 0, continuedUntil: null, fates: {} }
}

/**
 * The sessions' delegated runs as the Agents panel and the agent view need
 * them (roadmap O-6c): `agents.subtree` — every run the session's log and the
 * server's live feed know, including runs that finished before this tab
 * followed the session — and, per run, its own transcript (`agents.transcript`,
 * read forward from a byte offset) and the messages sent to it
 * (`agents.message`, `agents.control`). The live beats themselves arrive on
 * the session's own events, which the session reducer keeps; the panel folds
 * the two ({@see import('./tree').foldRuns}). No event tells of what the runs
 * outside the turns do — background agents, `/bg` sessions, workflows — so
 * those alone are asked again while a view shows them and one works
 * ({@see follow}).
 */
export const useAgentsStore = defineStore('agents', () => {
  const connection = useConnectionStore()
  const seeds = ref<Record<string, Record<string, unknown>[]>>({})
  const errors = ref<Record<string, string | null>>({})
  /** Sessions the server answered for without having them open: their runs can only be read. */
  const notOpen = ref<Record<string, boolean>>({})
  const transcripts = ref<Record<string, RunTranscript>>({})
  /**
   * The catalogue's `color:` names resolved by the server to `#rrggbb`
   * (P-AGENT.c: agents.list), keyed by agent name — the same hex the TUI
   * strip paints under the default theme (the server resolves against
   * Theme::dark(), so a themed TUI may paint word-colors differently),
   * already contrast-checked. Kept here (not in the tree fold,
   * which stays pure) so any run row can look one up by name.
   */
  const catalogue = ref<Record<string, string>>({})
  /**
   * C-AGT-4.c: each catalogue name's presenting `mode:` as the server read it
   * off the preset's frontmatter — `primary`, `subagent` or `all` (the
   * leniency answer for a built-in or an unreadable declaration; rows from a
   * server older than the field default to `all` too, never hiding an agent).
   * Kept beside {@see catalogue} for the same reason: the roster is launch
   * state of the server, not of any one run.
   */
  const roster = ref<Record<string, string>>({})
  /** Each seed's own `color` hex, keyed by run id — the live preset color. */
  const runColors = ref<Record<string, string>>({})
  /** The session whose project's catalogue is held (or being read); undefined before the first. */
  let catalogueOf: string | undefined

  /**
   * CWP-03 (PTV-P01 parity): the live stall detector's per-run threads, keyed
   * `${sessionId}/${agentId}` in the same shape transcripts use, and the badge
   * state derived from them — per session, the running agents whose output has
   * sat under the char-proxy floor for the whole window, mapped to their whole
   * stalled seconds. The arithmetic is the pure port in `./stall`; the Agents
   * panel re-observes its fold on every change and on its own tick, since
   * silence — unlike the server's per-tick pump — brings no arrival of its own.
   */
  const stallTracks = ref<Record<string, StallTrack>>({})
  const stalledRuns = ref<Record<string, Record<string, number>>>({})

  /**
   * Fold this instant's run rows of $sessionId into the stall detector at
   * $nowMs (the local wall clock; specs pass a synthetic one): a first-sighted
   * live run records a baseline, a newer beat resets or accrues its window, a
   * terminal or departed run loses its thread, and {@see stalledRuns} carries
   * the verdict for the badge.
   */
  function observeStalls(sessionId: string, runs: Record<string, AgentRun>, nowMs: number): void {
    const tracks: Record<string, StallTrack> = { ...stallTracks.value }
    const stalled: Record<string, number> = {}
    for (const [agentId, run] of Object.entries(runs)) {
      const trackKey = key(sessionId, agentId)
      const track = observeStall(tracks[trackKey], run, nowMs)
      if (track === undefined) {
        delete tracks[trackKey]
        continue
      }
      tracks[trackKey] = track
      if (isStalled(track, run, nowMs)) stalled[agentId] = Math.floor(stallSeconds(track, run, nowMs))
    }
    const prefix = `${sessionId}/`
    for (const trackKey of Object.keys(tracks)) {
      if (trackKey.startsWith(prefix) && runs[trackKey.slice(prefix.length)] === undefined) delete tracks[trackKey]
    }
    stallTracks.value = tracks
    const next: Record<string, Record<string, number>> = {}
    for (const [id, seconds] of Object.entries(stalledRuns.value)) {
      if (id !== sessionId) next[id] = seconds
    }
    if (Object.keys(stalled).length > 0) next[sessionId] = stalled
    stalledRuns.value = next
  }

  /**
   * C-AGT-4.c: the agents a browser may offer as the session's primary —
   * exactly what the TUI's /agent cycle presents: every roster name whose
   * declared mode is not `subagent`, sorted the way Chat's
   * presentedPrimaryAgents() sorts it.
   */
  const primaryRoster = computed(() =>
    Object.entries(roster.value)
      .filter(([, mode]) => mode !== 'subagent')
      .map(([name]) => name)
      .sort(),
  )

  function seed(sessionId: string): Record<string, unknown>[] {
    return seeds.value[sessionId] ?? []
  }

  /** The server's contrast-checked hex for run $agentId of $name, if it has one. */
  function colorFor(agentId: string, name: string): string | null {
    return runColors.value[agentId] ?? catalogue.value[name] ?? null
  }

  /** Index the `color` hexes $items carry (a seed or a catalogue roster). */
  function indexColors(items: Record<string, unknown>[], byName: boolean): void {
    for (const item of items) {
      const color = typeof item.color === 'string' ? item.color : ''
      const id = typeof item.id === 'string' ? item.id : ''
      const name = typeof item.name === 'string' ? item.name : ''
      if (color === '' || (byName ? name === '' : id === '')) continue
      if (byName) catalogue.value = { ...catalogue.value, [name]: color }
      else runColors.value = { ...runColors.value, [id]: color }
    }
  }

  /**
   * Read the delegation catalogue of $sessionId's project, once per session on
   * screen: its agents are what that session can run, and their colors name
   * the runs' dots.
   */
  async function refreshCatalogue(sessionId: string): Promise<void> {
    if (catalogueOf === sessionId) return
    catalogueOf = sessionId
    try {
      const result = await connection.request('agents.list', { sessionId })
      if (catalogueOf !== sessionId) return
      const items = result.items as Record<string, unknown>[]
      catalogue.value = {}
      indexColors(items, true)
      // C-AGT-4.c: index the same rows' modes beside their colors, one read
      // serving the Agents panel, the picker and the strip alike.
      const modes: Record<string, string> = {}
      for (const item of items) {
        const name = typeof item.name === 'string' ? item.name : ''
        if (name === '') continue
        modes[name] = typeof item.mode === 'string' ? item.mode : 'all'
      }
      roster.value = modes
    } catch {
      if (catalogueOf !== sessionId) return
      // Another project's agents are not on offer here.
      catalogueOf = undefined
      catalogue.value = {}
      roster.value = {}
      // The dots keep their status colors; the next refresh tries again.
    }
  }

  async function refresh(sessionId: string): Promise<void> {
    void refreshCatalogue(sessionId)
    try {
      const result = await connection.request('agents.subtree', { sessionId })
      seeds.value = { ...seeds.value, [sessionId]: result.items }
      notOpen.value = { ...notOpen.value, [sessionId]: result.open === false }
      indexColors(result.items, false)
      errors.value = { ...errors.value, [sessionId]: null }
    } catch (failure) {
      errors.value = { ...errors.value, [sessionId]: describe(failure) }
    }
  }

  /** The sessions some view shows the runs of. */
  const followers = new Map<string, { views: number; timer: ReturnType<typeof setTimeout> | null; asking: boolean; again: boolean }>()
  /** The ids that were answered as runs outside the turns, by session. */
  const outside = new Map<string, Set<string>>()

  /** Ask for the runs outside $sessionId's turns, and again later while one works. */
  async function refreshBackground(sessionId: string): Promise<void> {
    const follower = followers.get(sessionId)
    if (follower === undefined) return
    if (follower.asking) {
      follower.again = true
      return
    }
    if (follower.timer !== null) clearTimeout(follower.timer)
    follower.timer = null
    follower.asking = true
    let working = false
    try {
      const { items } = await connection.request('agents.subtree', { sessionId, background: true })
      const ids = new Set(items.map((item) => String(item.id)))
      const before = outside.get(sessionId) ?? new Set<string>()
      outside.set(sessionId, new Set([...before, ...ids]))
      // One the server no longer lists stays as it ended; one that had not ended is not known to work.
      const kept = seed(sessionId).filter((item) => !ids.has(String(item.id)) && !(before.has(String(item.id)) && item.op !== 'finished'))
      seeds.value = { ...seeds.value, [sessionId]: [...kept, ...items] }
      working = items.some((item) => {
        const run = normalizeRun(item)
        return run !== null && isLive(run)
      })
    } catch {
      // The rows stay as they were; the next event or view asks again.
    }
    follower.asking = false
    if (followers.get(sessionId) !== follower) return
    if (follower.again) {
      follower.again = false
      void refreshBackground(sessionId)
    } else if (working) {
      follower.timer = setTimeout(() => void refreshBackground(sessionId), BACKGROUND_POLL_MS)
    }
  }

  /** Read $sessionId's runs and keep them current until the answer is called. */
  function follow(sessionId: string): () => void {
    const follower = followers.get(sessionId) ?? { views: 0, timer: null, asking: false, again: false }
    followers.set(sessionId, follower)
    if (++follower.views === 1) void refresh(sessionId).then(() => refreshBackground(sessionId))
    let released = false
    return () => {
      if (released) return
      released = true
      if (--follower.views > 0) return
      if (follower.timer !== null) clearTimeout(follower.timer)
      followers.delete(sessionId)
      outside.delete(sessionId)
    }
  }

  connection.onHello(() => {
    for (const sessionId of followers.keys()) void refresh(sessionId).then(() => refreshBackground(sessionId))
  })

  connection.onEvent((envelope) => {
    const parent = backgroundRunOf(envelope)?.parent ?? null
    if (parent !== null) void refreshBackground(parent)
  })

  function transcript(sessionId: string, target: RunTarget): RunTranscript {
    return transcripts.value[key(sessionId, target)] ?? emptyTranscript()
  }

  function put(sessionId: string, target: RunTarget, view: RunTranscript): void {
    transcripts.value = { ...transcripts.value, [key(sessionId, target)]: view }
  }

  function readPage(sessionId: string, target: RunTarget, offset: number): Promise<MethodResult<'agents.transcript'>> {
    return typeof target === 'string'
      ? connection.request('agents.transcript', { sessionId, agentId: target, offset })
      : connection.request('workflow.transcript', { sessionId, ...target, offset })
  }

  function post(sessionId: string, target: RunTarget, message: { text: string; mode?: MessageMode }): Promise<MethodResult<'agents.message'>> {
    return typeof target === 'string'
      ? connection.request('agents.message', { sessionId, agentId: target, ...message })
      : connection.request('workflow.message', { sessionId, ...target, ...message })
  }

  /** The views of each transcript. */
  const readers = new Map<string, { views: number }>()

  /**
   * Keep $target's transcript until the answer is called; with its last view
   * it is dropped, but for what was sent to it and is still open.
   */
  function viewTranscript(sessionId: string, target: RunTarget): () => void {
    const id = key(sessionId, target)
    const reader = readers.get(id) ?? { views: 0 }
    readers.set(id, reader)
    reader.views++
    let released = false
    return () => {
      if (released) return
      released = true
      if (--reader.views > 0) return
      readers.delete(id)
      const { pending, continuedUntil } = transcript(sessionId, target)
      const others = Object.fromEntries(Object.entries(transcripts.value).filter(([other]) => other !== id))
      transcripts.value = pending.length > 0 || continuedUntil !== null ? { ...others, [id]: { ...emptyTranscript(), pending, continuedUntil } } : others
    }
  }

  /**
   * Read what $target's log holds past what this view has, to its end; $fresh
   * starts over from the first byte. A long one shows what was read so far, and
   * is read no further once nobody looks at it any more.
   */
  async function loadTranscript(sessionId: string, target: RunTarget, fresh = false): Promise<void> {
    const reader = readers.get(key(sessionId, target))
    const gone = (): boolean => readers.get(key(sessionId, target)) !== reader
    const current = fresh ? { ...emptyTranscript(), pending: transcript(sessionId, target).pending, continuedUntil: transcript(sessionId, target).continuedUntil } : transcript(sessionId, target)
    if (current.loading) return
    put(sessionId, target, { ...current, loading: true })
    let view: RunTranscript = { ...current, loading: true, error: null }
    try {
      for (let page = 1; ; page++) {
        const from = view.offset
        const result = await readPage(sessionId, target, from)
        if (gone()) return
        const items = [...view.items, ...result.items]
        view = {
          ...view,
          items: items.length > MAX_ITEMS ? items.slice(items.length - MAX_ITEMS) : items,
          ends: view.ends + result.items.filter((item) => item.t === 'status' && OUTCOMES.includes(item.outcome)).length,
          offset: result.offset,
          more: result.more,
          finished: result.finished,
          fates: { ...view.fates, ...fatesIn(result.items) },
        }
        if (!result.more || result.offset <= from) break
        if (page % PAGES_PER_STEP === 0) {
          const { pending, continuedUntil } = transcript(sessionId, target)
          put(sessionId, target, { ...view, pending, continuedUntil })
        }
      }
    } catch (failure) {
      if (gone()) return
      const expired = failure instanceof ProtocolError && failure.kind === 'transcript_expired'
      view = expired ? { ...view, expired, finished: true } : { ...view, error: describe(failure) }
    }
    // What the run has read is no longer pending; the last note about one it did not says what became of it.
    setPending(sessionId, target, (pending) => pending.flatMap((message) => {
      const fate = message.msgId === undefined ? undefined : view.fates[message.msgId]
      if (fate === 'read') return []
      return fate === undefined ? [message] : [{ ...message, status: fate }]
    }))
    // What was sent while this was read is in the view by now, not in what was read.
    const { pending, continuedUntil } = transcript(sessionId, target)
    put(sessionId, target, { ...view, pending, continuedUntil, loading: false })
    if (continuedUntil !== null && view.ends >= continuedUntil) endContinuation(sessionId, target)
  }

  /**
   * A finished run was asked to go on: what does so is a run of its own, but
   * writes in this one's transcript, which is worth reading until it ended.
   */
  function beginContinuation(sessionId: string, target: RunTarget): void {
    const view = transcript(sessionId, target)
    put(sessionId, target, { ...view, continuedUntil: Math.max(view.continuedUntil ?? 0, view.ends) + 1 })
  }

  /** The continuation ended, or never came to be. */
  function endContinuation(sessionId: string, target: RunTarget): void {
    const view = transcript(sessionId, target)
    if (view.continuedUntil === null) return
    put(sessionId, target, { ...view, continuedUntil: null, pending: view.pending.filter((message) => message.status !== 'resuming') })
  }

  function setPending(sessionId: string, target: RunTarget, update: (pending: PendingMessage[]) => PendingMessage[]): void {
    const view = transcript(sessionId, target)
    put(sessionId, target, { ...view, pending: update(view.pending) })
  }

  /**
   * Send $text to $target: into its mailbox while it runs, as a
   * follow-up once it finished. $mode rides `agents.message` — `interrupt`
   * skips the current step's unstarted sequential calls, `steer` (or, on
   * the wire, nothing) delivers at the next step boundary. The message shows
   * as pending until the run's transcript shows it read.
   *
   * Pairing law: an answer settles exactly one pending row — this send's own
   * row while it is still listed, otherwise the OLDEST row still sending the
   * same text, never scanning backward. The wire carries no client-side id
   * (the server mints msgId only for the answer), so a send's identity is its
   * entry object first and text+FIFO by contract once a hot reload or reset
   * drops that object; concurrent same-text sends settle independently, each
   * against its own row.
   */
  async function message(sessionId: string, target: RunTarget, text: string, mode?: MessageMode): Promise<PendingMessage> {
    const entry: PendingMessage = { text, status: 'sending', ...(mode ? { mode } : {}) }
    setPending(sessionId, target, (pending) => [...pending, entry])
    let settled: PendingMessage
    try {
      const result = await post(sessionId, target, { text, ...(mode ? { mode } : {}) })
      settled = { text, status: result.status, ...(result.msgId ? { msgId: result.msgId } : {}), ...(result.from ? { from: result.from } : {}), ...(mode ? { mode } : {}) }
    } catch (failure) {
      settled = { text, status: 'failed', error: describe(failure), ...(mode ? { mode } : {}) }
    }
    setPending(sessionId, target, (pending) => {
      const own = pending.indexOf(entry)
      const index = own !== -1 ? own : pending.findIndex((p) => p.text === text && p.status === 'sending')
      if (index === -1) return pending
      return pending.map((p, i) => (i === index ? settled : p))
    })
    if (settled.status === 'resuming') beginContinuation(sessionId, target)
    return settled
  }

  async function control(sessionId: string, agentId: string, verb: ControlVerb): Promise<void> {
    const { status } = await connection.request('agents.control', { sessionId, agentId, verb })
    if (status === 'resuming') beginContinuation(sessionId, agentId)
  }

  /** What $target was sent and its transcript, read past its end, says nothing of: nobody read it. */
  function giveUpUnread(sessionId: string, target: RunTarget): void {
    setPending(sessionId, target, (pending) => pending.map((message) => (message.status === 'queued' ? { ...message, status: 'undelivered' } : message)))
  }

  function dismissPending(sessionId: string, target: RunTarget, index: number): void {
    setPending(sessionId, target, (pending) => pending.filter((_, i) => i !== index))
  }

  /** Forget the newest message $text to $target that could not be sent. */
  function dismissFailed(sessionId: string, target: RunTarget, text: string): void {
    const at = transcript(sessionId, target).pending.map((message) => message.text === text && message.status === 'failed').lastIndexOf(true)
    if (at !== -1) dismissPending(sessionId, target, at)
  }

  return { seeds, errors, notOpen, transcripts, catalogue, roster, primaryRoster, runColors, seed, colorFor, refresh, follow, refreshCatalogue, transcript, viewTranscript, loadTranscript, message, control, endContinuation, giveUpUnread, dismissPending, dismissFailed, stallTracks, stalledRuns, observeStalls }
})
