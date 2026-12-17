import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { useSessionStore } from '../../stores/session'
import { ask, Wire } from '../../components/grid/__tests__/harness'
import SessionView from '../SessionView.vue'

let wire: Wire

beforeEach(() => {
  setActivePinia(createPinia())
  wire = new Wire()
  try {
    globalThis.localStorage?.clear()
  } catch {
    // no storage
  }
})

async function openSession(): Promise<ReturnType<typeof mount>> {
  wire = await Wire.connect()
  const session = useSessionStore('s1')
  const subscribed = session.subscribe()
  wire.answer('session.subscribe', {
    reset: true,
    throughSeq: 1,
    pendingAsks: [],
    snapshot: { sessionId: 's1', status: 'idle', lastSeq: 1, pendingAsks: [], queue: [], messages: [] },
  })
  await subscribed
  return mount(SessionView, { props: { id: 's1' }, global: { plugins: [] } })
}

describe('live tail (ISS-108)', () => {
  it('streams as pre-wrap text without an aria-live flood', async () => {
    const wrapper = await openSession()
    wire.event('s1', 'session.status', { status: 'busy' })
    wire.event('s1', 'assistant.delta', { partId: 'p1', offset: 0, text: '# Heading\ntail text' })
    await flushPromises()

    const live = wrapper.find('[data-testid="live-reply"]')
    expect(live.exists()).toBe(true)
    expect(live.attributes('aria-live')).toBeUndefined()
    expect(live.find('pre.live-text').text()).toContain('# Heading')
    expect(wrapper.find('[data-testid="reply-announcement"]').text()).toBe('')
  })

  it('announces once the reply lands as a completed row', async () => {
    const wrapper = await openSession()
    wire.event('s1', 'session.status', { status: 'busy' })
    wire.event('s1', 'assistant.delta', { partId: 'p1', offset: 0, text: 'partial' })
    await flushPromises()
    wire.event('s1', 'assistant.completed', { content: 'the full answer' })
    wire.event('s1', 'session.status', { status: 'idle' })
    await flushPromises()

    expect(wrapper.find('[data-testid="live-reply"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="reply-announcement"]').text()).toBe('Reply complete: the full answer')
  })
})

/**
 * CW-UX-A m38: the G4-C stale window — the server declared this session's
 * ephemeral feed dropped and the fresh snapshot has not landed yet. The
 * transcript's in-flow audit row scrolls; the pane chrome must say so.
 */
describe('stale window on the pane (m38)', () => {
  it('paints the drop honestly while the feed is stale, and clears when the snapshot lands', async () => {
    const wrapper = await openSession()
    const session = useSessionStore('s1')
    expect(wrapper.find('[data-testid="session-stale"]').exists()).toBe(false)

    wire.serverEvent('server.overflow', { dropped: 5, action: 'resubscribe', sessionId: 's1' })
    await flushPromises()
    expect(session.stale).toBe(true)

    const row = wrapper.find('[data-testid="session-stale"]')
    expect(row.exists()).toBe(true)
    expect(row.attributes('role')).toBe('status')
    expect(row.text()).toBe('Events dropped while this tab fell behind (5) — resynchronising from a fresh snapshot.')

    wire.answer('session.subscribe', {
      reset: true,
      throughSeq: 9,
      pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 9, pendingAsks: [], queue: [], messages: [] },
    })
    await flushPromises()
    expect(session.stale).toBe(false)
    expect(wrapper.find('[data-testid="session-stale"]').exists()).toBe(false)
  })
})

/**
 * candy-code-web-033: a terminal refusal (`already_resolved` / `ask_not_found`)
 * means the question is gone server-side. The session store swallows those
 * kinds and drops the ask from the roster, so the card unmounts — and the
 * error row from the earlier attempt on that same card must leave with it.
 * Before the clear-on-attempt, the row naming a vanished ask stood until some
 * later failure overwrote it. Mutation proof: drop the `error.value = null`
 * at the top of answer() and the last leg reddens; drop the store's terminal
 * swallow and the card-exists leg reddens (the drawer pin mirrors it there).
 */
describe('terminal refusal disposes the card (candy-code-web-033)', () => {
  it('a re-attempt refused already_resolved retires the card and its stale error row', async () => {
    // Its own open, not openSession(): the durable event cursor discards
    // anything at or below throughSeq, and openSession freezes that at 1
    // while the harness numbers the first event 1.
    wire = await Wire.connect()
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
    wire.event('s1', 'permission.requested', ask('k1', 's1'))
    await flushPromises()

    // First attempt: a transient failure — the MA-34 posture, untouched by
    // this step. The row names it and the card re-arms.
    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-once"]').trigger('click')
    wire.socket.fail(-32000, 'transport close', 'the socket went away')
    await flushPromises()
    expect(wrapper.find('[data-testid="session-error"]').text()).toBe('the socket went away')
    expect(wrapper.find('[data-ask-id="k1"] [data-testid="ask-once"]').attributes('disabled')).toBeUndefined()

    // Second attempt: the server answers terminal — another client won. The
    // ask leaves the roster, the card unmounts, and the refusal row naming
    // the first attempt clears on the disposition, not on a later failure.
    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-once"]').trigger('click')
    wire.socket.fail(-32009, 'already_resolved')
    await flushPromises()
    expect(wrapper.find('[data-ask-id="k1"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="session-error"]').exists()).toBe(false)
    expect(wire.sent('permission.respond')).toHaveLength(2)
  })
})
