import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Plugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useLayoutStore } from '../../stores/layout'
import { useSessionStore } from '../../stores/session'
import { helloResult } from '../../__tests__/fakes'
import { ask, Wire } from '../../components/grid/__tests__/harness'
import { runClientAction } from '../../lib/clientActions'
import Composer from '../../components/Composer.vue'
import Transcript from '../../components/Transcript.vue'
import type { UserItem } from '../../stores/reducer'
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

afterEach(() => vi.restoreAllMocks())

async function openSession(plugins: Plugin[] = []): Promise<ReturnType<typeof mount>> {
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
  return mount(SessionView, { props: { id: 's1' }, global: { plugins } })
}

describe('/play', () => {
  it('opens the clip\'s card, loads it and starts it, by file name with or without its ending', async () => {
    // The transcript draws only the rows that fit, and happy-dom measures nothing.
    vi.spyOn(HTMLElement.prototype, 'clientHeight', 'get').mockReturnValue(800)
    vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockReturnValue(800)
    const wrapper = await openSession()
    const session = useSessionStore('s1')
    for (const [id, file] of [['v1', 'sunset.mp4'], ['v2', 'dawn.mp4']]) {
      session.state.items.push({
        kind: 'tool', key: `c-${id}`, callId: `c-${id}`, name: 'GenerateVideo', arguments: {}, status: 'done',
        media: [{ artifactId: id, kind: 'video', path: `/media/${file}`, bytes: 3, mime: 'video/mp4' }],
      } as never)
    }
    await flushPromises()
    expect(wrapper.findAll('[data-testid="media-card"]')).toHaveLength(0)

    await runClientAction('play-media', { args: 'sunset', sessionId: 's1' })
    await flushPromises()
    expect(wire.sent('media.fetch').map((frame) => frame.params)).toEqual([expect.objectContaining({ artifactId: 'v1' })])
    wire.answer('media.fetch', { artifactId: 'v1', offset: 0, bytes: btoa('mp4'), totalBytes: 3, eof: true, mime: 'video/mp4' })
    await flushPromises()
    expect(wrapper.findAll('[data-testid="media-video"]')).toHaveLength(1)

    await runClientAction('play-media', { args: '', sessionId: 's1' })
    await flushPromises()
    expect(wire.sent('media.fetch').pop()?.params).toMatchObject({ artifactId: 'v2' })
    await expect(runClientAction('play-media', { args: 'noon.mp4', sessionId: 's1' })).rejects.toThrow('noon.mp4')
  })
})

