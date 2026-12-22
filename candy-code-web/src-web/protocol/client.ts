import { AuthError } from './auth'
import { IDEMPOTENT_METHODS, PROTOCOL, type EventEnvelope, type MethodName, type MethodParams, type MethodResult } from './generated'
import { isEvent, isResponse, ProtocolError, type RpcResponse } from './jsonrpc'
import { outcomeUnknown } from './outcome'
import { Backoff, realTimers, Watchdog, type Timers } from './reconnect'

export const SUBPROTOCOL = 'candy-code.v1'

/**
 * - `connecting`: the first connect is under way;
 * - `connected`: the handshake is done, requests flow;
 * - `reconnecting`: the socket dropped and a retry is scheduled or running;
 * - `signed-out`: no valid cookie — the user must sign in (no retry);
 * - `stopped`: {@see CandyCodeClient.stop()} was called, the server speaks a
 *   protocol this client does not, or the reconnect ladder ran out (then
 *   {@see CandyCodeClient.exhausted} is true and {@see start()} tries again).
 */
export type ClientStatus = 'idle' | 'connecting' | 'connected' | 'reconnecting' | 'signed-out' | 'stopped'

export type HelloResult = MethodResult<'server.hello'>

export interface SocketLike {
  readonly readyState: number
  readonly protocol: string
  onopen: ((event: unknown) => void) | null
  onclose: ((event: { code: number; reason: string }) => void) | null
  onerror: ((event: unknown) => void) | null
  onmessage: ((event: { data: unknown }) => void) | null
  send(data: string): void
  close(code?: number, reason?: string): void
}

export type SocketFactory = (url: string, protocols: string[]) => SocketLike

export interface ClientOptions {
  /** A fresh WebSocket URL (one ticket each); throws {@see AuthError} when signed out. */
  connectUrl: () => Promise<string>
  socket?: SocketFactory
  timers?: Timers
  backoff?: Backoff
  client?: { name: string; version: string; instanceId?: string }
  caps?: string[]
  /** sessionId => the last seq held, handed to `server.hello` as `resume`. */
  resume?: () => Record<string, number>
}

interface Pending {
  method: MethodName
  payload: Record<string, unknown>
  idempotent: boolean
  retried: boolean
  /** The boot id of the server it was last sent to; null while it never was. */
  sentTo: string | null
  sentAt: number
  resolve: (value: unknown) => void
  reject: (error: unknown) => void
}

type Listener<T> = (value: T) => void

/** Close codes after which retrying cannot help: the cookie was revoked. */
const SIGNED_OUT_CODES = new Set([4001])
const HELLO_ID = 'hello'

/**
 * ccweb-parity-001 (ISS-058): the newest-rows cap a resumed session's reset
 * snapshot may ask for — mirrors `SessionSnapshot::MAX_PAGE_ROWS` in
 * candy-code's `src/Host/SessionSnapshot.php`. A resumed session whose cursor
 * the log can no longer serve resets from a snapshot; unpaged, one fat
 * transcript outgrows the server frame and `Dispatcher::answer()` replaces
 * the whole hello result with `too_large` — the handshake never lands, and
 * the tab retries the doomed snapshot until the ladder runs out behind
 * "the server did not answer after N tries".
 */
export const SNAPSHOT_PAGE_LIMIT = 500
const DEFAULT_TICK_MS = 15_000

/**
 * How long after it was sent a change is sent again by itself: the server
 * forgets a key five minutes after its answer, and then takes a repeat for a
 * new request.
 */
export const RESEND_WITHIN_MS = 240_000

