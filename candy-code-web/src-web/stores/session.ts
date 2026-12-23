import { defineStore, getActivePinia } from 'pinia'
import { computed, reactive, ref, watch } from 'vue'
import { SeqCursor } from '../protocol/cursor'
import { SNAPSHOT_PAGE_LIMIT, randomKey } from '../protocol/client'
import { IDEMPOTENT_METHODS, type EventEnvelope, type MethodName, type MethodParams, type MethodResult, type PermissionMode, type Subscription } from '../protocol/generated'
import { ProtocolError } from '../protocol/jsonrpc'
import { leavesOpen, outcomeUnknown } from '../protocol/outcome'
import { runClientAction } from '../lib/clientActions'
import { findCommand } from '../lib/commandRows'
import { oneLine } from '../lib/format'
import { t } from '../lib/i18n'
import { unsentText } from '../lib/unsentText'
import type { AnswerOptions } from '../lib/askAnswer'
import { answeredElsewhere, respondNotice } from '../lib/respondNotice'
import type { PastedDocument, PastedImage } from '../lib/paste'
import { useConnectionStore } from './connection'
import { useClientToolsStore } from './clientTools'
import { useDraftsStore } from './drafts'
import { markIncognito } from './incognito'
import { useLayoutStore } from './layout'
import { sentMessages, type SentMessage } from './sentMessages'
import { useSessionsStore } from './sessions'
import { applyEvent, applyOlderPage, applyPendingAsks, applySnapshot, createState, noteOverflow, overflowNoticeCopy, type ToolItem } from './reducer'

export type Delivery = 'queue' | 'steer' | 'interrupt'
/** What a rewind restores: `/rewind`'s own scope words. */
export type RewindScope = 'chat' | 'files' | 'both'
export type Phase = 'idle' | 'subscribing' | 'live'

/** One row of the server's command catalogue: this page's only list of commands. */
export type CommandInfo = MethodResult<'command.list'>['items'][number]

/** How long a session keeps following after its view closes (Appendix O §7.5). */
export const RELEASE_GRACE_MS = 30_000

/** Whether this page has said that this browser stores nothing. */
let saidNotKept = false

/** How long to wait for what a killed process left running to let go of its session, try by try. */
const LOCKED_RETRY_MS = [500, 1_000, 2_000, 4_000, 8_000, 15_000, 30_000]

/** ISS-058: how many rows one loadOlder() page asks for. */
const OLDER_PAGE_LIMIT = 200

/**
 * ccweb-parity-004 — the client half of the server's retry contract.
 *
 * The server has been saying "re-send this later, in about N ms" for as long
 * as this client has existed: `RpcError::toArray()` stamps `retryable` on every
 * refusal whose code is Busy or RateLimited (`ErrorCode::isRetryable()`),
 * `Dispatcher::onMessage` attaches `retryAfterMs: 1000` to its two rate gates,
 * `TurnMethods::admitOn` attaches it to the past-the-turn-cap refusal, and
 * `Schema/Definitions.php` declares both on the wire. Nothing on the web read
 * either field outside a protocol spec, so a prompt refused while the server
 * drained its turn budget painted the same red line as a prompt refused for
 * being malformed — a transient, server-advised condition dressed up as a
 * permanent one, with the instruction thrown away and the human re-typing the
 * prompt by guesswork. Decision row `D:ccweb-parity:D-1` ruled that the
 * contract is CONSUMED rather than shrunk, and this is the consumer.
 */

/**
 * The wait for a retryable refusal that named none. Every server seam that
 * publishes a delay today publishes 1000 ms, so this is the server's own
 * number rather than an invented one — it stands in only when a refusal (or an
 * older server) leaves `retryAfterMs` out.
 */
export const BUSY_RETRY_DEFAULT_MS = 1_000

/**
 * The longest automatic wait a prompt is held for. `retryAfterMs` is the
 * server's instruction, but a tab parked on a ten-minute delay looks frozen
 * with a draft it never sent; past this ceiling the refusal is surfaced as
 * manual instead, which is the honest sentence about what the tab is doing.
 */
export const BUSY_RETRY_MAX_MS = 5_000

/** What a retryable refusal means for one call: what to paint, and whether the client may re-send. */
export interface BusyRetryPlan {
  /** Send this call again without asking the human? */
  resend: boolean
  /** How long to sit through before that re-send; null when there is none. */
  waitMs: number | null
  /** The pane copy painted for the refusal. */
  copy: string
}

/**
 * Whether one method's refusal may be re-sent automatically — the protocol's
 * own roster answers, never a hand-copied list. Only a member of
 * `IDEMPOTENT_METHODS` carries an `idempotencyKey` (the wire layer stamps it,
 * `client.ts`), and only a keyed call is safe to make twice: the server answers
 * a repeat key with the original result, and a refusal never enters that cache
 * ("only a success is remembered … a refusal leaves the key free for the
 * sender's retry", `Dispatcher::call`). A non-keyed method carries no such
 * guarantee, so its re-send stays a human action.
 */
export function resendsOnBusy(method: string): boolean {
  return (IDEMPOTENT_METHODS as readonly string[]).includes(method)
}

/**
 * The contract's verdict for one refused call, or null when the failure is not
 * a retryable refusal at all and the caller's error path stands unchanged.
 * Pure — the pane's copy and the wait both come out of it, so the shapes the
 * contract has are pinable without a socket.
 */
export function busyRetry(method: string, failure: ProtocolError): BusyRetryPlan | null {
  // `retryable` is the machine-readable flag and the only one the server
  // auto-injects, for exactly Busy (-32010) and RateLimited (-32011). Branch on
  // it, never on the message (SERVER.md "Errors").
  if (!failure.retryable) return null
  const waitMs = failure.retryAfterMs ?? BUSY_RETRY_DEFAULT_MS
  // Manual for anything the roster does not key, and for a wait no one should
  // be made to sit through: both mean "send it again", and the client never
  // sends it again on its own.
  if (!resendsOnBusy(method) || waitMs > BUSY_RETRY_MAX_MS) {
    return { resend: false, waitMs: null, copy: t('web.views.session.busy_manual') }
  }
  return {
    resend: true,
    waitMs,
    copy: failure.retryAfterMs === null
      ? t('web.views.session.busy_retry')
      : t('web.views.session.busy_resend', { ms: waitMs }),
  }
}

