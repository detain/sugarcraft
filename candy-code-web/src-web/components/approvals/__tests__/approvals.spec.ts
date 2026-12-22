import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import { useLayoutStore } from '../../../stores/layout'
import { useSessionStore } from '../../../stores/session'
import { useSettingsStore } from '../../../stores/settings'
import { ask, summary, Wire } from '../../grid/__tests__/harness'
import SessionView from '../../../views/SessionView.vue'
import ApprovalsButton from '../ApprovalsButton.vue'
import ApprovalsDrawer from '../ApprovalsDrawer.vue'
import { useAttention } from '../attention'

const Stub = defineComponent({ render: () => h('div') })
const Root = defineComponent({ render: () => h('div', [h(ApprovalsButton), h(ApprovalsDrawer)]) })

function appRouter(): Router {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'dashboard', component: Stub },
      { path: '/s/:id', name: 'session', component: Stub },
    ],
  })
}

async function setUp() {
  const wire = await Wire.connect()
  wire.answer('session.list', { items: [summary('a', { name: 'fix-auth' }), summary('b', { name: 'refactor-db' })], nextCursor: null })
  wire.answer('permission.pending', { items: [] })
  const router = appRouter()
  await router.push('/')
  await router.isReady()
  const wrapper = mount(Root, { global: { plugins: [router] }, attachTo: document.body })
  await flushPromises()
  return { wire, router, wrapper }
}

// M-22 fixtures: the server's saved sentence, shape-identical between the
// saved and refused-write verdicts (SavedRules::append).
const NOT_SAVED = 'Allowed "Bash" anywhere inside this project — not saved (config write failed: Disk quota exceeded)'
const SAVED = 'Allowed "Bash" anywhere inside this project — saved to your user config (~/.candy-code/config.json)'

beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
  document.body.innerHTML = ''
})