/**
 * One WebSocket to `candy-code serve`, speaking `candy-code.v1` (Appendix O
 * §6, §7.6): JSON-RPC requests correlated by id, `event` notifications fanned
 * out to listeners, the `server.hello` handshake with resume cursors, a
 * liveness watchdog (no frame for two tick intervals means the socket is
 * dead), and reconnects on a jittered backoff with a fresh ticket each time.
 *
 * Requests in flight when the socket drops are refused `disconnected` —
 * except the side-effecting (idempotent) ones, which carry an
 * `idempotencyKey` and are sent once more after the reconnect: the server
 * answers a repeat key with the original answer, so a prompt resent after a
 * drop is never a second turn. It keeps those keys in memory. So one that was
 * sent to another process (`server.boot`), or too long ago, is not repeated
 * but refused `outcome_unknown`; one that never left is sent then.
 */
export class CandyCodeClient {
  private readonly options: ClientOptions
  private readonly timers: Timers
  private readonly backoff: Backoff
  private readonly socketFactory: SocketFactory
  private readonly watchdog: Watchdog
  private socket: SocketLike | null = null
  private retryHandle: unknown = null
  private nextId = 0
  private readonly pending = new Map<string, Pending>()
  private readonly waiting: Pending[] = []
  private readonly eventListeners = new Set<Listener<EventEnvelope>>()
  private readonly changeListeners = new Set<Listener<CandyCodeClient>>()
  private readonly helloListeners = new Set<Listener<HelloResult>>()

  status: ClientStatus = 'idle'
  hello: HelloResult | null = null
  /** The version the first handshake reported; a different one later means the server was updated. */
  firstVersion: string | null = null
  rttMs: number | null = null
  retryAt: number | null = null
  lastError: string | null = null
  /**
   * B-43 (cc-review-1111): frames that arrive on the wire and fail to parse
   * are dropped — there is nothing safe to dispatch — but a drop with no
   * trace was the failure class. The count rides the client's public state,
   * readable wherever the client itself is.
   */
  malformedFrames = 0
  /**
   * The reconnect ladder ran out (ISS-052): a killed or recycled server is
   * named as such rather than retried in silence forever. {@see start()} —
   * the banner's retry — spends a fresh ladder.
   */
  exhausted = false

  constructor(options: ClientOptions) {
    this.options = options
    this.timers = options.timers ?? realTimers
    this.backoff = options.backoff ?? new Backoff()
    this.socketFactory = options.socket ?? ((url, protocols) => new WebSocket(url, protocols) as unknown as SocketLike)
    this.watchdog = new Watchdog(this.timers, () => this.socket?.close(4000, 'silent'))
  }

  onEvent(listener: Listener<EventEnvelope>): () => void {
    this.eventListeners.add(listener)
    return () => this.eventListeners.delete(listener)
  }

  onChange(listener: Listener<CandyCodeClient>): () => void {
    this.changeListeners.add(listener)
    return () => this.changeListeners.delete(listener)
  }

  onHello(listener: Listener<HelloResult>): () => void {
    this.helloListeners.add(listener)
    return () => this.helloListeners.delete(listener)
  }

  /** Whether the first handshake's server version differs from the current one. */
  get serverChanged(): boolean {
    return this.firstVersion !== null && this.hello !== null && this.hello.server.version !== this.firstVersion
  }

  /** Connect (or reconnect now, skipping a scheduled wait). A spent ladder is handed a fresh one. */
  start(): void {
    if (this.status === 'connected' || this.status === 'connecting') return
    this.cancelRetry()
    if (this.exhausted) {
      this.exhausted = false
      this.lastError = null
      this.backoff.reset()
    }
    void this.connect()
  }

  /** Close for good: no reconnect, every waiting request refused. */
  stop(): void {
    this.cancelRetry()
    this.setStatus('stopped')
    this.watchdog.disarm()
    const socket = this.socket
    this.socket = null
    socket?.close(1000, 'stopped')
    this.failAll(true)
  }

  /** Drop the socket now and reconnect on the usual schedule (a close the server did not send). */
  drop(): void {
    this.socket?.close(4000, 'dropped')
  }