/** The store-internal alarm for one deferred re-send (ambient, like RELEASE_GRACE_MS above). */
function sleep(ms: number): Promise<void> {
  return new Promise((wake) => {
    setTimeout(wake, ms)
  })
}

function setup(sessionId: string) {
  const connection = useConnectionStore()
  const state = reactive(createState(sessionId))
  const phase = ref<Phase>('idle')
  const error = ref<string | null>(null)
  /** G4-C contract: the server dropped this session's ephemeral feed; live
   *  again once the fresh subscription's snapshot has replaced the store. */
  const stale = ref(false)
  const commands = ref<CommandInfo[]>([])
  /** n59: the command list is empty because the fetch failed, not because the
   *  session has no commands — the palette renders this instead of silence.
   *  Same spine as `error`/`olderError`: the server's own message, verbatim. */
  const commandsError = ref<string | null>(null)
  /** ISS-058: paging state — busy flag, last page refusal, and the row offset
   *  that keeps fallback keys unique across pages. */
  const loadingOlder = ref(false)
  const olderError = ref<string | null>(null)
  /**
   * ccweb-parity-014: the web copy of a `permission_mode_refused` refusal —
   * the server (SessionMethods::admittedMode) rejects a mode its launch
   * config does not admit (the --allow-bypass gate). The kind existed
   * server-side only; the select now re-pins to the previous mode and this
   * notice says why. null = no refusal standing.
   */
  const modeNotice = ref<string | null>(null)
  /**
   * ccweb-parity-004: the deferred-retry sentence for a Busy / RateLimited
   * refusal on the send path — what the pane paints while the client waits out
   * the server's `retryAfterMs` and sends the prompt once more, or (for a
   * refusal it may not re-send) the instruction to send it again by hand.
   * null = no refusal standing. It never enters the transcript: a refused
   * prompt was never admitted, so there is nothing there to record.
   */
  const sendNotice = ref<string | null>(null)
  /** The session a command sent from this page created; the open view goes there and clears it. */
  const createdSession = ref<string | null>(null)
  /** A `/handoff` sent from this page is still writing its summary. */
  let awaitsHandoff = false
  /** How often the server said the transcript was rewritten, and the snapshot being fetched for the last one. */
  let rewrites = 0
  let rewriteFetch: Promise<void> | null = null
  let olderOrdinal = 0
  /** G4-C contract: the drop the pending fresh resubscribe must report — the
   *  notice is re-appended after a snapshot replaces the transcript.
   *  m38: a ref so the pane's staleNotice computed tracks the window. */
  const overflow = ref<{ key: string; dropped: number; hostLost: boolean } | null>(null)
  let overflowCount = 0
  let cursor = new SeqCursor<EventEnvelope>(0)
  let early: EventEnvelope[] = []
  let unfollow: (() => void) | null = null
  let releaseTimer: ReturnType<typeof setTimeout> | null = null
  let holders = 0
  /** What became of the messages this page or one before it sent and heard nothing about. */
  const fates = new Map<string, 'arrived' | 'waits' | 'lost' | 'elsewhere' | 'unknown'>()
  /** The last look at them, which the next one waits for; and whether there was one that got an answer. */
  let settlement: Promise<unknown> = Promise.resolve()
  let settled = false
  /** The last subscription was refused because another process has the session. */
  let locked = false

  const busy = computed(() => state.status !== 'idle')
  const contextPct = computed(() =>
    state.contextTokens !== null && state.contextWindow ? Math.min(100, Math.round((state.contextTokens / state.contextWindow) * 100)) : null,
  )
  /** m38: pane-chrome copy for the stale window — the same G4-C audit sentence
   *  as the transcript drop row, painted while the feed is declared dead and
   *  no fresh snapshot has landed. null = window closed. */
  const staleNotice = computed(() =>
    stale.value && overflow.value ? overflowNoticeCopy(overflow.value.dropped, overflow.value.hostLost) : null,
  )

  /** Why nothing can be sent to this session, or null when it can run. */
  const readOnly = computed(() => {
    if (state.readOnly === null) return null
    const root = state.readOnly.root
    return root === undefined ? t('web.views.session.read_only') : t('web.views.session.root_missing', { root })
  })

  function handle(envelope: EventEnvelope): void {
    if (phase.value !== 'live') {
      early.push(envelope)
      return
    }
    if (typeof envelope.seq !== 'number') {
      applyEvent(state, envelope)
      refetchRewritten(envelope)
      return
    }
    const now = Date.now()
    // CW-1: apply the offered run event-by-event in isolation. offer()
    // has ALREADY removed the whole contiguous run from the cursor, so a
    // poison event mid-run must not silently drop its dequeued siblings —
    // re-follow FRESH (a full snapshot is the honest recovery, never a
    // transcript with holes).
    for (const ready of cursor.offer(envelope.seq, envelope, now)) {
      try {
        applyEvent(state, ready)
        sentMessages.hear(sessionId, ready)
        landHandoff(ready)
        refetchRewritten(ready)
      } catch {
        void subscribe(true)
        return
      }
    }
    if (cursor.needsResync(now)) void subscribe()
  }

  function applySubscription(subscription: Subscription): void {
    if ('reset' in subscription) {
      if (subscription.snapshot.ephemeral === true) markIncognito(sessionId)
      applySnapshot(state, subscription.snapshot)
      cursor = new SeqCursor(subscription.throughSeq)
      // G4-C contract: the drop line is audit copy — it stays above the
      // replaced transcript so the user can see what was lost.
      if (overflow.value) noteOverflow(state, overflow.value.dropped, overflow.value.key, overflow.value.hostLost)
      // candy-code-web-011 (WEB-ERR F5 fold): the paging refusal names a walk
      // of the transcript this snapshot just replaced, and the cursor it was
      // keyed to is re-derived from the snapshot above — the notice is stale
      // the moment the RESET lands, and SessionView would keep painting it
      // until the next page attempt cleared it. Same discipline as the
      // turn-scoped fields nulled in applySnapshot.
      olderError.value = null
    }
    // A replay ({fromSeq, throughSeq}) follows as events; the cursor drops
    // whatever of it this client already holds.
    overflow.value = null
    applyPendingAsks(state, subscription.pendingAsks)
    stale.value = false
    phase.value = 'live'
    const held = early
    early = []
    for (const envelope of held) handle(envelope)
  }

  /** Follow the session: a snapshot the first time (or when $fresh), a replay from the cursor after. */
  async function subscribe(fresh = false, force = false): Promise<void> {
    // CW-7: one request in flight per store, period. Retry paths, a resumed
    // error, a retain during load and the resync alarm can all pile calls
    // onto the same unfollowed session; each duplicate answer re-applies a
    // snapshot and re-announces the client tools.
    // The overflow resubscribe is the one caller that forces its way past:
    // the server just declared the in-flight subscription dead (ISS-052), so
    // the pending answer is a corpse, not a duplicate — suppressing the fresh
    // request would leave the pane stale forever (CW-7 dedup vs a dead
    // subscription, resolved by weld census in favour of the resync).
    if (phase.value === 'subscribing' && !force) return
    unfollow ??= connection.follow(sessionId, {
      cursor: () => (phase.value === 'live' && state.readOnly === null ? cursor.value : null),
      event: handle,
      resumed: (result, restarted) => {
        if (restarted) {
          // A replay ends where the old process did: with a turn that runs for ever.
          void afterLoss()
        } else if (result !== undefined && !('error' in result)) {
          applySubscription(result)
        } else {
          void subscribe()
        }
      },
      // ISS-052 + G4-C client contract: the server dropped this session's
      // feed for us (queue overflow, dead host). A replay from the cursor
      // cannot heal dropped EPHEMERALS — torn live parts would stay torn —
      // so the way back is a NEW subscription: fresh=true asks without
      // afterSeq, the server answers reset:true with a full snapshot, and
      // applySubscription replaces the transcript. Mid-subscribe counts too:
      // the in-flight answer's subscription is already dead server-side.
      resubscribe: (dropped: number, hostLost: boolean) => {
        if (phase.value === 'idle') return
        // m38: record the drop before opening the window — the pane row reads
        // `overflow` through staleNotice, so there is never a beat where the
        // feed is declared stale with nothing to say about it.
        overflowCount += 1
        overflow.value = { key: `overflow:${overflowCount}`, dropped, hostLost }
        stale.value = true
        noteOverflow(state, dropped, overflow.value.key, hostLost)
        void (hostLost ? afterLoss() : subscribe(true, true))
      },
    })
    phase.value = 'subscribing'
    error.value = null
    // One that could not run is asked for whole: its directory may be back.
    const afterSeq = !fresh && state.readOnly === null && cursor.value > 0 ? cursor.value : undefined
    try {
      // ccweb-parity-001: both frame forms carry the ISS-058 page cap, so a
      // reset snapshot (the no-cursor form, and any replay the log cannot
      // serve that the server answers reset:true) can never outgrow the
      // server frame and come back too_large.
      locked = false
      const subscription = await connection.request('session.subscribe', { ...(afterSeq === undefined ? { sessionId } : { sessionId, afterSeq }), snapshotLimit: SNAPSHOT_PAGE_LIMIT })
      applySubscription(subscription)
      if (subscription.root !== undefined) useSessionsStore().answeredBy(sessionId, subscription.root)
      // Nothing runs a session whose directory is gone: no command, no tool.
      if (state.readOnly !== null) return
      void loadCommands()
      if (!settled) void settle()
      // C-TOOL-6.i: every fresh subscription re-announces this tab's
      // client-hosted tools — the registration id the answers must carry only
      // lives as long as the socket, so a replay or a resume needs a new one.
      void useClientToolsStore().attach(sessionId)
    } catch (failure) {
      phase.value = 'idle'
      locked = failure instanceof ProtocolError && failure.kind === 'session_locked'
      error.value = describe(failure)
    }
  }

  /** Keep following while at least one view holds the session. */
  function retain(): void {
    holders++
    if (releaseTimer !== null) {
      clearTimeout(releaseTimer)
      releaseTimer = null
    }
    if (phase.value === 'idle' && connection.connected) void subscribe()
  }

  // B-75 (n48): the store owns its own wake-up. A retain while disconnected
  // used to bump holders and rely on each mounted view's connection watch
  // (SessionView, SessionTile) to subscribe when the link came back —
  // call-site discipline, not store authority. The same rule now lives here,
  // guarded by holders so a released store never reconnects behind its grace
  // timer. Watching `connected` (not phase) keeps a failed subscribe from
  // retry-looping: the catch path lands on phase 'idle' with connected
  // unchanged. No immediate run — a retain while already connected goes
  // through retain()'s own leg above.
  watch(
    () => connection.connected,
    (connected) => {
      if (connected && phase.value === 'idle' && holders > 0) void subscribe()
    },
  )

  function release(): void {
    holders = Math.max(0, holders - 1)
    if (holders > 0) return
    releaseTimer = setTimeout(() => {
      releaseTimer = null
      if (holders !== 0) return
      void unsubscribe()
      // ISS-112: nobody is looking and no tab holds the session — the store
      // was a full transcript cache per visited session, growing forever in
      // a long-lived tab. Unsubscribe was already released at the socket;
      // release the memory too. A later visit re-follows from the cursor the
      // server still keeps (overflow/resubscribe, ISS-052, is the precedent
      // that a fresh subscribe is cheap).
      if (!useLayoutStore().tabs.includes(sessionId)) disposeSessionStore(sessionId)
    }, RELEASE_GRACE_MS)
  }

  async function unsubscribe(): Promise<void> {
    unfollow?.()
    unfollow = null
    // CW-DBA-13: the registration the subscribe attached belongs to this
    // follow — dropping the follow must drop it too, or a stale id sits in
    // the registrations map (and a re-attach of the same session is skipped
    // by the already-registered law while the server forgot it long ago).
    useClientToolsStore().detach(sessionId)
    phase.value = 'idle'
    early = []
    try {
      await connection.request('session.unsubscribe', { sessionId })
    } catch {
      // the socket may already be gone; nothing to undo
    }
  }

  async function loadCommands(): Promise<void> {
    try {
      const result = await connection.request('command.list', { sessionId })
      commands.value = result.items
      commandsError.value = null
    } catch (failure) {
      // n59: the list degrades to empty (typing must never crash on it) but
      // the failure becomes visible state — an empty palette from a dead RPC
      // is no longer indistinguishable from a session with no commands.
      commands.value = []
      commandsError.value = describe(failure)
    }
  }

  /**
   * ccweb-parity-004: one write request under the server's retry contract.
   *
   * A retryable refusal paints the deferred-retry copy and — when the method is
   * one the protocol keys for idempotent replay — re-sends the SAME call
   * exactly once after the delay the server asked for. Exactly once, because a
   * second refusal is the server saying the condition was not transient after
   * all, and that answer belongs to the caller's error line rather than to a
   * loop. A non-keyed method is never re-sent here; the copy says so.
   *
   * The key is minted per call, not per attempt, and the wire layer honours a
   * caller-supplied one (`client.ts` stamps only when the field is absent): the
   * re-send carries the same key, so if the first attempt was admitted and only
   * its answer was lost, the server replays that answer instead of starting a
   * second turn.
   *
   * The caller hands in its own `send` rather than this helper dialing
   * `connection.request(method, …)` itself, so the literal call site stays
   * greppable — the dormant-method roster (`dormantRoster.spec.ts`) counts a
   * method as browser-called only where the wire id appears in the shipped
   * source, and a variable method name would silently demote `session.send`
   * to dormant.
   */
  async function withBusyRetry<M extends MethodName>(
    method: M,
    params: MethodParams<M>,
    send: (body: MethodParams<M>) => Promise<MethodResult<M>>,
  ): Promise<MethodResult<M>> {
    const body: MethodParams<M> = resendsOnBusy(method)
      ? { idempotencyKey: randomKey(), ...(params as Record<string, unknown>) } as MethodParams<M>
      : params
    const run = (): Promise<MethodResult<M>> => send(body)
    try {
      return await run()
    } catch (failure) {
      const plan = failure instanceof ProtocolError ? busyRetry(method, failure) : null
      if (plan === null) throw failure
      sendNotice.value = plan.copy
      if (!plan.resend) throw failure
      await sleep(plan.waitMs ?? 0)
      try {
        return await run()
      } finally {
        // The sentence is only true while the re-send is pending. Once it has
        // run — admitted or refused again — it must stop promising it, and the
        // second answer is the caller's to paint.
        sendNotice.value = null
      }
    }
  }

  /**
   * Send what the composer holds. A `/name` that is a built-in running on
   * the server goes through `command.exec`; one that only the terminal UI
   * runs is refused here with the reason; a command file and plain prose
   * are a prompt (`session.send`), exactly as typing them in the TUI. $box is
   * what the session's message box holds, when it is sent from there.
   */
  async function send(text: string, delivery: Delivery = 'queue', images: PastedImage[] = [], documents: PastedDocument[] = [], box: string | null = null): Promise<MethodResult<'session.send'> | MethodResult<'command.exec'>> {
    // A fresh prompt retires the last refusal's sentence: whatever it said
    // about a call already made is no longer what this pane is doing.
    sendNotice.value = null
    const slash = /^\/([A-Za-z0-9_:.-]+)(?:\s+([\s\S]*))?$/.exec(text.trim())
    if (slash) {
      const name = slash[1] ?? ''
      const command = findCommand(commands.value, name)
      if (command && command.source === 'builtin') {
        if (images.length > 0) {
          // WEB-5b, mirroring the server: a built-in's body carries no
          // attachments, so pastes ride prose only.
          throw new ProtocolError(-32602, 'images ride a prose prompt; a /command or !bang takes none', 'images_with_command')
        }
        if (documents.length > 0) {
          // C-WEB-4.e, same law one kind over: the refusal mirrors the
          // server's `documents_with_command`, checked after the image leg.
          throw new ProtocolError(-32602, 'documents ride a prose prompt; a /command or !bang takes none', 'documents_with_command')
        }
        const args = (slash[2] ?? '').trim()
        // The bare command the page answers itself. With arguments the server
        // has the first word: it runs `/model <name>`, and hands back the rest.
        // Not of a command it has no part in, which a viewer may not even send
        // it (`/copy 2`), or whose name it does not know typed (`/docs hooks`).
        const pageOnly = command.runsIn === 'client' && command.action !== undefined
          && (command.slash === false || (command.scope === 'read' && connection.hello !== null && !connection.scopes.includes('write')))
        if (pageOnly || (args === '' && (command.action ?? command.instead) !== undefined)) return onThePage(command, args)
        const seen = rewrites
        const settleHandoff = expectHandoff(name, args)
        let result: MethodResult<'command.exec'>
        try {
          result = await withBusyRetry('command.exec', args === '' ? { sessionId, name } : { sessionId, name, args }, (body) => connection.request('command.exec', body))
        } catch (failure) {
          settleHandoff(false)
          if (!(failure instanceof ProtocolError)) throw failure
          if (failure.kind === 'ui_only') return onThePage(failure.data as Pick<CommandInfo, 'action' | 'instead'>, args)
          // `/exit now` is a message, by the server's rule and not by one kept here.
          if (failure.kind === 'not_a_command') return prompt(text, delivery, images, documents, box)
          throw failure
        }
        settleHandoff('admitted' in result || result.effects.includes('async'))
        // One sent mid-turn whose policy is to wait (`/compact`, `/model`)
        // answers `admitted: "queued"` with no effects: its `turn.queued` event
        // puts it in the queue strip, and it runs when the turn settles.
        await showRewritten(result, seen)
        if ('effectData' in result && typeof result.effectData?.sessionId === 'string') createdSession.value = result.effectData.sessionId
        return result
      }
    }
    return prompt(text, delivery, images, documents, box)
  }

  /** A command this page does itself, or the sentence that says what to do instead. */
  async function onThePage(command: Pick<CommandInfo, 'action' | 'instead'>, args: string): Promise<MethodResult<'command.exec'>> {
    if (command.action === undefined) throw new ProtocolError(-32030, command.instead ?? t('web.actions.not_here'), 'ui_only')
    sendNotice.value = await runClientAction(command.action, { args, sessionId })
    return { rows: [], effects: [] }
  }

  /** Send a message. One whose answer got lost is looked up, never sent a second time. */
  async function prompt(text: string, delivery: Delivery, images: PastedImage[], documents: PastedDocument[], box: string | null): Promise<MethodResult<'session.send'>> {
    const doubtful = sentMessages.left(sessionId).filter((message) =>
      message.taken === undefined && (goesOn(text, message.text) || goesOn(text, message.box?.trim() ?? '')))
    const files = [...images, ...documents]
    if (doubtful.length > 0) {
      const went = new Map(doubtful.map(({ key }) => [key, sentMessages.filesOf(key)]))
      const arrived = await arrivedBefore(doubtful)
      if (arrived !== null) {
        if (files.every((file) => went.get(arrived.key)?.includes(file))) return { admitted: 'pending' }
        throw new ProtocolError(0, t('web.chrome.connection.files_stay'), 'files_not_sent')
      }
    }
    const key = randomKey()
    if (!sentMessages.begin({ key, sessionId, text, box }, files) && !saidNotKept) {
      saidNotKept = true
      say(t('web.chrome.connection.not_kept'))
    }
    try {
      const result = await withBusyRetry('session.send', {
        ...(busy.value ? { sessionId, text, delivery } : { sessionId, text }),
        ...(images.length > 0 ? { images } : {}),
        ...(documents.length > 0 ? { documents } : {}),
        idempotencyKey: key,
      }, (body) => connection.request('session.send', body))
      sentMessages.admitted(key, result)
      return result
    } catch (failure) {
      if (!leavesOpen(failure)) {
        sentMessages.drop(key)
        throw failure
      }
      sentMessages.asking(key)
      const found = await lookUp([key])
      if (found === null) throw failure.kind === 'outcome_unknown' ? outcomeUnknown('session.send') : failure
      if (found === 'cannot say') {
        lost(key, text, box)
        throw failure.kind === 'outcome_unknown' ? unknown({ text, box }) : failure
      }
      if (found.held.includes(key)) {
        sentMessages.taken(key, queuedAs(text))
      } else {
        if (found.stored.includes(key)) {
          sentMessages.drop(key)
        } else {
          lost(key, text, box)
          throw failure.kind === 'outcome_unknown' ? new ProtocolError(0, t('web.chrome.connection.not_received'), 'not_received') : failure
        }
      }
      if (found.interrupted) say(t('web.chrome.connection.cut'))
      return { admitted: 'pending' }
    } finally {
      sentMessages.released(key)
    }
  }

  /**
   * The one of $again the server has: sent before with the text that is about
   * to go out now, and never answered for.
   */
  async function arrivedBefore(again: SentMessage[]): Promise<SentMessage | null> {
    const [first] = again
    if (first !== undefined) {
      const said = await settle()
      if (!said || again.some(({ key }) => fates.get(key) === 'unknown')) {
        sendNotice.value = null
        // While the server fails to look it up, Enter only asks again.
        throw said ? unknown(first) : outcomeUnknown('session.send')
      }
    }
    if (again.some(({ key }) => fates.get(key) === 'elsewhere')) {
      throw new ProtocolError(0, t('web.chrome.connection.elsewhere'), 'under_way_elsewhere')
    }
    const arrived = again.find(({ key }) => ['arrived', 'waits'].includes(fates.get(key) ?? ''))
    if (arrived === undefined) {
      sendNotice.value = null
      return null
    }
    sayArrived(arrived)
    return arrived
  }

  /** $message is with the server already: in the conversation, or behind the turn that runs. */
  function sayArrived(message: SentMessage): void {
    const text = oneLine(message.text, 60)
    say(fates.get(message.key) === 'waits' ? t('web.chrome.connection.waits', { text }) : t('web.chrome.connection.arrived', { text }))
  }

  /** The id the queue has $text under, when it is in there. */
  function queuedAs(text: string): string | undefined {
    return state.queue.find((entry) => entry.text === text)?.queueId
  }

  /**
   * Which of the messages sent under $keys the server has; null when it could
   * not be asked, and 'cannot say' when it is too old to know the question.
   */
  async function lookUp(keys: string[]): Promise<MethodResult<'session.received'> | 'cannot say' | null> {
    if (!connection.connected) sendNotice.value = t('web.chrome.connection.asking')
    try {
      while (await connection.whenConnected()) {
        try {
          return await connection.request('session.received', { sessionId, keys })
        } catch (failure) {
          if (!(failure instanceof ProtocolError)) return null
          if (failure.kind === 'method_not_found') return 'cannot say'
          if (failure.kind !== 'disconnected') return null
        }
      }
      return null
    } finally {
      if (sendNotice.value === t('web.chrome.connection.asking')) sendNotice.value = null
    }
  }

  /**
   * The process that ran this session is gone, and with it the turn that was
   * under way and the messages that waited: show the session as it is now, say
   * what was cut off, and put back into the box what nobody will answer.
   */
  async function afterLoss(): Promise<void> {
    const worked = busy.value
    settled = true
    await subscribe(true, true)
    for (const wait of LOCKED_RETRY_MS) {
      if (!locked) break
      await sleep(wait)
      if (phase.value === 'idle' && connection.connected && holders > 0) await subscribe(true)
    }
    await settle(worked)
  }

  /**
   * Ask the server for the messages of this session that went out and were not
   * answered for, from this page or from one that was closed or loaded anew.
   * What it has leaves the message box, what it never got is in there and
   * said to be; nothing is sent. $worked: a turn was under way when the process
   * went away. False when the server did not say.
   */
  function settle(worked = false): Promise<boolean> {
    const run = settlement.then(() => settleLeft(worked))
    settlement = run.catch(() => undefined)
    return run
  }

  async function settleLeft(worked: boolean): Promise<boolean> {
    const left = sentMessages.left(sessionId)
    const elsewhere = await sentMessages.underWayElsewhere(left)
    for (const key of elsewhere) fates.set(key, 'elsewhere')
    const mine = left.filter(({ key }) => !elsewhere.has(key)).slice(0, 64)
    if (mine.length === 0 && !worked) return settled = true
    const found = await lookUp(mine.map(({ key }) => key))
    // Another tab may have settled one meanwhile, or somebody else signed in.
    const open = mine.filter(({ key }) => sentMessages.stands(key))
    if (found === null) {
      settled = false
      if (open.length > 0) say(outcomeUnknown('session.send').message)
      return false
    }
    settled = true
    if (found === 'cannot say') {
      for (const message of open) leaveOpen(message)
      return true
    }
    if (found.interrupted && (worked || found.stored.length > 0)) say(t('web.chrome.connection.cut'))
    const never: SentMessage[] = []
    for (const message of open) {
      const held = found.held.includes(message.key)
      if (held || found.stored.includes(message.key)) {
        fates.set(message.key, held ? 'waits' : 'arrived')
        if (message.taken === undefined) takeOut(message)
        if (!held) sentMessages.drop(message.key)
        else if (message.taken === undefined) sentMessages.taken(message.key, queuedAs(message.text))
      } else if (sentMessages.answerable(message)) {
        fates.set(message.key, 'lost')
        putBack(message)
        never.push(message)
        sentMessages.drop(message.key)
      } else {
        leaveOpen(message)
      }
    }
    if (never.some(({ taken }) => taken === undefined)) say(t('web.chrome.connection.not_received'))
    const waited = never.filter(({ taken }) => taken !== undefined)
    if (waited.length > 0) say(t('web.chrome.connection.queue_lost', { n: waited.length }))
    if (never.some(({ files }) => files)) say(t('web.chrome.connection.files_lost'))
    return true
  }

  /** Nobody will ever say what became of $message: it is said once, and its text can be sent again by hand. */
  function leaveOpen(message: SentMessage): void {
    fates.set(message.key, 'unknown')
    if (message.taken === undefined) putBack(message)
    sentMessages.drop(message.key)
    say(unknownText(message))
  }

  /**
   * What stands on the page of a message this server can never tell about; one
   * that was only not told yet is asked about again by Enter. Its text is in
   * a box as a rule, and Enter is how it goes out again; it is not where
   * something else was typed instead while the server could not be asked.
   */
  function unknownText({ text, box }: Pick<SentMessage, 'text' | 'box'>): string {
    const boxes = [useLayoutStore().draft(sessionId), useDraftsStore().texts[`tile:${sessionId}`] ?? '']
    const typed = [text, box ?? ''].map((one) => one.trim()).filter(Boolean)
    const there = boxes.some((now) => typed.some((one) => goesOn(now, one) || `\n${now}\n`.includes(`\n${one}\n`)))
    return there ? t('web.chrome.connection.unknown_message') : outcomeUnknown('session.send').message
  }

  function unknown(message: Pick<SentMessage, 'text' | 'box'>): ProtocolError {
    return new ProtocolError(0, unknownText(message), 'outcome_unknown', { method: 'session.send' })
  }

  /** What this page sent under $key from the box is not done, or nobody knows: it is in there again if it was changed meanwhile. */
  function lost(key: string, text: string, box: string | null): void {
    // Settled when another account signed in meanwhile, whose box this is now.
    const stands = sentMessages.stands(key)
    sentMessages.drop(key)
    if (stands && box !== null && !useLayoutStore().draft(sessionId).startsWith(box)) putBack({ text, box })
  }

  /** $message arrived: leave in the box only what was typed after it. */
  function takeOut(message: SentMessage): void {
    const layout = useLayoutStore()
    const now = layout.draft(sessionId)
    if (message.box === null || !now.startsWith(message.box)) return
    if (goesOn(now, message.box.trimEnd())) {
      layout.setDraft(sessionId, unsentText(now, message.box))
      layout.persistDrafts()
    } else {
      // Changed since, or typed on without a space: that is not to be told apart.
      sayArrived(message)
    }
  }

  /** $message never arrived: it stands in the box, whole, whatever was typed since. */
  function putBack(message: Pick<SentMessage, 'text' | 'box' | 'taken'>): void {
    const layout = useLayoutStore()
    const now = layout.draft(sessionId)
    const there = message.taken === undefined && message.box !== null && now.startsWith(message.box)
    if (there && message.box?.trim() === message.text) return
    layout.setDraft(sessionId, there
      ? message.text + now.slice(message.box?.length)
      : [now, message.text].filter((text) => text.trim() !== '').join('\n\n'))
    layout.persistDrafts()
  }

  function say(text: string): void {
    if (sendNotice.value?.includes(text) !== true) sendNotice.value = [sendNotice.value, text].filter(Boolean).join(' ')
  }

  /**
   * `/branch` says in its answer which session it created; `/handoff` writes
   * a summary first and says so on the row that reports it, long after. The
   * page that asked moves there, as the terminal does; other pages stay.
   *
   * It is expected from before the command is sent, since its row can come
   * ahead of the answer. The answer settles whether one was started at all.
   */
  function expectHandoff(name: string, args: string): (started: boolean) => void {
    if (name !== 'handoff' || args.startsWith('--remote')) return () => {}
    const before = awaitsHandoff
    awaitsHandoff = true
    return (started) => { if (!started) awaitsHandoff = before }
  }

  function landHandoff(envelope: EventEnvelope): void {
    const created = envelope.type === 'message.created' ? envelope.data?.createdSessionId : undefined
    if (!awaitsHandoff || created === undefined) return
    awaitsHandoff = false
    // Null: it failed, and its row says why.
    if (created === null) return
    // Work started here meanwhile keeps the page here; the row names the session.
    if (!busy.value) createdSession.value = created
  }

  /**
   * A command, sent from here or by another client, replaced rows this page
   * holds. Only a fresh snapshot shows the transcript as it is now.
   */
  function refetchRewritten(envelope: EventEnvelope): void {
    if (envelope.type !== 'transcript.rewritten') return
    rewrites++
    rewriteFetch = subscribe(true)
  }

  /** The answer to a command sent here: fetch what it rewrote, unless its event already did ($seen: the count before it was sent). */
  async function showRewritten(result: MethodResult<'command.exec'>, seen: number): Promise<void> {
    if (rewrites !== seen) await rewriteFetch
    else if (rewritesTranscript(result)) await subscribe(true)
  }

  /**
   * C-TUI-3.b: rewinds the conversation, the files or both to just
   * before the prompt $messageId names. Named rather than counted: the
   * transcript holds user rows no checkpoint was taken for (a `!cmd` result)
   * and may not hold the older ones at all. Goes straight to `command.exec`
   * (not through `send()`) so it does not depend on the command list having
   * loaded, and takes a fresh snapshot when it went through, the way
   * `send()`'s built-in path does.
   */
  async function rewindTo(messageId: string, scope: RewindScope = 'chat'): Promise<MethodResult<'command.exec'>> {
    const seen = rewrites
    const result = await connection.request('command.exec', { sessionId, name: 'rewind', args: `--to ${messageId} --${scope}` })
    await showRewritten(result, seen)
    return result
  }

  /** The prompts this session can be rewound to, newest first. */
  async function checkpoints(): Promise<MethodResult<'checkpoints.list'>['items']> {
    return (await connection.request('checkpoints.list', { sessionId })).items
  }

  /** What restoring the files of that prompt's checkpoint would do to them now. */
  function checkpointChanges(messageId: string): Promise<MethodResult<'checkpoints.changes'>> {
    return connection.request('checkpoints.changes', { sessionId, messageId })
  }

  /**
   * `fs.search` for the composer's @-mention popup (WEB-5b): workspace file
   * names ranked against the partial, jailed server-side to the root of the
   * session's project, which another directory's process may serve.
   */
  async function searchFiles(query: string, limit = 12): Promise<string[]> {
    const answer = await connection.request('fs.search', { sessionId, ...(query === '' ? {} : { query }), limit })
    return answer.matches
  }

  async function cancel(mode: 'hard' | 'soft' = 'hard', clearQueue = false): Promise<MethodResult<'session.cancel'>> {
    const turnId = state.turnId
    const answer = await connection.request('session.cancel', { sessionId, mode, clearQueue })
    // `turn.stopping` says it to every client; an older server says it only here.
    // The turn may have ended, and the next begun, while the answer travelled.
    if (mode === 'soft' && answer.cancelled && turnId !== null && state.turnId === turnId) state.stopping = true
    return answer
  }

  /**
   * Answer a question; an `already_resolved` refusal means another client won, and closes the card.
   * Resolves with the server's persistence verdict (where the always-allow
   * patterns were saved, or why not) so the answering surface can announce
   * it, or how the question was answered before this answer arrived; null
   * when there was nothing to say.
   */
  async function respond(askId: string, reply: 'once' | 'always' | 'reject', options: AnswerOptions = {}): Promise<string | null> {
    try {
      const askToken = state.asks.find((ask) => ask.askId === askId)?.askToken
      const result = await connection.request('permission.respond', { sessionId, askId, reply, ...(reply === 'reject' ? { byUser: true } : {}), ...(askToken !== undefined ? { askToken } : {}), ...options })
      return respondNotice(result)
    } catch (failure) {
      const elsewhere = answeredElsewhere(failure)
      if (elsewhere !== null) {
        state.asks = state.asks.filter((ask) => ask.askId !== askId)
        return elsewhere
      }
      throw failure
    }
  }

  async function dequeue(queueId: string): Promise<void> {
    await connection.request('session.dequeue', { sessionId, queueId })
  }

  /**
   * WEB-1a: re-read the queued prompts from the server (`session.queue`).
   * The snapshot and the live `turn.*` events keep `state.queue` current;
   * this is the manual reconcile when a viewer suspects it drifted.
   */
  async function refreshQueue(): Promise<void> {
    const result = await connection.request('session.queue', { sessionId })
    state.queue = result.items
  }

  async function setMode(permissionMode: PermissionMode): Promise<void> {
    try {
      const result = await connection.request('session.setMode', { sessionId, permissionMode })
      state.permissionMode = result.permissionMode
      modeNotice.value = null
    } catch (failure) {
      // ccweb-parity-014: the launch-time refusal is not a transient error —
      // the mode stays what it was and the chrome says why (the select
      // re-pins in StatusBar). Every other kind keeps falling through to the
      // caller's error banner, exactly as before this branch existed.
      if (failure instanceof ProtocolError && failure.kind === 'permission_mode_refused') {
        modeNotice.value = t('web.chrome.status.mode_refused', { mode: permissionMode })
        return
      }
      throw failure
    }
  }

  /**
   * ISS-058, client paging consumer. Pull the page of transcript rows just
   * older than what this client holds and prepend it. Nothing is ever asked
   * unless a snapshot (or an earlier page) named a cursor, so a server that
   * does not page yet sees byte-identical traffic. `session.get` answers with
   * the snapshot itself (the generated schema types the result fully; CW-2
   * retired the loose request seam and the dead `snapshot`-wrapper unwrap with
   * it); a refusal simply lands in `olderError` (the walk stops — it never
   * retries in a loop). The row-array check stays as the boundary guard
   * against a malformed answer. A page that shifts its boundary (hidden or
   * compacted rows) cannot duplicate a card: rows whose id is already shown
   * are skipped.
   */
  async function loadOlder(): Promise<boolean> {
    if (!state.hasMoreOlder || state.olderCursor === null || loadingOlder.value) return false
    const cursor = state.olderCursor
    loadingOlder.value = true
    olderError.value = null
    try {
      const page = await connection.request('session.get', { sessionId, beforeIndex: cursor, limit: OLDER_PAGE_LIMIT })
      if (!Array.isArray(page?.messages)) throw new ProtocolError(-32603, 'the older page carried no rows', 'bad_page')
      const fetched = applyOlderPage(state, page, olderOrdinal)
      olderOrdinal += page.messages.length
      // Stuck-page law: a page that added nothing and moved the cursor
      // nowhere is the server saying more than its flag means — believe the
      // data and end the walk, or the button would click into a loop.
      if (fetched === 0 && state.olderCursor === cursor) state.hasMoreOlder = false
      return true
    } catch (failure) {
      olderError.value = describe(failure)
      return false
    } finally {
      loadingOlder.value = false
    }
  }

  /** Read a truncated tool output in full (`tool.output`), into its card. */
  async function loadFullOutput(item: ToolItem): Promise<void> {
    let content = ''
    let offset = 0
    let complete = false
    for (let page = 0; page < 64; page++) {
      const chunk = await connection.request('tool.output', { sessionId, toolCallId: item.toolCallId, offset, limit: 1_048_576 })
      content += chunk.content
      offset = chunk.offset + new TextEncoder().encode(chunk.content).length
      if (!chunk.more) {
        complete = true
        break
      }
    }
    const target = state.items.find((candidate) => candidate.key === item.key)
    if (target && target.kind === 'tool') {
      target.content = content
      // CW-DBA-6: the 64-page budget ending without a final page is NOT
      // reaching the end. The card keeps its truncation truth (and its
      // re-load affordance) when the walk ran out of budget.
      target.truncated = !complete
    }
  }

  return {
    sessionId,
    state,
    phase,
    error,
    stale,
    staleNotice,
    readOnly,
    commands,
    commandsError,
    busy,
    contextPct,
    subscribe,
    unsubscribe,
    retain,
    release,
    send,
    rewindTo,
    checkpoints,
    checkpointChanges,
    createdSession,
    searchFiles,
    cancel,
    respond,
    dequeue,
    refreshQueue,
    setMode,
    sendNotice,
    loadOlder,
    loadingOlder,
    olderError,
    modeNotice,
    loadFullOutput,
    loadCommands,
    /** Test seam: feed one event as if the connection routed it. */
    handle,
  }
}

