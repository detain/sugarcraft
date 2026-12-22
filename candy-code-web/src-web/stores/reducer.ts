import type { Events, MediaRef, PendingAsk, PermissionMode, ProtocolEvent, QueueEntry, SessionSnapshot, Usage } from '../protocol/generated'
import { cacheShare } from '../lib/format'
import { t } from '../lib/i18n'
import { utf8Length } from '../protocol/jsonrpc'
import { keepStarted } from './agents/tree'
import { isPainted, isSettledNarration, leadContext, paintedIndexes } from './stepNarration'

/**
 * The session reducer (Appendix O §7.5): what one session's events do to its
 * client-side state. Pure functions over a plain object, so the rules are
 * tested without a store, a socket or a DOM; the session store wraps the
 * object in `reactive()` and calls {@see applyEvent} for every event the
 * cursor lets through.
 *
 * The rules that make a replay harmless:
 * - rows are upserted by identity — a `message.created` by its `messageId`,
 *   a tool by its turn and `toolCallId` — so an event seen twice changes
 *   nothing the second time;
 * - a delta is appended only when its byte `offset` is exactly what this part
 *   already holds; a duplicate is dropped, and a gap is marked (the durable
 *   `assistant.completed` that follows carries the whole text);
 * - `assistant.completed` lands the reply as a row and clears the live text.
 */

export type ErrorKind = NonNullable<Events['turn.completed']['errorKind']>
const ERROR_KINDS: readonly ErrorKind[] = ['access', 'overflow', 'busy', 'request']

export type ToolStatus = 'running' | 'done' | 'error' | 'denied' | 'interrupted'

export interface UserItem {
  kind: 'user'
  key: string
  messageId?: string
  content: string
  /** `/rewind --to` can go back to before this prompt; a `!cmd` result reads like one and cannot. */
  checkpoint?: boolean
}

export interface AssistantItem {
  kind: 'assistant'
  key: string
  messageId?: string
  turnId?: string
  content: string
  reasoning?: string
  lengthStopped?: boolean
  stepsTruncated?: boolean
  /** Text streamed before a tool call: a step's words, not the settled reply. */
  step?: boolean
  /** A command's answer that reports a failure. */
  error?: boolean
  /** A command's answer: shown here, never part of the model's conversation. */
  uiOnly?: boolean
  /** What a failed provider call asks of the reader. */
  errorKind?: ErrorKind
}

export interface NoticeItem {
  kind: 'notice'
  key: string
  level: 'info' | 'warn' | 'error'
  content: string
  errorKind?: ErrorKind
}

export interface ToolItem {
  kind: 'tool'
  key: string
  turnId?: string
  toolCallId: string
  name: string
  arguments: Record<string, unknown>
  description?: string
  status: ToolStatus
  content?: string
  truncated?: boolean
  diff?: string
  durationMs?: number
  denial?: { kind: string; reason?: string }
  /** Artifact refs from the session media store — paths only, never bytes (Appendix C-7). Absent stays absent. */
  media?: MediaRef[]
  /** The server capped the ref list at MAX_EVENT_MEDIA_REFS; more artifacts exist. */
  mediaTruncated?: boolean
  reasoning?: string
  /** WEB-4 live tail: the newest tool.progress frame's tail, replaced wholesale per frame. Ephemeral paint — cleared by tool.finished. */
  progressTail?: string
  /** Highest tool.progress seq applied to this card; a lower or equal seq is a duplicate or out-of-order and is ignored. */
  progressSeq?: number
  /** True when the ring dropped bytes beyond the tail budget. */
  progressTruncated?: boolean
}

export type TranscriptItem = UserItem | AssistantItem | NoticeItem | ToolItem

export type SessionStatus = 'idle' | 'busy' | 'waiting_permission'

export interface LivePart {
  partId: string
  /** Bytes of the part received so far (offsets count UTF-8 bytes). */
  bytes: number
  text: string
  gap: boolean
}

export interface SubAgent {
  id: string
  op: string
  name?: string | null
  task?: string | null
  parentCallId?: string | null
  tail?: unknown
  outcome?: unknown
}