  request<M extends MethodName>(method: M, params: MethodParams<M>): Promise<MethodResult<M>> {
    const idempotent = (IDEMPOTENT_METHODS as readonly string[]).includes(method)
    const payload: Record<string, unknown> = { ...(params as Record<string, unknown>) }
    if (idempotent && typeof payload.idempotencyKey !== 'string') {
      payload.idempotencyKey = randomKey()
    }

    return new Promise<MethodResult<M>>((resolve, reject) => {
      const entry: Pending = {
        method,
        payload,
        idempotent,
        retried: false,
        sentTo: null,
        sentAt: 0,
        resolve: resolve as (value: unknown) => void,
        reject,
      }
      if (this.status === 'connected') {
        this.send(entry)
      } else if (idempotent && (this.status === 'connecting' || this.status === 'reconnecting')) {
        this.waiting.push(entry)
      } else {
        reject(ProtocolError.disconnected())
      }
    })
  }

  private async connect(): Promise<void> {
    this.setStatus(this.hello === null && this.backoff.attempts === 0 ? 'connecting' : 'reconnecting')
    let url: string
    try {
      url = await this.options.connectUrl()
    } catch (error) {
      if (error instanceof AuthError && error.signedOut) {
        this.lastError = error.message
        this.failAll(true)
        this.setStatus('signed-out')
        return
      }
      this.lastError = error instanceof Error ? error.message : String(error)
      this.scheduleRetry()
      return
    }
    if (this.status === 'stopped') return

    let socket: SocketLike
    try {
      socket = this.socketFactory(url, [SUBPROTOCOL])
    } catch (error) {
      this.lastError = error instanceof Error ? error.message : String(error)
      this.scheduleRetry()
      return
    }
    this.socket = socket
    const sentAt = this.timers.now()

    socket.onopen = () => {
      if (this.socket !== socket) return
      this.watchdog.arm(2 * DEFAULT_TICK_MS)
      socket.send(JSON.stringify({
        jsonrpc: '2.0',
        id: HELLO_ID,
        method: 'server.hello',
        params: {
          minProtocol: PROTOCOL,
          maxProtocol: PROTOCOL,
          client: this.options.client ?? { name: 'candy-code-web', version: '0' },
          caps: this.options.caps ?? ['deltas', 'narration', 'diff.unified'],
          resume: this.options.resume?.() ?? {},
          // ccweb-parity-001: page every resumed session's reset snapshot, so
          // a fat transcript can never make the hello answer outgrow the
          // server frame (see SNAPSHOT_PAGE_LIMIT above).
          snapshotLimit: SNAPSHOT_PAGE_LIMIT,
        },
      }))
    }
    socket.onmessage = (message) => {
      if (this.socket !== socket) return
      this.heard()
      let frame: unknown
      try {
        frame = JSON.parse(String(message.data))
      } catch {
        this.malformedFrames += 1
        return
      }
      if (isResponse(frame) && frame.id === HELLO_ID) {
        this.helloAnswered(frame, sentAt)
      } else if (isResponse(frame)) {
        this.answered(frame)
      } else if (isEvent(frame)) {
        // B-43 (cc-review-1111): the hello spine isolates every listener
        // (see helloAnswered); the event fan-out was the one dispatch loop
        // that did not, so one crashing consumer silenced all the listeners
        // behind it for the frame. Here the crash is additionally named on
        // lastError and the change listeners re-run — the store's visible
        // error state carries it instead of swallowing it.
        for (const listener of this.eventListeners) {
          try {
            listener(frame.params)
          } catch (error) {
            this.lastError = error instanceof Error ? error.message : String(error)
            this.emitChange()
          }
        }
      }
    }
    socket.onerror = () => {
      // onclose follows and decides.
    }
    socket.onclose = (event) => {
      if (this.socket !== socket) return
      this.socket = null
      this.watchdog.disarm()
      this.backoff.disconnected(this.timers.now())
      if (this.status === 'stopped') return

      this.failAll(false)
      if (SIGNED_OUT_CODES.has(event.code)) {
        this.lastError = 'signed out by the server'
        this.failAll(true)
        this.setStatus('signed-out')
        return
      }
      this.lastError = event.reason !== '' ? `connection closed (${event.code}: ${event.reason})` : `connection closed (${event.code})`
      this.scheduleRetry()
    }
  }

