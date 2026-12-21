import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { Wire } from '../../components/grid/__tests__/harness'
import { ProtocolError, type RpcResponse } from '../../protocol/jsonrpc'
import {
  BUSY_RETRY_DEFAULT_MS,
  BUSY_RETRY_MAX_MS,
  busyRetry,
  resendsOnBusy,
  useSessionStore,
} from '../session'
import SessionView from '../../views/SessionView.vue'

/**
 * ccweb-parity-004: the retry contract, consumed.
 *
 * The server has published `retryable` + `retryAfterMs` on every Busy /
 * RateLimited refusal since before this client existed, and nothing on the web
 * read either one outside a protocol spec — a prompt refused because the turn
 * budget was full painted the same red line as a malformed one, and the
 * instruction "re-send later, in about N ms" was thrown away. Decision row
 * D:ccweb-parity:D-1 ruled the contract is CONSUMED rather than shrunk, so the
 * send path honours it now: the pane says what the server said, and the call
 * goes out EXACTLY ONCE more — and only when the protocol keys it for
 * idempotent replay, carrying the SAME key, which is the only thing that makes
 * a second attempt safe (`Dispatcher::call`: a refusal never enters the
 * idempotency cache, so the retry is admitted fresh; had the first attempt
 * been admitted and only its answer been lost, the repeat key answers with
 * the original result rather than starting a second turn).
 *
 * Mutation proofs:
 *  - drop the `resendsOnBusy` guard (always re-send) and the two non-keyed pins
 *    redden — a call with no idempotency key would be sent twice;
 *  - drop the `retryable` check and the non-retryable pins redden — a permanent
 *    refusal would quietly become an automatic re-send;
 *  - re-send twice per refusal and the frame counts redden;
 *  - mint a fresh key per attempt and the same-key pin reddens — the re-send
 *    would be a brand-new request as far as the server is concerned.
 */

let wire: Wire

const BUSY = { code: -32010, kind: 'too_many_turns' } as const
const RATE = { code: -32011, kind: 'rate_limited' } as const

function lastFrame(method: string): Record<string, unknown> {
  const frame = wire.sent(method).pop()
  if (!frame) throw new Error(`no ${method} sent`)
  return frame
}

function keyOf(frame: Record<string, unknown>): unknown {
  return (frame.params as Record<string, unknown>).idempotencyKey
}

/** The server's refusal shape for one frame: `data.kind` plus the retry fields. */
function refuse(frame: Record<string, unknown>, code: number, kind: string, extra: Record<string, unknown> = {}): void {
  wire.socket.fail(code, kind, `${kind} from the test server`, frame.id, extra)
}

/** A retryable refusal, framed the way `RpcError::toArray()` frames one. */
function busyError(extra: Record<string, unknown> = {}): ProtocolError {
  return ProtocolError.fromResponse({ code: BUSY.code, message: 'busy', data: { kind: BUSY.kind, retryable: true, ...extra } })
}

beforeEach(async () => {
  setActivePinia(createPinia())
  try {
    globalThis.localStorage?.clear()
  } catch {
    // no storage
  }
  wire = await Wire.connect()
})

afterEach(() => {
  vi.useRealTimers()
})

describe('retryAfterMs is a named field of the protocol error', () => {
  it('reads the delay the server published, beside retryable', () => {
    const error = busyError({ retryAfterMs: 1000 })
    expect(error.retryable).toBe(true)
    expect(error.retryAfterMs, 'a contract value is a field, not a data-map lookup').toBe(1000)
  })

  it('is null when the refusal named no delay', () => {
    expect(busyError().retryAfterMs).toBeNull()
  })

  it('refuses a delay the wire could not mean: negative, NaN, Infinity, not a number', () => {
    // A frame off a hostile wire: the field is typed `number` by the schema, so
    // the boundary read is what is under test, not the type checker's opinion.
    const at = (retryAfterMs: unknown): number | null =>
      ProtocolError.fromResponse({ code: BUSY.code, message: 'busy', data: { kind: 'busy', retryable: true, retryAfterMs } } as NonNullable<RpcResponse['error']>).retryAfterMs
    expect(at(-5)).toBeNull()
    expect(at(Number.NaN)).toBeNull()
    expect(at(Number.POSITIVE_INFINITY)).toBeNull()
    expect(at('1000')).toBeNull()
    expect(at(1200.6), 'whole milliseconds are what reaches the timer').toBe(1201)
  })

  it('stays null on an error raised locally', () => {
    expect(ProtocolError.disconnected().retryAfterMs).toBeNull()
  })
})