export interface SessionState {
  sessionId: string
  items: TranscriptItem[]
  status: SessionStatus
  turnId: string | null
  step: number
  maxSteps: number
  contextTokens: number | null
  /** Nothing can be sent: the server read the saved rows of a session it cannot run. */
  readOnly: NonNullable<SessionSnapshot['readOnly']> | null
  contextWindow: number | null
  /** The provider reports no window and `contextWindow` is a guess. */
  contextWindowAssumed: boolean
  /** The newest prompt-cache share a reply reported, and when (epoch milliseconds). */
  cache: { share: number; at: number } | null
  /** What the session may spend before the server refuses a turn. */
  spendCapUsd: number | null
  turnUsage: Usage | null
  spentUsd: number
  /**
   * WEB-5 billing parity: the server billed this session's model with no
   * price on file, so `spentUsd` is a LOWER BOUND, not an exact bill. The
   * snapshot carries the bit as `spendUnpriced`, present only when true
   * (SES-1: `SessionSnapshot::shape()` emits it exactly that way). Wire-
   * truth key flip 2026-10-23 — the reader used to chase an `unpricedModel`
   * key no server lane ever emitted in a SNAPSHOT; absent stays priced.
   * Since C-SES-2.c the per-call `usage.updated` frame's `unpricedModel`
   * (on the wire since the ≥ law, schema-named now) latches this flag
   * mid-turn.
   */
  unpriced: boolean
  permissionMode: PermissionMode | null
  queue: QueueEntry[]
  asks: PendingAsk[]
  live: LivePart | null
  reasoning: LivePart | null
  subagents: Record<string, SubAgent>
  /** CW-COVER-B F4: rows the server trimmed from the snapshot roster (display cap).
   *  Snapshot-only — live events never carry it; the wire names the field iff ≥1. */
  subagentsDropped: number
  /** The last turn's end when it was not a plain end_turn. */
  lastStop: { stopReason: string; error?: string } | null
  /** ISS-058: true while the server says older rows exist beyond what this client holds. */
  hasMoreOlder: boolean
  /** Exclusive bound to ask the next older page with; null when the server never named one. */
  olderCursor: number | null
  /**
   * The saved rows at the head of what the client holds, up to the first one
   * that ends an activity run (`leadContext`): an older page's last step
   * narration is settled against them, so a stopped turn's reply copy on
   * this side of the page boundary does not show its words a second time.
   */
  leadRows: Record<string, unknown>[]
  /** C-CTX-2.d: the served settle's one-line follow-up suggestion (`prompt.suggested`),
   *  offered as a ghost prompt until the next turn starts. Live-only: never an item,
   *  and every snapshot starts it back at null. */
  suggestedPrompt: string | null
  /**
   * C-WEB-4.d (GAP-UI-31): when the turn in flight started (epoch ms, the
   * server's clock), so the status bar can show elapsed time: the
   * `turn.started` envelope's `ts`, or the snapshot's word for it after a
   * reload. Null while no turn runs, and when a server does not say. A server
   * clock ahead of ours (stamp in our future) reads as 0:00 until real time
   * catches up (the display clamps); behind reads inflated by the skew;
   * nothing else follows from it.
   */
  turnStartedAt: number | null
  /** The running turn, or the workflow run that holds the session, was asked to stop at the end of its step. */
  stopping: boolean
  /** The newest message handed to the running turn; live-only. */
  lastSteerId: string | null
}

export function createState(sessionId: string): SessionState {
  return {
    sessionId,
    items: [],
    status: 'idle',
    turnId: null,
    step: 0,
    maxSteps: 0,
    contextTokens: null,
    readOnly: null,
    contextWindow: null,
    contextWindowAssumed: false,
    turnUsage: null,
    cache: null,
    spentUsd: 0,
    spendCapUsd: null,
    unpriced: false,
    permissionMode: null,
    queue: [],
    asks: [],
    live: null,
    reasoning: null,
    subagents: {},
    subagentsDropped: 0,
    lastStop: null,
    hasMoreOlder: false,
    olderCursor: null,
    leadRows: [],
    suggestedPrompt: null,
    turnStartedAt: null,
    stopping: false,
    lastSteerId: null,
  }
}

// ── snapshot ──────────────────────────────────────────────────────────

type Row = Record<string, unknown>

function str(value: unknown): string | undefined {
  return typeof value === 'string' ? value : undefined
}

function obj(value: unknown): Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : {}
}

/**
 * The `media` list a snapshot row's finished-call entry carries (W7 fold,
 * R16(a) — the same refs `tool.finished` stamped, derived server-side by one
 * builder). Absent or malformed stays absent: never a fabricated empty list,
 * so a pre-media row hydrates exactly as it did before the field existed.
 */
function refsFromRow(value: unknown): MediaRef[] | undefined {
  if (!Array.isArray(value)) return undefined
  const refs = value.filter(
    (entry): entry is MediaRef => typeof entry === 'object' && entry !== null
      && typeof (entry as Record<string, unknown>).artifactId === 'string',
  )
  return refs.length > 0 ? refs : undefined
}

/**
 * The transcript items one saved row shows: none for a hidden harness row,
 * the prose alone for a step's narration (its thought rides the step's first
 * tool row). A caller holding a whole page filters it through
 * `paintedIndexes` first, so words two rows share show once.
 */