  /**
   * CW-3: exactly the fields this client and the connection store dereference
   * at hello time — server.version, principal.scopes, limits, and resumed.
   * Everything else on the wire is read behind optional chaining and stays
   * unguarded on purpose.
   *
   * M-19: the generated contract types `resumed` REQUIRED (candy-code
   * MethodSchemas.php carries it in the server.hello required list;
   * ServerMethods.php always emits a map). The presence-only check above is a
   * deliberate agreement, not an oversight: a server or proxy that omits the
   * map stays connectable, and the connection store reads absence as
   * nothing-resumed — every follower heals through a fresh resubscribe.
   * helloSpineIsolation.spec.ts and the client.spec.ts M-19 family pin both
   * halves (absent tolerated end-to-end, present-but-not-an-object malformed
   * close/retry) so the layers cannot silently disagree again.
   */
  private static helloIsWellFormed(hello: unknown): boolean {
    if (typeof hello !== 'object' || hello === null) return false
    const value = hello as Record<string, unknown>
    const server = value.server
    if (typeof server !== 'object' || server === null) return false
    if (typeof (server as Record<string, unknown>).version !== 'string') return false
    const principal = value.principal
    if (typeof principal !== 'object' || principal === null) return false
    if (!Array.isArray((principal as Record<string, unknown>).scopes)) return false
    if (typeof value.limits !== 'object' || value.limits === null) return false
    if (value.resumed !== undefined && (typeof value.resumed !== 'object' || value.resumed === null)) return false
    return true
  }

  private helloAnswered(frame: RpcResponse, sentAt: number): void {
    if (frame.error) {
      const error = ProtocolError.fromResponse(frame.error)
      this.lastError = error.message
      if (error.kind === 'unsupported_protocol') {
        this.stop()
        this.lastError = error.message
        this.emitChange()
        return
      }
      this.socket?.close(4000, 'hello refused')
      return
    }

    const hello = frame.result as HelloResult
    if (!CandyCodeClient.helloIsWellFormed(hello)) {
      // CW-3: a proxy or older server that answers hello with something
      // shapeless used to crash the response dispatch mid-deref. A malformed
      // answer is a protocol error: close the socket (onclose fails the
      // pending calls and re-enters the reconnect ladder) instead.
      this.lastError = 'server.hello returned a malformed result'
      this.socket?.close(4000, 'hello malformed')
      return
    }
    this.hello = hello
    this.firstVersion ??= hello.server.version
    this.rttMs = Math.max(0, this.timers.now() - sentAt)
    this.lastError = null
    this.retryAt = null
    this.backoff.connected(this.timers.now())
    const tick = typeof hello.limits.tickIntervalMs === 'number' && hello.limits.tickIntervalMs > 0 ? hello.limits.tickIntervalMs : DEFAULT_TICK_MS
    this.watchdog.arm(2 * tick)
    this.setStatus('connected')
    // CW-1: the waiting queue is drained BEFORE the hello listeners run and
    // every listener is isolated — a throwing listener used to strand all
    // queued idempotent requests until the next reconnect and silence the
    // listeners behind it.
    const queued = this.waiting.splice(0)
    for (const listener of this.helloListeners) {
      try {
        listener(hello)
      } catch {
        // one consumer's crash is not the spine's
      }
    }
    for (const entry of queued) {
      if (entry.sentTo === null || this.recognizes(entry)) this.send(entry)
      else entry.reject(outcomeUnknown(entry.method))
    }
  }

