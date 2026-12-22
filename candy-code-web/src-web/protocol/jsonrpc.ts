import { t } from '../lib/i18n'
import type { EventEnvelope, EventName, Events } from './generated'

/** A JSON-RPC 2.0 frame the server sends: an answer or an `event` notification. */
export interface RpcResponse {
  jsonrpc: '2.0'
  id: string | number | null
  result?: unknown
  error?: { code: number; message: string; data?: { kind?: string; retryable?: boolean; retryAfterMs?: number; [key: string]: unknown } }
}

export interface RpcNotification {
  jsonrpc: '2.0'
  method: string
  params?: unknown
}

/** One event, typed by its `type` when it is one this client knows. */
export type ProtocolEvent<E extends EventName = EventName> = Omit<EventEnvelope, 'type' | 'data'> & {
  type: E
  data: Events[E]
}

/**
 * The `data.retryAfterMs` the schema types as a number, read as a wait the
 * client may actually sit through: a non-number, a negative or a
 * NaN/Infinity is no delay at all (null), and a fractional one is rounded to
 * whole milliseconds — never is the raw value handed to `setTimeout`. The
 * server only emits whole milliseconds today; this is the boundary guard the
 * schema's `number` cannot carry.
 */
function readRetryAfterMs(value: unknown): number | null {
  if (typeof value !== 'number' || !Number.isFinite(value) || value < 0) return null
  return Math.round(value)
}

/**
 * A request the server answered with an error, or one that never got an
 * answer. Branch on {@see kind} — the protocol's machine-readable reason —
 * never on the message (SERVER.md "Errors").
 */
export class ProtocolError extends Error {
  readonly code: number
  readonly kind: string
  readonly retryable: boolean
  /**
   * ccweb-parity-004: how long the server asked us to wait before it will
   * take this request again, or null when the refusal named no delay. The
   * server publishes it at every Busy / RateLimited seam
   * (`Dispatcher::onMessage` rate gates, `TurnMethods::admitOn` past the
   * concurrent-turn cap) and `Schema/Definitions.php` declares it, but the
   * value was only reachable through {@see data} — a map every consumer
   * would have to re-negotiate by hand — so nothing read it. It is a named
   * field beside {@see retryable} now, because the two are one contract:
   * "re-send later" without the "later" is only half an instruction.
   */
  readonly retryAfterMs: number | null
  readonly data: Record<string, unknown>

  constructor(code: number, message: string, kind: string, data: Record<string, unknown> = {}) {
    super(message)
    this.name = 'ProtocolError'
    this.code = code
    this.kind = kind
    this.retryable = data.retryable === true
    this.retryAfterMs = readRetryAfterMs(data.retryAfterMs)
    this.data = data
  }

  /** Raised locally: there is no connection, or it broke before a question was answered. Nothing was changed. */
  static disconnected(): ProtocolError {
    return new ProtocolError(0, t('web.chrome.connection.lost'), 'disconnected')
  }

  static fromResponse(error: NonNullable<RpcResponse['error']>): ProtocolError {
    const data = error.data ?? {}
    return new ProtocolError(error.code, error.message, typeof data.kind === 'string' ? data.kind : 'error', data)
  }
}

/**
 * Whether a decoded frame is an `event` notification. The three envelope
 * legs (`type`/`ts`/`durable`) close the boundary asymmetry vs isResponse:
 * a `params: {}` frame is malformed, and letting it through meant a
 * type-undefined silent miss downstream plus a NaN `turnStartedAt` (a
 * `Number(undefined)` fold) — the client's drop-with-accounting path is
 * the honest landing for it now (candy-code-web-010).
 */
export function isEvent(frame: unknown): frame is RpcNotification & { params: EventEnvelope } {
  if (typeof frame !== 'object' || frame === null) return false
  const f = frame as Record<string, unknown>
  if (f.method !== 'event' || typeof f.params !== 'object' || f.params === null || 'id' in f) return false
  const p = f.params as Record<string, unknown>
  return typeof p.type === 'string' && typeof p.ts === 'number' && typeof p.durable === 'boolean'
}

/** Whether a decoded frame answers a request. */
export function isResponse(frame: unknown): frame is RpcResponse {
  if (typeof frame !== 'object' || frame === null) return false
  const f = frame as Record<string, unknown>
  return 'id' in f && ('result' in f || 'error' in f)
}

/**
 * The number of UTF-8 bytes in `text`: delta offsets are byte offsets. A
 * LONE surrogate counts one here, but `TextEncoder` would emit it as three
 * replacement bytes; JS strings cannot carry a lone surrogate over the wire
 * anyway, so the divergence needs no fix (CW-N2). The server's byte budget
 * is the authority on every boundary.
 */
export function utf8Length(text: string): number {
  let bytes = 0
  for (let i = 0; i < text.length; i++) {
    const code = text.charCodeAt(i)
    if (code < 0x80) bytes += 1
    else if (code < 0x800) bytes += 2
    else if (code >= 0xd800 && code <= 0xdbff && i + 1 < text.length) {
      bytes += 4
      i++
    } else bytes += 3
  }
  return bytes
}