describe('the contract decision (busyRetry)', () => {
  it('says nothing about a refusal the contract does not cover', () => {
    const permanent = ProtocolError.fromResponse({ code: -32004, message: 'gone', data: { kind: 'not_found' } })
    expect(busyRetry('session.send', permanent), 'no retryable flag, no plan').toBeNull()
    expect(busyRetry('session.send', ProtocolError.disconnected())).toBeNull()
  })

  it('keys its re-send off the protocol roster, never a hand-copied list', () => {
    expect(resendsOnBusy('session.send')).toBe(true)
    expect(resendsOnBusy('command.exec')).toBe(true)
    expect(resendsOnBusy('session.subscribe'), 'a read call carries no idempotency key').toBe(false)
    expect(resendsOnBusy('session.nope')).toBe(false)
  })

  it('names the wait in the copy for a keyed call the server asked us to retry', () => {
    const plan = busyRetry('session.send', busyError({ retryAfterMs: 1500 }))
    expect(plan?.resend).toBe(true)
    expect(plan?.waitMs).toBe(1500)
    expect(plan?.copy).toContain('1500 ms')
  })

  it('falls back to the generic busy copy when the server named no delay', () => {
    const plan = busyRetry('session.send', busyError())
    expect(plan?.resend).toBe(true)
    expect(plan?.waitMs, 'the fallback is the number every server seam publishes').toBe(BUSY_RETRY_DEFAULT_MS)
    expect(plan?.copy).not.toContain('ms')
    expect(plan?.copy).toContain('once more')
  })

  it('will not sit through a wait past its ceiling, and says so as a manual retry', () => {
    const plan = busyRetry('session.send', busyError({ retryAfterMs: BUSY_RETRY_MAX_MS + 1_000 }))
    expect(plan?.resend, 'a prompt is never parked on a fifteen-minute instruction').toBe(false)
    expect(plan?.waitMs).toBeNull()
    expect(plan?.copy).toContain('Send the prompt again')
  })

  it('renders a non-keyed refusal as manual — never a silent re-send', () => {
    const plan = busyRetry('session.subscribe', busyError({ retryAfterMs: 1000 }))
    expect(plan?.resend).toBe(false)
    expect(plan?.waitMs).toBeNull()
    expect(plan?.copy, 'the same sentence a keyed call too old to advise gets').toBe(busyRetry('session.subscribe', busyError())?.copy)
  })
})