export function itemsFromRow(row: Row, index: number): TranscriptItem[] {
  if (!isPainted(row)) return []
  const role = str(row.role) ?? 'user'
  const content = str(row.content) ?? ''
  const key = str(row.id) ?? `row:${index}`
  const reasoning = isSettledNarration(row) ? undefined : str(row.reasoning) || undefined

  // A call still running is saved as a placeholder row (role `system`).
  const pending = str(row.pendingToolCallId)
  if (pending !== undefined) {
    return [{
      kind: 'tool',
      key: `${key}:${pending}`,
      toolCallId: pending,
      name: str(row.pendingToolName) ?? 'tool',
      arguments: obj(row.pendingToolArguments),
      description: content || undefined,
      status: 'running',
      reasoning,
    }]
  }

  if (role === 'user') {
    return row.uiOnly === true
      ? [{ kind: 'notice', key, level: 'info', content }]
      : [{ kind: 'user', key, messageId: str(row.id), content, checkpoint: row.checkpoint === true }]
  }
  if (role === 'system') {
    return [{ kind: 'notice', key, level: row.error === true ? 'error' : 'info', content }]
  }
  if (role !== 'assistant') return []

  const results = Array.isArray(row.toolResults) ? row.toolResults : []
  if (results.length > 0) {
    return results.map((raw, n): ToolItem => {
      const result = obj(raw)
      const error = str(result.error)
      const denial = str(result.denial)
      const id = str(result.id) ?? `${n}`
      return {
        kind: 'tool',
        key: `${key}:${id}:${n}`,
        toolCallId: id,
        name: str(result.name) ?? 'tool',
        arguments: obj(result.arguments),
        description: str(result.description),
        status: denial ? 'denied' : error !== undefined ? 'error' : 'done',
        content: error ?? str(result.result) ?? '',
        diff: str(result.diff) || undefined,
        durationMs: typeof result.durationMs === 'number' ? result.durationMs : undefined,
        denial: denial ? { kind: denial, reason: error } : undefined,
        // W7 snapshot fold (R16(a)): a reload takes media from the row's refs,
        // the same list the live `tool.finished` frame carried. Absent stays
        // absent — pre-media rows hydrate exactly as they did before.
        media: refsFromRow(result.media),
        mediaTruncated: result.mediaTruncated === true ? true : undefined,
        reasoning: n === 0 ? reasoning : undefined,
      }
    })
  }

  return [{
    kind: 'assistant',
    key,
    messageId: str(row.id),
    content,
    reasoning,
    lengthStopped: row.lengthStopped === true,
    stepsTruncated: row.stepsTruncated === true,
    error: row.error === true || undefined,
    uiOnly: row.uiOnly === true || undefined,
    errorKind: errorKind(row.errorKind),
  }]
}

/**
 * Narrow one snapshot subagent row to `SubAgent`. The wire types them
 * `Record<string, unknown>` (the server's agent registry is open-ended), so
 * this is a genuine boundary check, not a cast in disguise: the `id`/`op`
 * guards are the two fields the store's own contract requires — the fold
 * previously trusted a blind `as unknown as SubAgent` and only ever checked
 * `id` at the use site (candy-code-web-STEP-05). A row missing either is a
 * schema violation and is dropped, same as a row with a non-string id was
 * before.
 */
function narrowSubAgent(raw: Record<string, unknown>): SubAgent | null {
  if (typeof raw.id !== 'string' || typeof raw.op !== 'string') return null
  const agent: SubAgent = { id: raw.id, op: raw.op }
  if (typeof raw.name === 'string' || raw.name === null) agent.name = raw.name
  if (typeof raw.task === 'string' || raw.task === null) agent.task = raw.task
  if (typeof raw.parentCallId === 'string' || raw.parentCallId === null) agent.parentCallId = raw.parentCallId
  if ('tail' in raw) agent.tail = raw.tail
  if ('outcome' in raw) agent.outcome = raw.outcome
  return agent
}

/** Replace the state with a snapshot (a reset subscribe). */
export function applySnapshot(state: SessionState, snapshot: SessionSnapshot): void {
  const painted = paintedIndexes(snapshot.messages)
  state.items = snapshot.messages.flatMap((row, i) => painted.has(i) ? itemsFromRow(row, i) : [])
  state.leadRows = leadContext(snapshot.messages)
  const paging = readPaging(snapshot)
  state.hasMoreOlder = paging.hasMoreOlder
  state.olderCursor = paging.cursor
  state.status = snapshot.status
  state.turnId = snapshot.turnId ?? null
  state.spentUsd = snapshot.spentUsd ?? 0
  // The wire key is `spendUnpriced` and the server sends it only when set
  // (typed in the generated SessionSnapshot since the protocol regen; CW-2
  // dropped the `unknown` widening seam). Any other payload value means
  // priced — the strict `=== true` is the boundary guard and stays.
  state.unpriced = snapshot.spendUnpriced === true
  state.permissionMode = snapshot.permissionMode ?? null
  state.queue = [...snapshot.queue]
  state.asks = [...snapshot.pendingAsks]
  state.live = streamedPart(snapshot.live)
  state.reasoning = streamedPart(snapshot.reasoning)
  restoreSteps(state, snapshot)
  // C-CTX-2.d: the suggestion is live-only — a snapshot never carries one.
  state.suggestedPrompt = null
  state.lastSteerId = null
  state.stopping = snapshot.stopping === true
  // CW-QUAL-A MINOR1 (m28): the turn-cost carrier is live-turn state on the
  // same law — the snapshot already bills its spend into spentUsd. A carrier
  // that survived the RESET boundary let a replayed turn.completed fold the
  // same cost a second time onto the snapshot's figure.
  state.turnUsage = null
  state.cache = null
  for (const row of snapshot.messages) noteCache(state, row.usage as Usage | undefined, Number(row.createdAt) * 1000)
  state.spendCapUsd = snapshot.spendCapUsd ?? null
  // candy-code-web-011: a RESET declares client knowledge untrustworthy, so a
  // field the snapshot leaves out returns to its createState default: no turn
  // is running, or an older server did not say. A step counter describing a
  // turn that already ended would otherwise stand until the next one.
  // `lastStop` goes with the notice row the wholesale items replacement
  // already dropped.
  state.step = snapshot.step ?? 0
  state.maxSteps = snapshot.maxSteps ?? 0
  state.readOnly = snapshot.readOnly ?? null
  state.contextTokens = snapshot.contextTokens ?? null
  state.contextWindow = snapshot.contextWindow ?? null
  state.contextWindowAssumed = snapshot.contextWindowAssumed === true
  state.turnStartedAt = snapshot.turnStartedAt ?? null
  state.lastStop = null
  state.subagents = {}
  for (const raw of snapshot.subagents ?? []) {
    const agent = narrowSubAgent(raw)
    if (agent !== null) state.subagents[agent.id] = agent
  }
  // CW-COVER-B F4: the trim counter rides the snapshot alone. Absent means the
  // server trimmed nothing, so a RESET over an older dropped count clears it.
  state.subagentsDropped = snapshot.subagentsDropped ?? 0
}