/** Whether $text is $start, or $start with something typed after it. */
function goesOn(text: string, start: string): boolean {
  return start !== '' && text.startsWith(start) && /^(\s|$)/.test(text.slice(start.length))
}

/** The effects that replace rows already on screen. */
const REWRITES = ['clear-transcript', 'restore-checkpoint', 'compact-transcript']

/**
 * Whether a command changed rows the client holds, so that only a fresh
 * snapshot shows the transcript as it is now. Any other command's rows arrive
 * as `message.created`, and a snapshot taken for them would throw away what
 * the running turn has streamed so far.
 */
function rewritesTranscript(result: MethodResult<'command.exec'>): boolean {
  return 'effects' in result && result.effects.some((effect) => REWRITES.includes(effect))
}

/** Whether the command put an earlier conversation back; one that found no checkpoint only says so. */
export function rewound(result: MethodResult<'command.exec'>): boolean {
  return 'effects' in result && result.effects.includes('restore-checkpoint')
}

/** The prompt a rewind took out of the conversation; '' when the command took none. */
export function restoredPrompt(result: MethodResult<'command.exec'> | MethodResult<'session.send'>): string {
  return ('effectData' in result ? result.effectData?.draft : undefined) ?? ''
}

export function describe(failure: unknown): string {
  if (failure instanceof ProtocolError) {
    // The refusals a reload cannot cure and the server cannot word in the
    // reader's language: they say what has to happen first.
    if (failure.kind === 'session_root_missing' && typeof failure.data.root === 'string') {
      return t('web.views.session.root_missing', { root: failure.data.root })
    }
    if (failure.kind === 'too_many_workspaces' && typeof failure.data.limit === 'number') {
      return t('web.views.session.too_many_directories', { n: failure.data.limit })
    }
    return failure.message
  }
  if (failure instanceof Error) return failure.message
  return String(failure)
}