describe('session.send honours the refusal on the wire', () => {
  it('re-sends a keyed prompt exactly once, on the same key, and paints the retry-in copy', async () => {
    const session = useSessionStore('s1')
    vi.useFakeTimers()
    const inflight = session.send('hello')
    const first = lastFrame('session.send')
    expect(keyOf(first), 'the store mints the key so the retry can carry it').toMatch(/^[0-9a-f]{32}$/)

    refuse(first, BUSY.code, BUSY.kind, { retryable: true, retryAfterMs: 1000 })
    await vi.advanceTimersByTimeAsync(0)

    expect(session.sendNotice, 'the server instruction is on screen, not discarded').toContain('1000 ms')
    expect(wire.sent('session.send'), 'nothing has gone out again yet — the wait is standing').toHaveLength(1)

    await vi.advanceTimersByTimeAsync(1000)
    expect(wire.sent('session.send')).toHaveLength(2)
    const second = lastFrame('session.send')
    expect(keyOf(second)).toBe(keyOf(first))
    expect(second.params, 'the re-send is the same call: text, session and key').toEqual(first.params)

    wire.socket.answer({ admitted: 'started', turnId: 't9' }, second.id)
    await expect(inflight).resolves.toMatchObject({ admitted: 'started', turnId: 't9' })
    expect(session.sendNotice, 'what the copy promised has happened').toBeNull()
    expect(wire.sent('session.send')).toHaveLength(2)
  })

  it('re-sends once after the fallback wait when the refusal named no delay', async () => {
    const session = useSessionStore('s1')
    vi.useFakeTimers()
    const inflight = session.send('slow turn')
    refuse(lastFrame('session.send'), RATE.code, RATE.kind, { retryable: true })

    await vi.advanceTimersByTimeAsync(0)
    expect(session.sendNotice).toContain('once more')
    expect(session.sendNotice).not.toContain('ms')
    await vi.advanceTimersByTimeAsync(BUSY_RETRY_DEFAULT_MS - 1)
    expect(wire.sent('session.send'), 'the wait is not over').toHaveLength(1)
    await vi.advanceTimersByTimeAsync(1)
    expect(wire.sent('session.send')).toHaveLength(2)

    wire.socket.answer({ admitted: 'queued', queueId: 'q1', queuePosition: 1 }, lastFrame('session.send').id)
    await expect(inflight).resolves.toMatchObject({ admitted: 'queued' })
    expect(session.sendNotice).toBeNull()
  })

  it('stops at one re-send: the second refusal reaches the caller and the copy stops promising', async () => {
    const session = useSessionStore('s1')
    vi.useFakeTimers()
    const inflight = session.send('still busy')
    refuse(lastFrame('session.send'), BUSY.code, BUSY.kind, { retryable: true, retryAfterMs: 500 })
    await vi.advanceTimersByTimeAsync(500)
    refuse(lastFrame('session.send'), BUSY.code, BUSY.kind, { retryable: true, retryAfterMs: 500 })

    await expect(inflight).rejects.toMatchObject({ kind: BUSY.kind })
    expect(wire.sent('session.send'), 'the contract is a single re-send, not a retry loop').toHaveLength(2)
    expect(session.sendNotice, 'the sentence named a re-send that has already run').toBeNull()
  })

  it('leaves a non-retryable refusal exactly as it was: the caller error, no copy', async () => {
    const session = useSessionStore('s1')
    const inflight = session.send('bad prompt')
    refuse(lastFrame('session.send'), -32602, 'invalid_params')
    await expect(inflight).rejects.toMatchObject({ kind: 'invalid_params' })
    expect(session.sendNotice).toBeNull()
    expect(wire.sent('session.send')).toHaveLength(1)
  })

  it('routes a listed built-in through the same contract on command.exec', async () => {
    const session = useSessionStore('s1')
    session.commands = [{ name: 'compact', source: 'builtin', runsIn: 'server' }]
    vi.useFakeTimers()
    const inflight = session.send('/compact')
    const first = lastFrame('command.exec')
    expect(keyOf(first)).toMatch(/^[0-9a-f]{32}$/)
    refuse(first, BUSY.code, 'busy', { retryable: true, retryAfterMs: 1000 })

    await vi.advanceTimersByTimeAsync(1000)
    expect(wire.sent('command.exec')).toHaveLength(2)
    expect(keyOf(lastFrame('command.exec'))).toBe(keyOf(first))
    // `admitted: queued` is the answer that does NOT refetch the transcript
    // (send()'s own rule), so the pin below measures the refusal path alone.
    wire.socket.answer({ rows: [], effects: [], admitted: 'queued', queueId: 'q1' }, lastFrame('command.exec').id)
    await expect(inflight).resolves.toMatchObject({ admitted: 'queued' })
    expect(session.sendNotice).toBeNull()
    expect(wire.sent('session.send'), 'a built-in never doubles as a prose prompt').toHaveLength(0)
  })

  it('a call the roster does not key is re-sent by the human, never by the tab', async () => {
    vi.useFakeTimers()
    const session = useSessionStore('s2')
    const before = wire.sent('session.subscribe').length
    // subscribe() has its own catch: a refusal lands on `error` rather than
    // reaching the caller, so the load-bearing figure is the frame count.
    const subscribed = session.subscribe()
    refuse(lastFrame('session.subscribe'), RATE.code, RATE.kind, { retryable: true, retryAfterMs: 1000 })
    await vi.advanceTimersByTimeAsync(BUSY_RETRY_DEFAULT_MS * 10)
    await subscribed

    expect(wire.sent('session.subscribe'), 'no key, so no automatic second frame').toHaveLength(before + 1)
    expect(session.sendNotice, 'the send copy belongs to the send path').toBeNull()
    expect(session.error, 'the refusal still reaches the pane error line').toContain('rate_limited')
  })

  it('a new prompt retires the standing manual sentence', async () => {
    const session = useSessionStore('s1')
    session.sendNotice = busyRetry('session.subscribe', busyError())?.copy ?? null
    expect(session.sendNotice).not.toBeNull()
    const inflight = session.send('again')
    wire.socket.answer({ admitted: 'started', turnId: 't2' }, lastFrame('session.send').id)
    await inflight
    expect(session.sendNotice).toBeNull()
  })
})

describe('the pane paints the deferred-retry sentence', () => {
  it('renders it as a status line and drops it when no refusal stands', async () => {
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    wire.answer('session.subscribe', {
      reset: true,
      throughSeq: 0,
      pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 0, pendingAsks: [], queue: [], messages: [] },
    })
    await subscribed
    const wrapper = mount(SessionView, { props: { id: 's1' }, global: { plugins: [] } })
    expect(wrapper.find('[data-testid="session-busy-notice"]').exists(), 'no refusal, no line').toBe(false)

    session.sendNotice = busyRetry('session.send', busyError({ retryAfterMs: 1000 }))?.copy ?? null
    await flushPromises()
    const line = wrapper.find('[data-testid="session-busy-notice"]')
    expect(line.exists()).toBe(true)
    expect(line.attributes('role'), 'progress, not an alarm').toBe('status')
    expect(line.text()).toContain('1000 ms')

    session.sendNotice = null
    await flushPromises()
    expect(wrapper.find('[data-testid="session-busy-notice"]').exists()).toBe(false)
  })
})