function noteCache(state: SessionState, usage: Usage | null | undefined, at: number): void {
  const share = cacheShare(usage)
  if (share !== null) state.cache = { share, at }
}

/** What streamed so far, as a snapshot has it: the next delta starts at the byte it ends on. */
function streamedPart(part: SessionSnapshot['live']): LivePart | null {
  if (part === undefined) return null
  return { partId: part.partId, bytes: part.offset + utf8Length(part.text), text: part.text, gap: part.truncated === true }
}

/**
 * Put back what the running turn said ahead of its tool calls, where a client
 * that was following holds it ({@see freezeLive}): the text as a row above the
 * call, the reasoning on the call. One whose call is on an older page stays out.
 */
function restoreSteps(state: SessionState, snapshot: SessionSnapshot): void {
  for (const step of snapshot.steps ?? []) {
    // The last one: call ids repeat across turns.
    const at = state.items.map((item) => item.kind === 'tool' ? item.toolCallId : null).lastIndexOf(step.toolCallId)
    const call = state.items[at]
    if (call?.kind !== 'tool') continue
    if (step.reasoning.trim() !== '') call.reasoning = step.reasoning
    if (step.text.trim() === '') continue
    state.items.splice(at, 0, {
      kind: 'assistant',
      key: stepKey(snapshot.live?.partId ?? '-', step.offset + utf8Length(step.text)),
      turnId: snapshot.turnId,
      content: step.text,
      step: true,
    })
  }
}

/** Open questions the server reported on (re)subscribe: authoritative, whatever the cursor. */
export function applyPendingAsks(state: SessionState, asks: PendingAsk[]): void {
  state.asks = [...asks]
  if (asks.length > 0 && state.status === 'idle') state.status = 'waiting_permission'
}

/**
 * The G4-C drop audit sentence, in one place (CW-DBA-1). The transcript row and
 * the m38 pane row paint the same copy — one source, no drift. The server sends
 * the figures; the words of this row, as of the spend, compaction and stop
 * rows, are the page's, in the language it had when the row came.
 *
 * The server answers `server.overflow` for two reasons and the action says
 * which: this tab fell behind and its ephemeral feed was dropped, or the
 * workspace host behind the session died (ccweb-parity-009). `hostLost` is that
 * second arm — there `dropped` is truthfully 0, the feed's SOURCE is gone and
 * nobody lagged, so counting a fall-behind of nothing would blame this tab for
 * the server's own loss. Same recovery, different sentence.
 */
export const overflowNoticeCopy = (dropped: number, hostLost: boolean): string =>
  hostLost
    ? t('web.transcript.host_lost')
    : t('web.transcript.overflow', { n: dropped })

export function noteOverflow(state: SessionState, dropped: number, key: string, hostLost: boolean): void {
  upsert(state, {
    kind: 'notice',
    key,
    level: 'warn',
    content: overflowNoticeCopy(dropped, hostLost),
  })
}

// ── paging (ISS-058, client consumer) ─────────────────────────────────

/**
 * The optional paging fields a snapshot may carry (ISS-058's fix shape: the
 * server pages the snapshot by `beforeIndex`/`limit` and says what is left).
 * A server that does not page yet carries NEITHER field — that is the normal
 * shape and means "this snapshot is everything", so no paging request is
 * ever sent at it. Recognised spellings are read defensively; an unknown
 * future field simply stays invisible until this widens.
 */
export function readPaging(snapshot: SessionSnapshot): { hasMoreOlder: boolean; cursor: number | null } {
  const raw = snapshot as SessionSnapshot & { hasMoreOlder?: unknown; hasMore?: unknown; oldestIndex?: unknown; olderCursor?: unknown; beforeIndex?: unknown }
  const hasMoreOlder = raw.hasMoreOlder === true || raw.hasMore === true
  const bound = raw.oldestIndex ?? raw.olderCursor ?? raw.beforeIndex
  return {
    hasMoreOlder,
    cursor: typeof bound === 'number' && Number.isInteger(bound) ? bound : null,
  }
}

/**
 * Prepend one older page below what the client holds (ISS-058). Rows are
 * taken in transcript order like any snapshot; a row every one of whose
 * item keys the client already shows is skipped (plain rows by id, tool
 * rows by the full `<rowId>:…` card keys), so a server whose page boundary
 * shifts (hidden rows, compaction) cannot duplicate a card. Rows without an
 * id get negative
 * fallback keys, `startOrdinal` steps across pages, and the page's own
 * paging fields replace the held ones — a page that names no further cursor
 * ends the walk even if the flag still promises more, because there is
 * nothing left to ask with.
 */