  /** Whether the server now connected answers a repeat of $entry instead of doing it again. */
  private recognizes(entry: Pending): boolean {
    return entry.sentTo !== '' && entry.sentTo === this.hello?.server.boot && this.timers.now() - entry.sentAt < RESEND_WITHIN_MS
  }

  private answered(frame: RpcResponse): void {
    const id = String(frame.id)
    const entry = this.pending.get(id)
    if (!entry) return
    this.pending.delete(id)
    const rtt = this.timers.now() - entry.sentAt
    this.rttMs = this.rttMs === null ? rtt : Math.round(this.rttMs * 0.8 + rtt * 0.2)
    if (frame.error) {
      entry.reject(ProtocolError.fromResponse(frame.error))
    } else {
      entry.resolve(frame.result)
    }
  }

  private send(entry: Pending): void {
    const socket = this.socket
    if (socket === null) {
      entry.reject(CandyCodeClient.unanswered(entry))
      return
    }
    const id = `r${++this.nextId}`
    entry.sentAt = this.timers.now()
    entry.sentTo = this.hello?.server.boot ?? ''
    this.pending.set(id, entry)
    socket.send(JSON.stringify({ jsonrpc: '2.0', id, method: entry.method, params: entry.payload }))
  }

  private heard(): void {
    const tick = this.hello && typeof this.hello.limits.tickIntervalMs === 'number' ? this.hello.limits.tickIntervalMs : DEFAULT_TICK_MS
    this.watchdog.arm(2 * tick)
  }

  /**
   * Refuse the requests in flight. An idempotent one that was not yet
   * retried is kept for one resend after the reconnect, unless $all.
   */
  private failAll(all: boolean): void {
    const inflight = [...this.pending.values()]
    this.pending.clear()
    for (const entry of inflight) {
      if (!all && entry.idempotent && !entry.retried) {
        entry.retried = true
        this.waiting.push(entry)
      } else {
        entry.reject(CandyCodeClient.unanswered(entry))
      }
    }
    if (all) {
      for (const entry of this.waiting.splice(0)) entry.reject(CandyCodeClient.unanswered(entry))
    }
  }

  /** What a request ends with that gets no answer any more. */
  private static unanswered(entry: Pending): ProtocolError {
    return entry.idempotent && entry.sentTo !== null ? outcomeUnknown(entry.method) : ProtocolError.disconnected()
  }

  private scheduleRetry(): void {
    if (this.status === 'stopped') return
    this.cancelRetry()
    if (this.backoff.exhausted) {
      this.giveUp()
      return
    }
    const delay = this.backoff.next()
    this.retryAt = this.timers.now() + delay
    this.setStatus('reconnecting')
    this.retryHandle = this.timers.setTimeout(() => {
      this.retryHandle = null
      void this.connect()
    }, delay)
  }

  /**
   * The verdict for a server that never answers: stop the ladder, name what
   * happened, and refuse what is still waiting — including the idempotent
   * writes held for a resend that will not come. The banner keeps the only
   * way back, and it spends a fresh ladder.
   */
  private giveUp(): void {
    this.exhausted = true
    this.watchdog.disarm()
    this.lastError = `the server did not answer after ${this.backoff.attempts} tries`
    this.failAll(true)
    this.setStatus('stopped')
  }

  private cancelRetry(): void {
    if (this.retryHandle !== null) {
      this.timers.clearTimeout(this.retryHandle)
      this.retryHandle = null
    }
    this.retryAt = null
  }

  private setStatus(status: ClientStatus): void {
    this.status = status
    this.emitChange()
  }

  private emitChange(): void {
    for (const listener of this.changeListeners) listener(this)
  }
}

/** 32 hex characters; crypto.getRandomValues works outside secure contexts too. */
export function randomKey(): string {
  const bytes = new Uint8Array(16)
  globalThis.crypto.getRandomValues(bytes)
  return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('')
}