describe('typing while a message is on its way', () => {
  const input = (wrapper: ReturnType<typeof mount>) => wrapper.find('[data-testid="composer-input"]')

  it('goes on in the same field, and only what was sent leaves it', async () => {
    const wrapper = await openSession()
    await input(wrapper).setValue('first')
    await input(wrapper).trigger('keydown', { key: 'Enter' })
    expect(wire.sent('session.send')).toHaveLength(1)

    expect(input(wrapper).attributes('disabled')).toBeUndefined()
    await input(wrapper).setValue('first and second')
    await input(wrapper).trigger('keydown', { key: 'Enter' })
    expect(wire.sent('session.send'), 'one at a time').toHaveLength(1)

    wire.answer('session.send', { turnId: 't1', queued: false })
    await flushPromises()
    expect(useLayoutStore().draft('s1')).toBe(' and second')
    await input(wrapper).trigger('keydown', { key: 'Enter' })
    expect(wire.sent('session.send').pop()?.params).toMatchObject({ text: 'and second' })
  })

  it('goes on while the connection is down, and nothing is sent until it is back', async () => {
    const wrapper = await openSession()
    await input(wrapper).setValue('half')
    wire.socket.drop(1001, 'gone')
    await flushPromises()
    expect(input(wrapper).attributes('disabled')).toBeUndefined()
    expect(wrapper.find('[data-testid="composer-send"]').attributes('disabled')).toBeDefined()
    await input(wrapper).setValue('half a prompt')
    await input(wrapper).trigger('keydown', { key: 'Enter' })
    expect(useLayoutStore().draft('s1')).toBe('half a prompt')
    expect(wire.sent('session.send')).toHaveLength(0)
  })

  it('says of one the server failed to look up, once, that nobody knows, and not that Enter sends it', async () => {
    const wrapper = await openSession()
    await input(wrapper).setValue('hello')
    await input(wrapper).trigger('keydown', { key: 'Enter' })
    wire.socket.drop()
    wire.timers.advance(2_000)
    await flushPromises()
    wire.socket.open()
    wire.socket.answer(helloResult({ server: { version: '1.0.0', connectionId: 'c2', root: '/repo', pid: 2, boot: 'boot-2' }, resumed: { s1: { fromSeq: 1, throughSeq: 0, pendingAsks: [] } } }), 'hello')
    await flushPromises()
    // The one who sent it asks, and so does the page once it has the session of the new server.
    for (const asked of [1, 2]) {
      await vi.waitFor(() => expect(wire.sent('session.received')).toHaveLength(asked))
      wire.socket.fail(-32603, 'internal', 'it broke', wire.sent('session.received').at(-1)?.id)
      await flushPromises()
      if (asked === 1) wire.answer('session.subscribe', { reset: true, throughSeq: 0, pendingAsks: [], snapshot: { sessionId: 's1', status: 'idle', lastSeq: 0, pendingAsks: [], queue: [], messages: [] } })
    }
    const page = wrapper.find('.dock').text()
    expect(page.match(/may or may not have been done/g)).toHaveLength(1)
    expect(page).not.toContain('Enter sends it')
    expect(useLayoutStore().draft('s1')).toBe('hello')
    expect(useSessionStore('s1').sendNotice, 'both said it').toContain('may or may not have been done')
  })

  it('holds back no other session the page turns to', async () => {
    const wrapper = await openSession()
    await input(wrapper).setValue('for s1')
    await input(wrapper).trigger('keydown', { key: 'Enter' })
    await wrapper.setProps({ id: 's2' })
    await input(wrapper).setValue('for s2')
    expect(wrapper.find('[data-testid="composer-send"]').attributes('disabled')).toBeUndefined()

    wire.answer('session.send', { turnId: 't1', queued: false })
    await flushPromises()
    expect(useLayoutStore().draft('s1')).toBe('')
    expect(useLayoutStore().draft('s2')).toBe('for s2')
  })
})

describe('a session whose directory is gone', () => {
  const orphan = {
    reset: true,
    throughSeq: 4,
    pendingAsks: [],
    snapshot: {
      sessionId: 's1', status: 'idle', lastSeq: 4, pendingAsks: [], queue: [], readOnly: { reason: 'root_missing', root: '/work/gone' },
      messages: [{ ref: 1, id: 'u1', role: 'user', content: 'what was here?', checkpoint: true }, { ref: 2, id: 'a1', role: 'assistant', content: 'Three files.' }],
    },
  }

  it('is read, says why nothing can be sent, and offers no control that would run it', async () => {
    wire = await Wire.connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    wire.answer('session.subscribe', orphan)
    await subscribed
    const wrapper = mount(SessionView, { props: { id: 's1' } })
    await flushPromises()

    expect(session.state.items).toHaveLength(2)
    expect(wrapper.find('[data-testid="session-read-only"]').text()).toContain('/work/gone')
    expect(wrapper.find('.error').exists()).toBe(false)
    for (const control of ['composer-input', 'composer-send', 'compact-button', 'mode-select']) {
      expect(wrapper.find(`[data-testid="${control}"]`).attributes('disabled'), control).toBeDefined()
    }
    expect(wrapper.findComponent(Transcript).props('readOnly')).toBe(session.readOnly)
    wrapper.findComponent(Composer).vm.$emit('rewind') // Esc Esc
    wrapper.findComponent(Transcript).vm.$emit('rewind', session.state.items[0] as UserItem)
    wrapper.findComponent(Transcript).vm.$emit('editResend', session.state.items[0] as UserItem)
    await flushPromises()
    expect(wrapper.find('[data-testid="rewind-dialog"]').exists()).toBe(false)
    expect(wire.sent('checkpoints.list')).toHaveLength(0)
    expect(wire.sent('command.exec')).toHaveLength(0)
    expect(wire.sent('command.list')).toHaveLength(0)
    expect(wire.sent('tools.client.register')).toHaveLength(0)
  })

  it('is asked for whole again, and runs once its directory is back', async () => {
    wire = await Wire.connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    wire.answer('session.subscribe', orphan)
    await subscribed

    void session.subscribe()
    await flushPromises()
    expect(wire.sent('session.subscribe').pop()?.params).not.toHaveProperty('afterSeq')
    wire.answer('session.subscribe', { ...orphan, snapshot: { ...orphan.snapshot, readOnly: undefined } })
    await flushPromises()
    expect(session.readOnly).toBeNull()
    expect(wire.sent('command.list')).toHaveLength(1)
  })

  it('names no path to a reader the server told none', async () => {
    wire = await Wire.connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    wire.answer('session.subscribe', { ...orphan, snapshot: { ...orphan.snapshot, readOnly: { reason: 'root_missing' } } })
    await subscribed
    expect(session.readOnly).toBe('The directory this session belongs to no longer exists, so it can only be read.')
  })
})