export function applyOlderPage(state: SessionState, page: SessionSnapshot, startOrdinal: number): number {
  // CW-DBA-17: dedupe compares FULL item keys against the keys
  // itemsFromRow mints — one place derives them, the check consumes them.
  // The old first-segment view collapsed every event-minted tool card
  // toward the literal 'tool' (key `tool:<turn>:<callId>`), so a page row
  // whose id equalled such a prefix was falsely marked as already shown.
  const present = new Set(state.items.map((item) => item.key))
  const older: TranscriptItem[] = []
  const painted = paintedIndexes(page.messages, state.leadRows)
  state.leadRows = leadContext([...page.messages, ...state.leadRows])
  let skipped = 0
  page.messages.forEach((row, i) => {
    // An unpainted row adds nothing, and counts as a hidden row always has.
    if (!painted.has(i)) return
    const id = str(row.id)
    if (id !== undefined && present.has(id)) {
      skipped++
      return
    }
    const items = itemsFromRow(row, -(startOrdinal + i) - 1)
    const fresh = items.filter((item) => !present.has(item.key))
    if (items.length > 0 && fresh.length === 0) {
      skipped++
      return
    }
    for (const item of fresh) {
      present.add(item.key)
      older.push(item)
    }
  })
  state.items = [...older, ...state.items]
  const paging = readPaging(page)
  state.hasMoreOlder = paging.hasMoreOlder
  state.olderCursor = paging.cursor
  return page.messages.length - skipped
}

// ── events ────────────────────────────────────────────────────────────

function upsert(state: SessionState, item: TranscriptItem): void {
  const at = state.items.findIndex((existing) => existing.key === item.key)
  if (at >= 0) state.items[at] = item
  else state.items.push(item)
}

/**
 * m24 (CW-COVER-B F2): the outcome class of a resolution worth a transcript
 * row. A cancellation is never a "no" (the server's PermissionResolved keeps
 * them apart on purpose) and a note-carrying answer carries feedback the
 * fold must not swallow; a plain answer with no note is the historical
 * silent clear — the answering client already knows what it did.
 */
function askResolutionOutcome(data: Events['permission.resolved']): 'unanswered' | 'answered' | null {
  if (data.cancelled === true) return 'unanswered'
  return typeof data.note === 'string' && data.note !== '' ? 'answered' : null
}

/**
 * m25 (CW-COVER-B F3): the server's turn.dequeued frame carries
 * {queueId, text?, reason: 'sent' | 'removed'} but the fold used to read only
 * queueId — a dropped queue entry vanished with its text unrecoverable and the
 * sent-vs-removed distinction was lost. 'sent' stays silent by design: the
 * prompt rides into the transcript as the turn's own user message. A removal
 * earns a notice row because it is the ONLY shape that leaves no other
 * trace — the classifier matches reason 'removed' exactly, so a frame that
 * is neither (nor a legacy one carrying no reason at all) stays silent,
 * byte-identical to before this fix. Mirrors the askResolutionOutcome split
 * (m24): content holds the server text VERBATIM (server text never
 * client-translated — F-M22 law) and rides in
 * the per-queueId key, so TranscriptItem resolves the prose at presentation and
 * a replay replaces its own row instead of stacking copies.
 */
function turnDequeuedOutcome(data: Events['turn.dequeued']): 'removed' | null {
  return data.reason === 'removed' ? 'removed' : null
}

function appendDelta(part: LivePart | null, partId: string, offset: number, text: string): LivePart {
  const current = part !== null && part.partId === partId ? part : { partId, bytes: 0, text: '', gap: false }
  if (offset < current.bytes) return current
  if (offset > current.bytes) {
    current.gap = true
  }
  current.text += text
  current.bytes = offset + utf8Length(text)
  return current
}

const stepKey = (partId: string, bytes: number): string => `step:${partId}:${bytes}`

/** Freeze the text streamed so far into a step row (a tool call is about to show). */
function freezeLive(state: SessionState, turnId: string | undefined): string | undefined {
  const reasoning = state.reasoning?.text.trim() ? state.reasoning.text : undefined
  if (state.reasoning) state.reasoning.text = ''
  const live = state.live
  if (live && live.text.trim() !== '') {
    upsert(state, {
      kind: 'assistant',
      key: stepKey(live.partId, live.bytes),
      turnId,
      content: live.text,
      step: true,
    })
  }
  if (live) {
    live.text = ''
    live.gap = false
  }
  return reasoning
}

function toolKey(turnId: string | undefined, toolCallId: string): string {
  return `tool:${turnId ?? '-'}:${toolCallId}`
}

/** The newest still-running tool row for $toolCallId (call ids repeat across turns). */
function runningTool(state: SessionState, turnId: string | undefined, toolCallId: string): ToolItem | undefined {
  const exact = state.items.find((item): item is ToolItem => item.kind === 'tool' && item.key === toolKey(turnId, toolCallId))
  if (exact) return exact
  for (let i = state.items.length - 1; i >= 0; i--) {
    const item = state.items[i]
    if (item?.kind === 'tool' && item.toolCallId === toolCallId && item.status === 'running') return item
  }
  return undefined
}