describe('approvals drawer', () => {
  it('counts every open question and lists them by session, oldest first', async () => {
    const { wire, wrapper } = await setUp()
    expect(wrapper.find('[data-testid="approvals-count"]').text()).toBe('0')

    wire.serverEvent('permission.asked', ask('k1', 'b'))
    wire.serverEvent('permission.asked', ask('k2', 'a', 'Write'))
    await flushPromises()
    expect(wrapper.find('[data-testid="approvals-count"]').text()).toBe('2')

    await wrapper.find('[data-testid="approvals-button"]').trigger('click')
    await flushPromises()
    const groups = wrapper.findAll('[data-testid="approvals-group"]')
    expect(groups.map((group) => group.attributes('data-session-id'))).toEqual(['b', 'a'])
    expect(groups[0]?.find('h3').text()).toContain('refactor-db')
    expect(groups[1]?.find('[data-testid="permission-card"]').text()).toContain('Write')
    expect(document.activeElement?.getAttribute('data-ask-id')).toBe('k1')
  })

  it('answers from the drawer; a question answered elsewhere leaves by itself', async () => {
    const { wire, wrapper } = await setUp()
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    wire.serverEvent('permission.asked', ask('k2', 'b'))
    useLayoutStore().toggleApprovals(true)
    await flushPromises()

    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-reject-stop"]').trigger('click')
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ sessionId: 'a', askId: 'k1', reply: 'reject', cascade: true })
    wire.answer('permission.respond', { applied: true, reply: 'reject' })
    await flushPromises()
    expect(wrapper.find('[data-ask-id="k1"]').exists()).toBe(false)

    wire.serverEvent('permission.settled', { sessionId: 'b', askId: 'k2', reply: 'once' })
    await flushPromises()
    expect(wrapper.find('[data-testid="approvals-empty"]').exists()).toBe(true)
  })

  // M-22: an Always-with-save whose config write FAILED still returns
  // applied:true — the card leaving looked identical to a persisted grant.
  // The server's saved sentence must now be announced where it was answered.
  it('says so when the save did not persist, beside where the question was answered', async () => {
    const { wire, wrapper } = await setUp()
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    useLayoutStore().toggleApprovals(true)
    await flushPromises()

    // C-SEC-6.c MA-34 two-step: the first press arms, the second answers with save.
    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-always-save"]').trigger('click')
    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-always-save"]').trigger('click')
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ sessionId: 'a', askId: 'k1', reply: 'always', remember: 'user' })
    wire.answer('permission.respond', { applied: true, reply: 'always', saved: NOT_SAVED })
    await flushPromises()

    const notice = wrapper.find('[data-testid="approvals-save-notice"]')
    expect(notice.exists()).toBe(true)
    expect(notice.text()).toBe(NOT_SAVED)
    expect(notice.attributes('role')).toBe('status')
    // The verdict outlives the card: the question itself is gone.
    expect(wrapper.find('[data-ask-id="k1"]').exists()).toBe(false)
  })

  it('names the config a saved grant landed in', async () => {
    const { wire, wrapper } = await setUp()
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    useLayoutStore().toggleApprovals(true)
    await flushPromises()

    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-always-save"]').trigger('click')
    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-always-save"]').trigger('click')
    wire.answer('permission.respond', { applied: true, reply: 'always', saved: SAVED })
    await flushPromises()
    expect(wrapper.find('[data-testid="approvals-save-notice"]').text()).toBe(SAVED)
  })

  it('carries no notice line for a plain answer', async () => {
    const { wire, wrapper } = await setUp()
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    useLayoutStore().toggleApprovals(true)
    await flushPromises()

    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-once"]').trigger('click')
    wire.answer('permission.respond', { applied: true, reply: 'once', saved: null })
    await flushPromises()
    expect(wrapper.find('[data-testid="approvals-save-notice"]').exists()).toBe(false)
  })

  it('a refused answer shows why and gives the card its buttons back', async () => {
    const { wire, wrapper } = await setUp()
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    useLayoutStore().toggleApprovals(true)
    await flushPromises()

    await wrapper.find('[data-testid="ask-once"]').trigger('click')
    wire.socket.fail(-32003, 'forbidden', 'this sign-in may not approve')
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toBe('this sign-in may not approve')
    expect(wrapper.find('[data-testid="ask-once"]').attributes('disabled')).toBeUndefined()
  })

  // candy-code-web-014/015: a failed answer must NOT remount its card. The
  // card's own failed() is the restore path (ISS-110); the drawer's old
  // attempts bump changed the card `:key`, and the remount wiped the
  // card-local note draft and save-arming state. Pin the surviving instance.
  it('a failed answer keeps its typed note and its card', async () => {
    const { wire, wrapper } = await setUp()
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    useLayoutStore().toggleApprovals(true)
    await flushPromises()

    const note = wrapper.find('[data-ask-id="k1"] [data-testid="ask-note"]')
    await note.setValue('only after the tests pass')
    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-reject"]').trigger('click')
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ askId: 'k1', reply: 'reject', note: 'only after the tests pass' })
    const element = note.element
    wire.socket.fail(-32000, 'transport close', 'the socket went away')
    await flushPromises()

    expect(wrapper.find('[role="alert"]').text()).toBe('the socket went away')
    // The same DOM node survived: no remount, so the draft is the same text
    // the user typed and the buttons are back without a fresh card.
    const after = wrapper.find('[data-ask-id="k1"] [data-testid="ask-note"]')
    expect(after.element).toBe(element)
    expect((after.element as HTMLInputElement).value).toBe('only after the tests pass')
    expect(wrapper.find('[data-ask-id="k1"] [data-testid="ask-once"]').attributes('disabled')).toBeUndefined()
    // The MA-34 two-click save flow is intact on the surviving card: one
    // press arms the inline confirmation.
    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-always-save"]').trigger('click')
    expect(wrapper.find('[data-testid="ask-save-confirm"]').exists()).toBe(true)
  })

  // candy-code-web-033: a terminal refusal (`already_resolved` /
  // `ask_not_found`) means the question is gone server-side — another client
  // won or the ask never existed. The approvals store swallows those kinds
  // and drops the row, so the card must leave with it: a re-armed button on
  // a vanished ask repeats the same failing round trip forever. Mutation
  // proof: revert the store's terminal branch and the card stays (error row
  // + re-armed buttons) — this pin reddens.
  it('a terminal refusal disposes the card and sends nothing further', async () => {
    const { wire, wrapper } = await setUp()
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    useLayoutStore().toggleApprovals(true)
    await flushPromises()

    await wrapper.find('[data-testid="ask-once"]').trigger('click')
    expect(wire.sent('permission.respond')).toHaveLength(1)
    wire.socket.fail(-32009, 'already_resolved')
    await flushPromises()

    expect(wrapper.find('[data-ask-id="k1"]').exists()).toBe(false)
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    // The dead affordance is gone, not re-armed: nothing left to click, and
    // the roster count stays put (the badge agrees the question left).
    expect(wrapper.findAll('[data-testid="ask-once"]')).toHaveLength(0)
    expect(wrapper.find('[data-testid="approvals-count"]').text()).toBe('0')
    expect(wire.sent('permission.respond')).toHaveLength(1)
  })

  it('sends the file or the directory chosen, and tells who came second', async () => {
    const { wire, wrapper } = await setUp()
    wire.serverEvent('permission.asked', { ...ask('k1', 'a'), options: ['once', 'always', 'reject'], policyScope: { files: ['/p/a'], dirs: ['/p'], globs: [] } })
    useLayoutStore().toggleApprovals(true)
    await flushPromises()

    await wrapper.find('[data-testid="ask-always-dir"]').trigger('click')
    expect(wire.sent('permission.respond')).toHaveLength(0)
    await wrapper.find('[data-testid="ask-always-dir"]').trigger('click')
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ askId: 'k1', reply: 'always', scope: 'dir' })
    wire.socket.fail(-32009, 'already_resolved', undefined, undefined, { resolved: { reply: 'once', cancelled: false } })
    await flushPromises()
    expect(wrapper.find('[data-testid="approvals-save-notice"]').text()).toBe('Already answered elsewhere: allowed once.')
  })

  it('is a new card when a background run asks again, with nothing pressed on it', async () => {
    const { wire, wrapper } = await setUp()
    const policy = { ...ask('k1', 'a'), bgId: 'a', options: ['once', 'always', 'reject'], policyScope: { files: [], dirs: ['/p'], globs: [] } }
    wire.serverEvent('permission.asked', { ...policy, askToken: 't1' })
    useLayoutStore().toggleApprovals(true)
    await flushPromises()
    await wrapper.find('[data-testid="ask-always-dir"]').trigger('click')
    expect(wrapper.find('[data-testid="ask-dir-confirm"]').exists()).toBe(true)

    wire.serverEvent('permission.asked', { ...policy, askToken: 't2' })
    await flushPromises()
    expect(wrapper.findAll('[data-testid="permission-card"]')).toHaveLength(1)
    expect(wrapper.find('[data-testid="ask-dir-confirm"]').exists()).toBe(false)
    await wrapper.find('[data-testid="ask-always-dir"]').trigger('click')
    expect(wire.sent('permission.respond')).toHaveLength(0)
  })

  // candy-code-web-046 (asymmetry closure): SessionView's answer catch calls
  // only failed() and its draft survives. The same transport hiccup through
  // the drawer must yield the OBSERVABLE-EQUAL result — same error line, same
  // kept note, same re-armed buttons.
  it('the same hiccup through SessionView and the drawer is observable-equal', async () => {
    // SessionView leg: mount first (SessionView's retain() starts the
    // subscribe), answer it, then land an ask.
    const first = await setUp()
    const session = useSessionStore('s1')
    const view = mount(SessionView, { props: { id: 's1' }, global: { plugins: [] } })
    first.wire.answer('session.subscribe', {
      reset: true,
      throughSeq: 0,
      pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 0, pendingAsks: [], queue: [], messages: [] },
    })
    await flushPromises()
    first.wire.event('s1', 'permission.requested', ask('k1', 's1'))
    await flushPromises()
    expect(session.state.asks.map((entry) => entry.askId)).toContain('k1')

    await view.find('[data-ask-id="k1"] [data-testid="ask-note"]').setValue('only after the tests pass')
    await view.find('[data-ask-id="k1"] [data-testid="ask-reject"]').trigger('click')
    first.wire.socket.fail(-32000, 'transport close', 'the socket went away')
    await flushPromises()

    const viewOutcome = {
      error: view.find('[data-testid="session-error"]').text(),
      note: (view.find('[data-ask-id="k1"] [data-testid="ask-note"]').element as HTMLInputElement).value,
      reArmed: view.find('[data-ask-id="k1"] [data-testid="ask-once"]').attributes('disabled') === undefined,
    }
    view.unmount()
    first.wrapper.unmount()

    // Drawer leg on a fresh client: the identical drive.
    setActivePinia(createPinia())
    const { wire, wrapper } = await setUp()
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    useLayoutStore().toggleApprovals(true)
    await flushPromises()

    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-note"]').setValue('only after the tests pass')
    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-reject"]').trigger('click')
    wire.socket.fail(-32000, 'transport close', 'the socket went away')
    await flushPromises()

    const drawerOutcome = {
      error: wrapper.find('[role="alert"]').text(),
      note: (wrapper.find('[data-ask-id="k1"] [data-testid="ask-note"]').element as HTMLInputElement).value,
      reArmed: wrapper.find('[data-ask-id="k1"] [data-testid="ask-once"]').attributes('disabled') === undefined,
    }
    // Observable-equal: the surfaces differ, the failure behavior does not.
    expect(drawerOutcome).toEqual(viewOutcome)
    expect(viewOutcome).toEqual({
      error: 'the socket went away',
      note: 'only after the tests pass',
      reArmed: true,
    })
  })

  it('opens a question’s session, and Escape closes the drawer', async () => {
    const { wire, router, wrapper } = await setUp()
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    useLayoutStore().toggleApprovals(true)
    await flushPromises()

    await wrapper.find('[data-testid="approvals-group"] h3 a').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.params.id).toBe('a')
    expect(useLayoutStore().approvalsOpen).toBe(false)

    useLayoutStore().toggleApprovals(true)
    await flushPromises()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(wrapper.find('[data-testid="approvals-drawer"]').exists()).toBe(false)
  })
})

