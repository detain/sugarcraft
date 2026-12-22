import { defineStore } from 'pinia'
import { computed, nextTick, ref, shallowRef, watch } from 'vue'
import { login, logout, SECRET_KEY, storedLoginSecret, ticket, wsUrl } from '../protocol/auth'
import { CandyCodeClient, type ClientOptions, type ClientStatus, type HelloResult } from '../protocol/client'
import type { EventEnvelope, MethodName, MethodParams, MethodResult, Subscription } from '../protocol/generated'
import { t } from '../lib/i18n'
import { useApprovalsStore } from './approvals'
import { useContextSourcesStore } from './contextSources'
import { useLayoutStore } from './layout'
import { useSessionsStore } from './sessions'
import { useSessionTreeStore } from './sessionTree'
import { cacheScope, forgetPrincipalMemory, SCOPE_POINTER } from './storage'

export type { ClientStatus as ConnectionStatus }

/**
 * String keys for each status, for the header chip (F-w1: the words live in
 * the web.* lang packs like every other visible string; the map carries key
 * ids and `t()` renders them, so a locale overlay re-labels the chip).
 */
const LABELS: Record<ClientStatus, string> = {
  idle: 'web.chrome.connection.idle',
  connecting: 'web.chrome.connection.connecting',
  connected: 'web.chrome.connection.connected',
  reconnecting: 'web.chrome.connection.reconnecting',
  'signed-out': 'web.chrome.connection.signed_out',
  stopped: 'web.chrome.connection.stopped',
}

/**
 * What a followed session hands the connection: its cursor for `resume`,
 * its events, what the handshake said about it after a reconnect, and the
 * way back when the server tells this client it fell behind (ISS-052, G4-C
 * client contract): `resubscribe` re-issues the full-snapshot subscription —
 * a replay cannot heal the dropped ephemerals. `dropped` says how many, and
 * `hostLost` that the reason was the workspace host dying, not this tab
 * lagging (ccweb-parity-009): the recovery is the same, the copy is not.
 */
export interface SessionFollower {
  cursor(): number | null
  event(envelope: EventEnvelope): void
  /** $restarted: another process answers than before the connection broke, and nothing that was only running or waiting is there any more. */
  resumed(result: Subscription | { error: string } | undefined, restarted?: boolean): void
  resubscribe(dropped: number, hostLost: boolean): void
}

type Scheduler = (flush: () => void) => void

function defaultScheduler(flush: () => void): void {
  // A hidden tab gets no animation frames; approvals must still land there.
  if (typeof requestAnimationFrame === 'function' && !(typeof document !== 'undefined' && document.hidden)) {
    requestAnimationFrame(() => flush())
  } else {
    setTimeout(flush, 16)
  }
}

function instanceId(): string {
  const bytes = new Uint8Array(4)
  globalThis.crypto.getRandomValues(bytes)
  return 'tab-' + Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}

/**
 * The one WebSocket this tab holds, and everything about it the UI shows:
 * status, the server's handshake, round-trip time, the next retry. Events are
 * queued as they arrive and applied once per animation frame (Appendix O
 * §7.5), to the session that follows them and to every global listener (the
 * sessions index, the approvals).
 */