function define(sessionId: string) {
  return defineStore(`session/${sessionId}`, () => setup(sessionId))
}

const definitions = new Map<string, ReturnType<typeof define>>()
const liveStores = new Map<string, SessionStore>()

/** The store of one session (created on first use, one per session id). */
export function useSessionStore(sessionId: string) {
  let definition = definitions.get(sessionId)
  if (definition === undefined) {
    definition = define(sessionId)
    definitions.set(sessionId, definition)
  }
  const store = definition()
  liveStores.set(sessionId, store)
  return store
}

/** Drop a released session entirely: instance, pinia state, and definition. */
function disposeSessionStore(sessionId: string): void {
  const store = liveStores.get(sessionId)
  liveStores.delete(sessionId)
  definitions.delete(sessionId)
  const pinia = getActivePinia()
  if (pinia !== undefined) {
    // CW-5: the public disposal path only. $dispose() stops the store's
    // effect scope and unregisters it from Pinia's live-instance map; the
    // state entry is dropped through state.value, Pinia's own public
    // registry. (The silenced cast into `_s` this replaces was reaching
    // through into private internals to do what $dispose already does.)
    store?.$dispose()
    delete pinia.state.value[`session/${sessionId}`]
  } else {
    store?.$dispose()
  }
}

/** Test seam: how many session stores are alive. */
export function liveSessionStoreCount(): number {
  return liveStores.size
}

export type SessionStore = ReturnType<typeof useSessionStore>