describe('attention', () => {
  class FakeNotification {
    static permission = 'granted'
    static shown: { title: string; body?: string; tag?: string }[] = []
    constructor(title: string, options: { body?: string; tag?: string } = {}) {
      FakeNotification.shown.push({ title, ...options })
    }
  }

  async function attending(hidden = false) {
    const { wire } = await setUp()
    FakeNotification.shown = []
    useSettingsStore().notify = true
    const stop = useAttention({ hidden: () => hidden, notification: () => FakeNotification as unknown as typeof Notification })
    return { wire, stop }
  }

  it('counts the questions in the tab title', async () => {
    const { wire, stop } = await attending()
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    await flushPromises()
    expect(document.title).toBe('(1) CandyCode')
    wire.serverEvent('permission.settled', { sessionId: 'a', askId: 'k1' })
    await flushPromises()
    expect(document.title).toBe('CandyCode')
    stop()
  })

  it('notifies a question in a session that is not on screen, not one that is', async () => {
    const { wire, stop } = await attending()
    useLayoutStore().show({ sessionIds: ['a'], foreground: 'a', narrate: false })

    wire.serverEvent('permission.asked', ask('k1', 'a'))
    wire.serverEvent('permission.asked', ask('k2', 'b'))
    await flushPromises()
    expect(FakeNotification.shown).toEqual([{ title: 'Bash is waiting for an answer', body: 'refactor-db: needs approval', tag: 'k2' }])
    stop()
  })

  it('notifies a turn that finished out of sight', async () => {
    const { wire, stop } = await attending(true)
    wire.serverEvent('session.updated', summary('b', { name: 'refactor-db', status: 'busy' }))
    await flushPromises()
    wire.serverEvent('session.updated', summary('b', { name: 'refactor-db', status: 'idle' }))
    await flushPromises()
    expect(FakeNotification.shown).toEqual([{ title: 'refactor-db finished', body: 'The turn is done.', tag: 'done:b' }])
    stop()
  })

  it('stays quiet when the viewer did not turn notifications on', async () => {
    const { wire, stop } = await attending(true)
    useSettingsStore().notify = false
    wire.serverEvent('permission.asked', ask('k1', 'a'))
    await flushPromises()
    expect(FakeNotification.shown).toEqual([])
    stop()
  })
})