describe('live tail (ISS-108)', () => {
  it('streams as the Markdown it will land as, without an aria-live flood', async () => {
    const wrapper = await openSession()
    wire.event('s1', 'session.status', { status: 'busy' })
    wire.event('s1', 'assistant.delta', { partId: 'p1', offset: 0, text: 'Intro\n\n- a **strong** word\n\ntail text' })
    await flushPromises()

    const live = wrapper.find('[data-testid="live-reply"]')
    expect(live.exists()).toBe(true)
    expect(live.attributes('aria-live')).toBeUndefined()
    // Not the block's own element: happy-dom drops the first one of a sanitised piece.
    expect(live.find('strong').text()).toBe('strong')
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
    expect(row.text()).toBe('Events dropped while this tab fell behind (5) — resynchronizing from a fresh snapshot.')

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

    wire.event('s1', 'permission.requested', { ...ask('k2', 's1'), options: ['once', 'always', 'reject'], policyScope: { files: ['/p/a'], dirs: ['/p'], globs: [] } })
    await flushPromises()
    await wrapper.find('[data-ask-id="k2"] [data-testid="ask-always-file"]').trigger('click')
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ askId: 'k2', reply: 'always', scope: 'file' })
  })
})

describe('stopping the running turn', () => {
  async function running(): Promise<ReturnType<typeof mount>> {
    const wrapper = await openSession()
    // The harness numbers from 1, which the snapshot already covers.
    wire.event('s1', 'session.status', { status: 'busy' })
    wire.event('s1', 'turn.started', { turnId: 't1' })
    wire.event('s1', 'turn.step', { step: 3, maxSteps: 40 })
    await flushPromises()
    return wrapper
  }

  it('can wait for the step to end, and says so until the turn does', async () => {
    const wrapper = await running()
    await wrapper.find('[data-testid="composer-stop-step"]').trigger('click')
    expect(wire.sent('session.cancel').at(-1)?.params).toMatchObject({ mode: 'soft', clearQueue: false })
    wire.answer('session.cancel', { cancelled: true, mode: 'soft', cleared: 0 })
    await flushPromises()
    expect(wrapper.find('[data-testid="status-bar"] .state').text()).toContain('stopping after step 3')
    expect(wrapper.find('[data-testid="composer-stop-step"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('[data-testid="composer-stop"]').attributes('disabled'), 'a plain Stop still works meanwhile').toBeUndefined()

    wire.event('s1', 'turn.completed', { stopReason: 'cancelled' })
    wire.event('s1', 'turn.started', { turnId: 't2' })
    await flushPromises()
    expect(wrapper.find('[data-testid="status-bar"] .state').text()).toContain('working')
  })

  it('says so when another client asked, and after a reload', async () => {
    const wrapper = await running()
    const state = (): string => wrapper.find('[data-testid="status-bar"] .state').text()
    expect(state()).not.toContain('stopping')
    wire.event('s1', 'turn.stopping', { turnId: 't1' })
    await flushPromises()
    expect(state()).toContain('stopping after step 3')

    const reloaded = useSessionStore('s1').subscribe(true)
    wire.answer('session.subscribe', {
      reset: true, throughSeq: 9, pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'busy', turnId: 't1', step: 4, maxSteps: 40, stopping: true, lastSeq: 9, pendingAsks: [], queue: [], messages: [] },
    })
    await reloaded
    await flushPromises()
    expect(state()).toContain('stopping after step 4')
  })

  it('says it of a workflow run, which has no turn, until the session is free', async () => {
    const wrapper = await running()
    const state = (): string => wrapper.find('[data-testid="status-bar"] .state').text()
    wire.event('s1', 'turn.completed', { stopReason: 'end_turn' })
    wire.event('s1', 'session.status', { status: 'busy' })
    await flushPromises()
    await wrapper.find('[data-testid="composer-stop-step"]').trigger('click')
    wire.event('s1', 'turn.stopping', {})
    wire.answer('session.cancel', { cancelled: true, mode: 'soft', cleared: 0 })
    await flushPromises()
    expect(state()).toContain('stopping')
    expect(state(), 'the step was one of the turn before').not.toContain('step 3')
    expect(wrapper.find('[data-testid="composer-stop-step"]').attributes('disabled')).toBeDefined()
    wire.event('s1', 'session.status', { status: 'waiting_permission' })
    await flushPromises()
    expect(state(), 'a closing stage asks').toMatch(/waiting.*stopping/)

    wire.event('s1', 'session.status', { status: 'idle' })
    wire.event('s1', 'session.status', { status: 'busy' })
    await flushPromises()
    expect(state(), 'the next one was not asked').not.toContain('stopping')
    expect(wrapper.find('[data-testid="composer-stop-step"]').attributes('disabled')).toBeUndefined()
  })

  it('offers to drop the queue too, only while something waits in it', async () => {
    const wrapper = await running()
    expect(wrapper.find('[data-testid="composer-stop-clear"]').exists()).toBe(false)
    wire.event('s1', 'turn.queued', { queueId: 'q1', text: 'later', position: 1 })
    await flushPromises()
    await wrapper.find('[data-testid="composer-stop-clear"]').trigger('click')
    expect(wire.sent('session.cancel').at(-1)?.params).toMatchObject({ mode: 'hard', clearQueue: true })
  })

  it('Esc Esc and Stop end it at once and keep the queue', async () => {
    const wrapper = await running()
    await wrapper.find('[data-testid="composer-stop"]').trigger('click')
    expect(wire.sent('session.cancel').at(-1)?.params).toMatchObject({ mode: 'hard', clearQueue: false })
    wire.answer('session.cancel', { cancelled: true, mode: 'hard', cleared: 0 })
    const input = wrapper.find('[data-testid="composer-input"]')
    await input.trigger('keydown', { key: 'Escape' })
    await input.trigger('keydown', { key: 'Escape' })
    expect(wire.sent('session.cancel').at(-1)?.params).toMatchObject({ mode: 'hard', clearQueue: false })
  })
})

describe('commands that move the conversation', () => {
  async function opened(): Promise<{ wrapper: ReturnType<typeof mount>; at: () => string }> {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [{ path: '/', component: SessionView }, { path: '/s/:id', name: 'session', component: SessionView }],
    })
    await router.push('/s/s1')
    const wrapper = await openSession([router])
    wire.answer('command.list', { items: ['branch', 'handoff', 'undo'].map((name) => ({ name, summary: '', source: 'builtin', runsIn: 'server' })) })
    // The harness numbers from 1, which the snapshot already covers.
    wire.event('s1', 'session.status', { status: 'idle' })
    await flushPromises()
    return { wrapper, at: () => router.currentRoute.value.path }
  }

  async function type(wrapper: ReturnType<typeof mount>, text: string, result: Record<string, unknown>): Promise<void> {
    await wrapper.find('[data-testid="composer-input"]').setValue(text)
    await wrapper.find('[data-testid="composer-send"]').trigger('click')
    wire.answer('command.exec', { rows: [], effects: [], ...result })
    await flushPromises()
  }

  it('/branch goes on in the branch', async () => {
    const { wrapper, at } = await opened()
    await type(wrapper, '/branch', { effects: ['switch-session'], effectData: { sessionId: 's2' } })
    expect(at()).toBe('/s/s2')
  })

  it('/handoff moves once its summary has landed, and only the page that asked', async () => {
    const { wrapper, at } = await opened()
    const landed = (messageId: string): void => wire.event('s1', 'message.created', { messageId, role: 'assistant', kind: 'assistant', content: 'Handed off', uiOnly: true, createdSessionId: 's3' })
    landed('m1')
    await flushPromises()
    expect(at(), 'another client typed that one').toBe('/s/s1')

    await type(wrapper, '/handoff', { effects: ['async'] })
    expect(at()).toBe('/s/s1')
    landed('m2')
    await flushPromises()
    expect(at()).toBe('/s/s3')
  })

  it.each([
    ['failed', ['async'], true],
    ['was refused', [], false],
  ])('a /handoff that %s leaves the next one, of another client, alone', async (_how, effects, reports) => {
    const { wrapper, at } = await opened()
    await type(wrapper, '/handoff', { effects })
    if (reports) wire.event('s1', 'message.created', { messageId: 'm1', role: 'assistant', kind: 'assistant', content: 'Handoff failed', uiOnly: true, error: true, createdSessionId: null })
    wire.event('s1', 'message.created', { messageId: 'm2', role: 'assistant', kind: 'assistant', content: 'Handed off', uiOnly: true, createdSessionId: 's3' })
    await flushPromises()
    expect(at()).toBe('/s/s1')
  })

  it('/handoff moves also when its report comes ahead of the answer', async () => {
    const { wrapper, at } = await opened()
    await wrapper.find('[data-testid="composer-input"]').setValue('/handoff')
    await wrapper.find('[data-testid="composer-send"]').trigger('click')
    wire.event('s1', 'message.created', { messageId: 'm1', role: 'assistant', kind: 'assistant', content: 'Handed off', uiOnly: true, createdSessionId: 's3' })
    await flushPromises()
    expect(at()).toBe('/s/s3')
  })

  it('a prompt taken back goes to the session it came from, whichever one is shown', async () => {
    const { wrapper } = await opened()
    const layout = useLayoutStore()
    layout.setDraft('s2', 'half a thought')
    await wrapper.find('[data-testid="composer-input"]').setValue('/undo')
    await wrapper.find('[data-testid="composer-send"]').trigger('click')
    await wrapper.setProps({ id: 's2' })
    wire.answer('command.exec', { rows: [], effects: [], effectData: { draft: 'fix the bug' } })
    await flushPromises()
    expect(layout.draft('s1')).toBe('fix the bug')
    expect(layout.draft('s2')).toBe('half a thought')
  })

  it('a command of the status bar leaves the draft and its attachments alone', async () => {
    const wrapper = await openSession()
    useLayoutStore().setDraft('s1', 'half a thought')
    await wrapper.find('[data-testid="compact-button"]').trigger('click')
    wire.answer('session.send', { admitted: 'started' })
    await flushPromises()
    expect(useLayoutStore().draft('s1')).toBe('half a thought')
  })

  it('/undo puts the prompt back in the composer', async () => {
    const { wrapper } = await opened()
    await wrapper.find('[data-testid="composer-input"]').setValue('/undo')
    await wrapper.find('[data-testid="composer-send"]').trigger('click')
    wire.answer('command.exec', { rows: [], effects: ['restore-checkpoint'], effectData: { draft: 'fix the bug' } })
    await flushPromises()
    wire.answer('session.subscribe', { reset: true, throughSeq: 3, pendingAsks: [], snapshot: { sessionId: 's1', status: 'idle', lastSeq: 3, pendingAsks: [], queue: [], messages: [] } })
    await flushPromises()
    expect((wrapper.find('[data-testid="composer-input"]').element as HTMLTextAreaElement).value).toBe('fix the bug')
  })
})