export const useConnectionStore = defineStore('connection', () => {
  const status = ref<ClientStatus>('idle')
  const hello = shallowRef<HelloResult | null>(null)
  const rttMs = ref<number | null>(null)
  const retryAt = ref<number | null>(null)
  const lastError = ref<string | null>(null)
  const serverChanged = ref(false)
  /**
   * The reconnect ladder ran out (ISS-052): the banner names the server gone
   * and offers the retry, instead of "reconnecting…" counting down forever.
   */
  const exhausted = ref(false)
  /**
   * The last `server.shutdown` seen (ISS-052): the banner names the reason
   * and the grace the server asked for; a fresh handshake clears it.
   */
  const shutdown = shallowRef<{ reason: string; graceSeconds: number } | null>(null)
  /**
   * The server let this page in and no longer does (the sign-in lapsed, or was
   * lost with the server's state), and nobody signed out: the page stays as it
   * is, out of sight, and asks to sign in again on the spot. What was typed is
   * still there for the same operator; for anybody else it is dropped.
   */
  const signInAgain = ref(false)
  /** Rises whenever another operator takes this page over: what is mounted for the last one must go. */
  const takeovers = ref(0)
  /** Whom the server last let this page in as; null before that and after a sign-out. */
  let account: string | null = null
  /** The browser's cache scope while this page was connected: gone once another tab signs out. */
  let scope: string | null = null
  /** The login secret the server last let this page in with. */
  let secret: string | null = null
  /** Rises whenever the server lets this page in with another sign-in than before: the former one's push row is gone. */
  const signIns = ref(0)
  /** The process that answered last (`server.boot`). */
  let boot: string | null = null
  const statusLabel = computed(() => t(LABELS[status.value]))
  const connected = computed(() => status.value === 'connected')
  const scopes = computed(() => hello.value?.principal.scopes ?? [])
  /**
   * What the composer offers first for a prompt sent while a turn runs: the
   * server's `queueMode` setting, as the terminal's Enter reads it — `steer`
   * unless the server says otherwise (decision D6).
   */
  const defaultDelivery = computed<NonNullable<MethodParams<'session.send'>['delivery']>>(() => hello.value?.defaults?.delivery ?? 'steer')

  /**
   * The server's media readiness, read once from the handshake (W6.7): the
   * flags answer "may this launch offer generation" WITHOUT the browser ever
   * dialing the SD server. `null` means the server predates the field — say
   * nothing, offer nothing (hide affordances, never guess). `baseUrlHostOnly`
   * is a sha256 prefix, never a hostname (plan :839).
   */
  const capabilitiesMedia = computed(() => hello.value?.features?.media ?? null)
  const canGenerateImage = computed(() => capabilitiesMedia.value?.image === true)
  const canGenerateVideo = computed(() => capabilitiesMedia.value?.video === true)
  /**
   * C-TUI-6.n: the server's own voice endpoint is configured. The flag is
   * OPTIONAL on the wire, so absence says false — an old server simply does
   * not offer dictation through itself, and the mic falls back by engine
   * choice, never by guessing.
   */
  const canTranscribe = computed(() => capabilitiesMedia.value?.transcribe === true)

  let client: CandyCodeClient | null = null
  let overrides: Partial<ClientOptions> = {}
  let scheduler: Scheduler = defaultScheduler
  let queued: EventEnvelope[] = []
  let flushPending = false
  const followers = new Map<string, SessionFollower>()
  const listeners = new Set<(envelope: EventEnvelope) => void>()
  const helloListeners = new Set<(hello: HelloResult) => void>()

  function letIn(next: string | null): void {
    if (account !== null && next !== account) {
      forgetPrincipalMemory()
      resetPrincipalStores()
      takeovers.value++
    }
    account = next
    const now = storedLoginSecret()
    if (now !== secret) {
      secret = now
      signIns.value++
    }
  }

  /** The server's answer to a page it had let in: signed out here means signed out in the other tab, or a lapse. */
  function lapsed(): void {
    if (scope !== null && cacheScope() === null) return forget()
    // Another tab has signed in again, which ends the sign-in this one came with.
    const now = storedLoginSecret()
    if (now !== null && now !== secret) queueMicrotask(() => ensureClient().start())
    else signInAgain.value = true
  }

  /** Forget everything of the operator who was here, without asking the server anything. */
  function forget(): void {
    account = null
    scope = null
    signInAgain.value = false
    forgetPrincipalMemory()
    resetPrincipalStores()
    takeovers.value++
  }

  // Another tab of this browser signed in again (its login secret serves this
  // page too), or signed out for all of them.
  if (typeof window !== 'undefined') {
    window.addEventListener('storage', (event) => {
      if (!signInAgain.value) return
      if (event.key === SECRET_KEY && event.newValue !== null) ensureClient().start()
      else if ((event.key === SCOPE_POINTER || event.key === null) && scope !== null && cacheScope() === null) forget()
    })
  }

  function sync(source: CandyCodeClient): void {
    if (source.status === 'signed-out' && status.value !== 'signed-out' && hello.value !== null && account !== null) lapsed()
    status.value = source.status
    rttMs.value = source.rttMs
    retryAt.value = source.retryAt
    lastError.value = source.lastError
    serverChanged.value = source.serverChanged
    exhausted.value = source.exhausted
    if (source.hello !== hello.value) hello.value = source.hello
  }

  function flush(): void {
    flushPending = false
    const batch = queued
    queued = []
    for (const envelope of batch) {
      // CW-1: each consumer is isolated. A throwing reducer apply, deaf
      // follower, or exploding store listener must silence THAT consumer
      // only — the batch was already spliced off the queue, so an
      // un-caught throw here meant every later envelope in it vanished
      // silently and permanently.
      try {
        handleServerEvent(envelope)
      } catch {
        // one consumer's crash is not the spine's
      }
      if (envelope.sessionId !== null) {
        const target = followers.get(envelope.sessionId)
        if (target !== undefined) {
          try {
            target.event(envelope)
          } catch {
            // ditto
          }
        }
      }
      for (const listener of listeners) {
        try {
          listener(envelope)
        } catch {
          // ditto — later listeners and later envelopes still get this
        }
      }
    }
  }

  /**
   * The server-scope events that ride no session's own feed (ISS-052). An
   * overflow means this client fell behind for one session (`data.sessionId`
   * — the feed buffer and the dead workspace host name it; the per-socket
   * queue drop does not and so costs every followed session a resync):
   * re-subscribe fresh for the named sessions before the silence reads as a
   * dead pane. A shutdown is named and counted for the banner. A
   * `session.updated` is the host's summary announcement — a permission-mode
   * flip made elsewhere (the TUI, another client) — and its envelope carries
   * a null `sessionId` with the id INSIDE the summary, so flush()'s generic
   * follower gate can never route it: forward it here by `data.id` or an
   * open pane's mode chip freezes at its last-known mode (ccweb-parity-003).
   */
  function handleServerEvent(envelope: EventEnvelope): void {
    switch (envelope.type) {
      case 'server.overflow': {
        const sessionId = envelope.data.sessionId
        const dropped = typeof envelope.data.dropped === 'number' ? envelope.data.dropped : 0
        // The action is the only thing that separates a tab that fell behind
        // from a host that died; an unknown action (a later server within the
        // major) reads as the older, counted arm rather than inventing copy.
        const hostLost = envelope.data.action === 'host-lost'
        if (typeof sessionId === 'string') followers.get(sessionId)?.resubscribe(dropped, hostLost)
        else for (const follower of followers.values()) follower.resubscribe(dropped, hostLost)
        return
      }
      case 'server.shutdown': {
        const reason = typeof envelope.data.reason === 'string' ? envelope.data.reason : ''
        const graceSeconds = typeof envelope.data.graceSeconds === 'number' ? envelope.data.graceSeconds : 0
        shutdown.value = { reason, graceSeconds }
        return
      }
      case 'session.updated': {
        // ccweb-parity-003: match on the summary's own `data.id` — the
        // envelope's sessionId is null on this wire shape. The sidebar
        // index already hears the event through its own onEvent listener
        // (sessions.ts); this leg is the pane's fold, delivered exactly as
        // a session event would be so the follower's cursor rules apply.
        const id = envelope.data.id
        if (typeof id === 'string') followers.get(id)?.event(envelope)
        return
      }
      default:
        return
    }
  }

  function enqueue(envelope: EventEnvelope): void {
    queued.push(envelope)
    if (!flushPending) {
      flushPending = true
      scheduler(flush)
    }
  }

  function ensureClient(): CandyCodeClient {
    if (client !== null) return client
    const created = new CandyCodeClient({
      connectUrl: async () => {
        const pass = await ticket()
        letIn(pass.account)
        return wsUrl(pass.ticket)
      },
      client: { name: 'candy-code-web', version: __APP_VERSION__, instanceId: instanceId() },
      resume: () => {
        const cursors: Record<string, number> = {}
        for (const [id, follower] of followers) {
          const cursor = follower.cursor()
          if (cursor !== null) cursors[id] = cursor
        }
        return cursors
      },
      ...overrides,
    })
    created.onChange(sync)
    created.onEvent(enqueue)
    created.onHello((result) => {
      // Events that arrived before the handshake belong to the old socket's
      // stream; apply them first so a follower's cursor is current.
      flush()
      shutdown.value = null
      signInAgain.value = false
      scope = cacheScope()
      // M-19 (cc-review-1111): the blind cast used to throw a TypeError on a
      // hello without the map, mid-callback, stranding every follower behind
      // it and silencing all helloListeners — the sessions index, approvals
      // and the viewing re-announce — for the whole connect cycle, invisibly
      // inside the client's own per-listener catch. An absent map means
      // nothing was resumed: each follower receives undefined and heals with
      // a fresh resubscribe. Isolation mirrors flush() above; the absence
      // agreement with the wire guard is pinned by helloSpineIsolation.spec.ts
      // and the client.spec.ts M-19 family.
      const restarted = boot !== null && boot !== (result.server.boot ?? '')
      boot = result.server.boot ?? ''
      const resumed = (result.resumed ?? {}) as Record<string, Subscription | { error: string }>
      for (const [id, follower] of followers) {
        try {
          follower.resumed(resumed[id], restarted)
        } catch {
          // one consumer's crash is not the spine's
        }
      }
      for (const listener of helloListeners) {
        try {
          listener(result)
        } catch {
          // one consumer's crash is not the spine's
        }
      }
    })
    client = created
    return created
  }

  /** Test seam: replace the transport, timers or ticket source before {@see start()}. */
  function configure(options: Partial<ClientOptions>, frameScheduler?: Scheduler): void {
    overrides = options
    if (frameScheduler) scheduler = frameScheduler
    client?.stop()
    client = null
  }

  function start(): void {
    ensureClient().start()
  }

  function stop(): void {
    client?.stop()
  }

  /** Settles once there is a connection; false when somebody else has taken this page over by then. */
  function whenConnected(): Promise<boolean> {
    const before = takeovers.value
    return new Promise((resolve) => {
      const stopWatching = watch([connected, takeovers], () => {
        if (!connected.value && takeovers.value === before) return
        void nextTick(() => stopWatching())
        resolve(takeovers.value === before)
      }, { immediate: true, flush: 'sync' })
    })
  }

  /** Reconnect at once instead of waiting out the backoff. */
  function retryNow(): void {
    ensureClient().start()
  }

  async function signIn(credential: { code: string } | { token: string }): Promise<void> {
    // A page opened with a sign-in link may be signed in already: then this is
    // no change of operator, and nothing is hidden from whoever could see it
    // without the link.
    if (account === null && storedLoginSecret() !== null) {
      try {
        account = (await ticket()).account
      } catch {
        // Not signed in any more: whoever signs in now starts from nothing.
      }
    }
    letIn(await login(credential, undefined, account))
    signInAgain.value = false
    lastError.value = null
    ensureClient().start()
  }

  /**
   * STEP-37 (candy-code-web-038): `logout()` sweeps the DISK (OD-28's
   * `dropCacheScope()`), but the principal-scoped stores keep their
   * IN-MEMORY records after sign-out — a badge pre-lights from the dead
   * principal's shelf and the next login inherits A's session index,
   * approvals and trust prompts until the fresh handshake re-reads them.
   * This is the in-memory twin of that sweep: sessions index, approvals
   * roster, contextSources measured records and the layout memory states.
   * Each store is reached at call time (the sessions↔layout precedent in
   * `forgetSessionRecords`: an unregistered store simply means this tab
   * held nothing to clear, and a store instantiated without a pinia
   * throws into the catch — sign-out never strands on a reset). The
   * session-identity pointers and preferences stay, exactly as the disk
   * keep-list rules: theme, notifications, diff style, display mode are
   * nobody's to erase.
   */
  function resetPrincipalStores(): void {
    try {
      useSessionsStore().clearIndex()
    } catch {
      // no pinia in scope: this tab never held a session index
    }
    try {
      useSessionTreeStore().clear()
    } catch {
      // ditto: no tree was unfolded
    }
    try {
      const approvals = useApprovalsStore()
      for (const ask of [...approvals.all]) approvals.remove(ask.askId)
    } catch {
      // ditto — an empty roster is the state of an uninstantiated store anyway
    }
    try {
      const context = useContextSourcesStore()
      // The measured record is the reload-gate satisfier (turn.completed /
      // context.changed only re-dial `context.sources` while one stands);
      // clearing it is what keeps the next login's panel from re-measuring
      // A's root, and clearing the shelf is what keeps the badge dark.
      context.sources = null
      context.sessionId = null
      context.pendingTrusts = []
      context.loaded = false
      context.error = null
    } catch {
      // ditto
    }
    try {
      const layout = useLayoutStore()
      // The persisted half (drafts, tabs, lastSession, focused) empties
      // through the erase bus `logout()`'s sweep fires; these two are
      // memory-only, so nothing else clears them: the unseen-done badges
      // and what this tab last told the server it was showing.
      layout.unseen = {}
      layout.showing = { sessionIds: [], foreground: null, narrate: false }
    } catch {
      // ditto
    }
  }

  async function signOut(): Promise<void> {
    account = null
    scope = null
    signInAgain.value = false
    try {
      await logout()
    } finally {
      client?.stop()
      status.value = 'signed-out'
      resetPrincipalStores()
    }
  }

  function request<M extends MethodName>(method: M, params: MethodParams<M>): Promise<MethodResult<M>> {
    return ensureClient().request(method, params)
  }

  function follow(sessionId: string, follower: SessionFollower): () => void {
    // CW-8: the map holds one follower per session; overwriting it used to
    // orphan the previous holder — delivery vanished with no signal. The
    // superseded one now learns through the same resumed({ error }) channel
    // a lost follow already speaks, so it can stop or re-follow by its own
    // law; re-following with the SAME object is not a supersession.
    const previous = followers.get(sessionId)
    followers.set(sessionId, follower)
    if (previous !== undefined && previous !== follower) {
      previous.resumed({ error: 'superseded by a newer follow' })
    }
    return () => {
      if (followers.get(sessionId) === follower) followers.delete(sessionId)
    }
  }

  function onEvent(listener: (envelope: EventEnvelope) => void): () => void {
    listeners.add(listener)
    return () => listeners.delete(listener)
  }

  function onHello(listener: (hello: HelloResult) => void): () => void {
    helloListeners.add(listener)
    return () => helloListeners.delete(listener)
  }

  /** Apply every queued event now (tests, and before a navigation reads state). */
  function flushNow(): void {
    flush()
  }

  return {
    status,
    statusLabel,
    connected,
    hello,
    scopes,
    defaultDelivery,
    capabilitiesMedia,
    canGenerateImage,
    canGenerateVideo,
    canTranscribe,
    rttMs,
    retryAt,
    lastError,
    serverChanged,
    exhausted,
    shutdown,
    signInAgain,
    takeovers,
    signIns,
    configure,
    start,
    stop,
    retryNow,
    whenConnected,
    signIn,
    signOut,
    forget,
    request,
    follow,
    onEvent,
    onHello,
    flushNow,
  }
})