/**
 * Apply one event to $state. The envelope is the generated `ProtocolEvent`
 * discriminated union (candy-code-web-STEP-05): every arm narrows `data` by
 * `type` with no cast, and the roster is exhaustive — a new event name fails
 * the typecheck until it is triaged into an arm or the no-op list. At runtime
 * a name this client does not know still falls through the default arm
 * untouched (protocol rule: within a major, changes are additive).
 */
export function applyEvent(state: SessionState, envelope: ProtocolEvent): void {
  const turnId = envelope.turnId
  switch (envelope.type) {
    case 'message.created': {
      const { data } = envelope
      const kind = data.kind ?? data.role
      if (data.role === 'user' && kind === 'user' && data.uiOnly !== true) {
        upsert(state, { kind: 'user', key: data.messageId, messageId: data.messageId, content: data.content, checkpoint: data.checkpoint === true })
      } else if (data.role === 'assistant') {
        upsert(state, { kind: 'assistant', key: data.messageId, messageId: data.messageId, content: data.content, error: data.error === true || undefined, uiOnly: data.uiOnly === true || undefined })
      } else {
        const failed = kind === 'error' || data.error === true
        upsert(state, { kind: 'notice', key: data.messageId, level: failed ? 'error' : kind === 'warn' ? 'warn' : 'info', content: data.content })
      }
      break
    }

    case 'prompt.suggested': {
      // C-CTX-2.d: the served settle's ephemeral offer for the next prompt. It is
      // never an item — the event skips the transcript entirely, the same rule
      // the TUI's input-line ghost follows — and a fresh offer replaces the old.
      const { data } = envelope
      if (typeof data.text === 'string' && data.text !== '') state.suggestedPrompt = data.text
      break
    }

    case 'turn.started': {
      const { data } = envelope
      state.turnId = data.turnId
      state.status = 'busy'
      state.step = 0
      // C-WEB-4.d: the elapsed timer counts from this envelope's ts.
      state.turnStartedAt = envelope.ts
      state.stopping = false
      state.turnUsage = null
      state.live = null
      state.reasoning = null
      state.lastStop = null
      // C-CTX-2.d: a new turn means the ghost suggestion is about a conversation
      // state that no longer holds — drop it whether or not the user accepted.
      state.suggestedPrompt = null
      break
    }

    case 'turn.stopping': {
      state.stopping = true
      break
    }

    case 'turn.step': {
      const { data } = envelope
      state.step = data.step
      state.maxSteps = data.maxSteps
      const context = obj(data.context)
      if (typeof context.tokens === 'number') state.contextTokens = context.tokens
      if (typeof context.window === 'number') state.contextWindow = context.window
      break
    }

    case 'assistant.delta': {
      const { data } = envelope
      state.live = appendDelta(state.live, data.partId, data.offset, data.text)
      break
    }

    case 'reasoning.delta': {
      const { data } = envelope
      state.reasoning = appendDelta(state.reasoning, data.partId, data.offset, data.text)
      break
    }

    case 'assistant.narration': {
      // A narrated pane's tail (O-6a): it replaces the live text. With its
      // byte `offset`, the deltas that follow once the pane is in front
      // continue it exactly; a tail no newer than what is held is stale.
      const { data } = envelope
      if (typeof data.offset !== 'number') {
        state.live = { partId: data.partId, bytes: 0, text: data.tail, gap: true }
        break
      }
      const current = state.live !== null && state.live.partId === data.partId ? state.live : null
      const end = data.offset + utf8Length(data.tail)
      if (current !== null && end <= current.bytes) break
      const start = current !== null ? current.bytes - utf8Length(current.text) : null
      const continues = current !== null && !current.gap && start !== null && data.offset <= start
      state.live = { partId: data.partId, bytes: end, text: data.tail, gap: data.offset > 0 && !continues }
      break
    }

    case 'assistant.completed': {
      const { data } = envelope
      const key = data.messageId ?? `reply:${turnId ?? '-'}`
      // Step text already shown is part of the reply when the reply repeats it.
      // CW-1: the wire is untyped after the cast — a non-string content
      // used to THROW inside this filter (one '.includes' deref) and take
      // the whole event spine down with it. Guard the read; a malformed
      // reply still upserts by its key.
      state.items = state.items.filter((item) => !(item.kind === 'assistant' && item.step === true && item.turnId === turnId && typeof data.content === 'string' && data.content.includes(item.content.trim())))
      upsert(state, {
        kind: 'assistant',
        key,
        messageId: data.messageId,
        turnId,
        content: data.content,
        reasoning: data.reasoning || state.reasoning?.text || undefined,
        lengthStopped: data.lengthStopped,
        stepsTruncated: data.stepsTruncated,
      })
      if (state.live) {
        state.live.text = ''
        state.live.gap = false
      }
      if (state.reasoning) state.reasoning.text = ''
      if (data.usage) {
        state.turnUsage = data.usage
        noteCache(state, data.usage, envelope.ts)
      }
      break
    }

    case 'tool.started': {
      const { data } = envelope
      const reasoning = freezeLive(state, turnId)
      if (runningTool(state, turnId, data.toolCallId)?.key === toolKey(turnId, data.toolCallId)) break
      upsert(state, {
        kind: 'tool',
        key: toolKey(turnId, data.toolCallId),
        turnId,
        toolCallId: data.toolCallId,
        name: data.name,
        arguments: data.arguments ?? {},
        status: 'running',
        reasoning,
      })
      break
    }

    case 'tool.progress': {
      // WEB-4: ephemeral paint only. Never durable, never replayed, so a
      // frame that belongs to no running card (late, lost, or already
      // finished) is dropped rather than resurrected — tool.finished is
      // the contract, and it replaces the item wholesale, clearing these.
      const { data } = envelope
      const item = runningTool(state, turnId, data.toolCallId)
      if (!item) break
      if (data.seq <= (item.progressSeq ?? 0)) break
      upsert(state, {
        ...item,
        progressTail: data.tail,
        progressSeq: data.seq,
        progressTruncated: data.truncated,
      })
      break
    }

    case 'tool.finished': {
      const { data } = envelope
      const existing = runningTool(state, turnId, data.toolCallId)
      // A client that may not approve is told what the call was only now that it ran.
      const known = existing !== undefined && Object.keys(existing.arguments).length > 0
      const item: ToolItem = {
        kind: 'tool',
        key: existing?.key ?? toolKey(turnId, data.toolCallId),
        turnId,
        toolCallId: data.toolCallId,
        name: data.name,
        arguments: known ? existing.arguments : (data.arguments ?? {}),
        description: known || data.arguments === undefined ? existing?.description : undefined,
        status: data.denial ? 'denied' : data.isError ? 'error' : 'done',
        content: data.content,
        truncated: data.truncated === true,
        diff: data.diff || undefined,
        durationMs: data.durationMs,
        denial: data.denial,
        // Absent stays absent (old-server compat): the ref list lands only when
        // the event carries one — never an invented empty array (W6.3 compat law).
        media: data.media,
        mediaTruncated: data.mediaTruncated,
        reasoning: existing?.reasoning,
      }
      upsert(state, item)
      break
    }

    case 'permission.requested': {
      const { data } = envelope
      if (!state.asks.some((ask) => ask.askId === data.askId)) state.asks.push(data)
      break
    }

    case 'permission.resolved': {
      // m24 (CW-COVER-B F2): the frame is durable on the session scope and
      // carries WHY the ask went away — a cancellation note (timeout,
      // turn end, parent gone) or the reject/AskUser feedback. Dropping it
      // made an auto-rejected ask vanish exactly as if a human answered.
      // CW-EN-EU02 split: the row's content is the server's note VERBATIM
      // (server text is never client-translated — the F-M22 law); the
      // outcome rides in the key and TranscriptItem resolves the prose at
      // presentation. Keyed by askId+outcome so a replay replaces its own
      // row. A plain answer with no note keeps the historical silent clear.
      const { data } = envelope
      const outcome = askResolutionOutcome(data)
      if (outcome !== null) {
        upsert(state, {
          kind: 'notice',
          key: `ask-resolved:${outcome}:${data.askId}`,
          level: outcome === 'unanswered' ? 'warn' : 'info',
          content: typeof data.note === 'string' ? data.note : '',
        })
      }
      state.asks = state.asks.filter((ask) => ask.askId !== data.askId)
      break
    }

    case 'session.status': {
      const { data } = envelope
      state.status = data.status
      // A workflow run has no turn.completed that says it has stopped.
      if (data.status === 'idle') state.stopping = false
      break
    }

    case 'turn.queued': {
      const { data } = envelope
      if (!state.queue.some((entry) => entry.queueId === data.queueId)) {
        state.queue.push({ queueId: data.queueId, text: data.text, position: data.position })
      }
      break
    }

    case 'turn.dequeued': {
      const { data } = envelope
      if (turnDequeuedOutcome(data) === 'removed') {
        upsert(state, {
          kind: 'notice',
          key: `dequeued:removed:${data.queueId}`,
          level: 'info',
          content: typeof data.text === 'string' ? data.text : '',
        })
      }
      state.queue = state.queue.filter((entry) => entry.queueId !== data.queueId)
      break
    }

    case 'turn.steered': {
      // The message itself shows in the queue until the turn reads it, then
      // as the row the server writes where it landed. This frame only says it
      // was handed over: the dock's one-shot cue keys on it.
      state.lastSteerId = envelope.data.steerId
      break
    }

    case 'usage.updated': {
      const { data } = envelope
      if (data.turnUsage) {
        state.turnUsage = data.turnUsage
        noteCache(state, data.turnUsage, envelope.ts)
        // C-SES-2.c: the per-call Usage frame carries `unpricedModel` — the
        // model it was billed against when no price is on file, null when
        // priced. Flipping the badge HERE (not only at the next snapshot)
        // is what makes a live turn read ≥$0.00 from its very first call;
        // an unpriced frame latches, a priced frame never un-latches a
        // mid-turn truth the ledger already recorded.
        if (typeof data.turnUsage.unpricedModel === 'string' && data.turnUsage.unpricedModel !== '') {
          state.unpriced = true
        }
      }
      break
    }

    case 'turn.completed': {
      const { data } = envelope
      // Whatever streamed and never settled (a cancel) stays visible as it was.
      if (state.live && state.live.text.trim() !== '') freezeLive(state, turnId)
      for (const item of state.items) {
        if (item.kind === 'tool' && item.status === 'running' && (item.turnId === undefined || item.turnId === turnId)) {
          item.status = 'interrupted'
        }
      }
      state.live = null
      state.reasoning = null
      state.lastStop = data.stopReason === 'end_turn' ? null : { stopReason: data.stopReason, error: data.error }
      if (data.stopReason !== 'end_turn') {
        upsert(state, {
          kind: 'notice',
          key: `stop:${turnId ?? envelope.seq ?? '-'}`,
          level: data.stopReason === 'error' ? 'error' : 'warn',
          content: stopText(data.stopReason, data.error),
          errorKind: errorKind(data.errorKind),
        })
      }
      if (state.turnUsage?.costUsd) state.spentUsd += state.turnUsage.costUsd
      // CW-QUAL-A MINOR1 (m28): the fold CONSUMES the carrier — mirroring
      // the null-at-turn-open in turn.started — so a late or duplicate
      // turn.completed can never add the same cost twice.
      state.turnUsage = null
      state.turnId = null
      // C-WEB-4.d: the turn is over; the timer hides with it.
      state.turnStartedAt = null
      state.stopping = false
      break
    }

    case 'context.changed': {
      // A model switch: the occupancy is a share of the new model's window.
      // A settled turn: its size, which a turn of one step tells nowhere else.
      const { data } = envelope
      if (data.contextTokens !== undefined) state.contextTokens = data.contextTokens
      if (data.contextWindow !== undefined) {
        state.contextWindow = data.contextWindow
        state.contextWindowAssumed = data.contextWindowAssumed === true
      }
      break
    }

    case 'compaction.completed': {
      const { data } = envelope
      upsert(state, {
        kind: 'notice',
        key: `compaction:${envelope.seq ?? envelope.ts}`,
        level: 'info',
        content: t('web.transcript.compacted', { kind: data.kind, before: data.before, after: data.after }),
      })
      break
    }

    case 'spend_cap.breached': {
      const { data } = envelope
      upsert(state, {
        kind: 'notice',
        key: `spend:${envelope.seq ?? envelope.ts}`,
        level: 'warn',
        content: t('web.transcript.spend_cap', { spent: `$${data.spent.toFixed(2)}`, cap: `$${data.cap.toFixed(2)}` }),
      })
      break
    }

    case 'subagent.started':
    case 'subagent.progress':
    case 'subagent.finished': {
      const { data } = envelope
      // Only `started` names the task: a later beat must not blank it.
      state.subagents[data.id] = keepStarted(state.subagents[data.id], data)
      break
    }

    case 'session.updated': {
      const { data } = envelope
      // ccweb-parity-003: the server-scope announcement carries the whole
      // SessionSummary with a null envelope sessionId, so the identity to
      // match is data.id, not the envelope slot the old arm assumed (which
      // is why this fold never fired on the real wire shape). The spine
      // (connection.handleServerEvent) forwards only to the named session's
      // follower; the fold keeps its own gate so a summary for another
      // session can never re-pin this pane's chip.
      if (data.id !== state.sessionId) break
      if (data.permissionMode !== undefined) state.permissionMode = data.permissionMode ?? null
      break
    }

    // Roster events the SESSION reducer deliberately folds nothing for — each
    // is owned by another store (approvals/contextSources for the ask and
    // context lanes, the agents stores for bg.*/todo.updated, the sessions
    // store for session.created/deleted, connection for server.*, clientTools
    // for tool.client.call, the session store for transcript.rewritten,
    // the workflow steps store for workflow.progress). Listed explicitly
    // so the default arm can witness
    // exhaustiveness instead of swallowing a new name silently.
    case 'bg.completed':
    case 'bg.started':
    case 'bg.status':
    case 'permission.asked':
    case 'permission.settled':
    case 'server.overflow':
    case 'server.shutdown':
    case 'server.tick':
    case 'session.created':
    case 'session.deleted':
    case 'transcript.rewritten':
    case 'todo.updated':
    case 'tool.client.call':
    case 'workflow.progress':
      break

    default: {
      // Every EventName has an arm above, so `envelope` narrows to `never`
      // here: adding a protocol event breaks this line until the new name is
      // triaged (candy-code-web-STEP-05). At runtime an unknown name — a
      // future server within the major — still just falls through untouched.
      const _exhaustive: never = envelope
      void _exhaustive
    }
  }
}

/** A kind this page has advice for; one from a newer server has none. */
function errorKind(value: unknown): ErrorKind | undefined {
  return ERROR_KINDS.find((kind) => kind === value)
}

export function stopText(stopReason: string, error?: string): string {
  switch (stopReason) {
    case 'cancelled':
      return t('web.transcript.stop_cancelled')
    case 'max_steps':
      return t('web.transcript.stop_max_steps')
    case 'length':
      return t('web.transcript.stop_length')
    case 'spend_cap':
      return t('web.transcript.stop_spend_cap')
    case 'loop_guard':
      // ISS-113: was falling through to the generic `Turn ended (loop_guard).`
      // row; the TUI names the guard (chat.turn.loop_guard), so the web
      // transcript must not read it as an unexplained end.
      return t('web.transcript.stop_loop_guard')
    case 'error':
      return error ? t('web.transcript.stop_error_reason', { reason: error }) : t('web.transcript.stop_error')
    default:
      return t('web.transcript.stop_other', { reason: stopReason })
  }
}
