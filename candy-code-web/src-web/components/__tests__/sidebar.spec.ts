import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { createMemoryHistory } from 'vue-router'
import { flush } from '../../__tests__/fakes'
import { resetWebStrings, setWebStrings } from '../../lib/i18n'
import { createAppRouter } from '../../router'
import { useSessionsStore } from '../../stores/sessions'
import { Wire } from '../grid/__tests__/harness'
import SessionSidebar from '../SessionSidebar.vue'

let router: ReturnType<typeof createAppRouter>

/** Let the pushed navigation settle. */
async function settle(): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve, 0))
}

async function mountSidebar(ids: string[], extra: Record<string, unknown> = {}) {
  await Wire.connect()
  const sessions = useSessionsStore()
  sessions.byId = Object.fromEntries(
    ids.map((id, index) => [id, { id, name: `session ${index}`, status: 'idle', open: true, updatedAt: `2026-10-17 00:00:0${ids.length - index}`, createdAt: '', permissionMode: 'default', root: '/repo', contextTokens: 0, contextWindow: 0, ...extra }]),
  )
  router = createAppRouter(createMemoryHistory())
  await router.push({ name: 'session', params: { id: ids[0] ?? 'x' } })
  await router.isReady()
  const wrapper = mount(SessionSidebar, {
    props: { activeId: ids[0] ?? null },
    global: { plugins: [router] },
  })
  return wrapper
}

beforeEach(() => {
  setActivePinia(createPinia())
})

describe('sidebar j/k (ISS-053)', () => {
  it('moves between sessions when the list itself has the keys', async () => {
    const wrapper = await mountSidebar(['s1', 's2', 's3'])
    await wrapper.find('nav').trigger('keydown', { key: 'j' })
    await settle()
    expect(router.currentRoute.value.params.id).toBe('s2')
    await wrapper.setProps({ activeId: 's2' })
    await wrapper.find('nav').trigger('keydown', { key: 'k' })
    await settle()
    expect(router.currentRoute.value.params.id).toBe('s1')
  })

  it('leaves typing in the filter box alone', async () => {
    const wrapper = await mountSidebar(['s1', 's2'])
    const input = wrapper.find('input[type="search"]')
    await input.trigger('keydown', { key: 'j' })
    await input.trigger('keydown', { key: 'k' })
    await settle()
    expect(router.currentRoute.value.params.id).toBe('s1')
  })

  it('ignores modified j/k', async () => {
    const wrapper = await mountSidebar(['s1', 's2'])
    await wrapper.find('nav').trigger('keydown', { key: 'j', ctrlKey: true })
    await wrapper.find('nav').trigger('keydown', { key: 'j', metaKey: true })
    await wrapper.find('nav').trigger('keydown', { key: 'k', shiftKey: true })
    await wrapper.find('nav').trigger('keydown', { key: 'k', altKey: true })
    await settle()
    expect(router.currentRoute.value.params.id).toBe('s1')
  })
})

describe('sidebar PR chip (C-AGT-6.e)', () => {
  it('paints the cached answer as a span with the CI dot — never a nested anchor', async () => {
    const wrapper = await mountSidebar(['s1'], {
      branch: 'feature/pr',
      pr: { number: 123, state: 'OPEN', url: 'https://github.example/o/r/pull/123', checks: 'fail' },
    })
    const chip = wrapper.find('[data-testid="session-pr"]')
    expect(chip.exists()).toBe(true)
    expect(chip.element.tagName).toBe('SPAN')
    expect(chip.text()).toContain('#123')
    expect(chip.find('.pr-dot').classes()).toContain('is-fail')
    expect(chip.attributes('title')).toContain('CI: fail')
  })

  it('stays out of the row while the watch has no cached answer', async () => {
    const wrapper = await mountSidebar(['s1'])
    expect(wrapper.find('[data-testid="session-pr"]').exists()).toBe(false)
  })
})

describe('sidebar server search (C-SES-2.c)', () => {
  it('routes the filter through session.list and paints snippet + honest spend', async () => {
    // Same shape as mountSidebar, but keeping the wire handle: the point of
    // this test is the FRAME the debounced filter sends.
    const wire = await Wire.connect()
    const sessions = useSessionsStore()
    sessions.byId = Object.fromEntries(
      ['keeper', 'quiet'].map((id, index) => [id, { id, name: `session ${index}`, status: 'idle', open: true, updatedAt: `2026-10-17 00:00:0${2 - index}`, createdAt: '', permissionMode: 'default', root: '/repo', contextTokens: 0, contextWindow: 0 }]),
    )
    router = createAppRouter(createMemoryHistory())
    await router.push({ name: 'session', params: { id: 'keeper' } })
    await router.isReady()
    const wrapper = mount(SessionSidebar, {
      props: { activeId: 'keeper' },
      global: { plugins: [router] },
    })

    await wrapper.find('input[type="search"]').setValue('octopus')
    // Real timers: the store debounces the request by 250ms, so the frame
    // only leaves the socket after that window.
    await new Promise((resolve) => setTimeout(resolve, 400))
    expect(wire.sent('session.list').at(-1)?.params).toEqual({ find: 'octopus', limit: 200, pinnedFirst: true })

    wire.answer('session.list', {
      items: [{
        id: 'keeper', name: 'session 0', status: 'idle', open: false,
        preview: 'closing thoughts for now',
        snippet: 'fell through over the [octopus] clause',
        spentUsd: 0.5, spendUnpriced: true,
        createdAt: '', updatedAt: '2026-10-17 00:00:02',
      }],
      nextCursor: null,
    })
    await flush()
    await wrapper.vm.$nextTick()

    // Server results win: 'quiet' hides even though the client index holds it,
    // because a non-empty filter shows the ranked list, not the local index.
    expect(wrapper.findAll('[data-testid="session-link"]').map((row) => row.attributes('data-session-id')))
      .toEqual(['keeper'])
    expect(wrapper.find('[data-testid="session-snippet"]').text()).toContain('[octopus]')
    expect(wrapper.find('[data-testid="session-spend"]').text()).toBe('≥$0.50')

    // Clearing the box takes the immediate no-request path back to the index.
    await wrapper.find('input[type="search"]').setValue('')
    await wrapper.vm.$nextTick()
    expect(wrapper.findAll('[data-testid="session-link"]')).toHaveLength(2)
    expect(wire.sent('session.list').filter((frame) => (frame.params as { find?: string } | undefined)?.find === 'octopus')).toHaveLength(1)
  })
})

describe('what a search says and covers', () => {
  const hit = (id: string, over: Record<string, unknown> = {}) => ({ id, name: `session ${id}`, status: 'closed', open: false, snippet: `the [${id}]`, createdAt: '', updatedAt: '2026-10-17 00:00:02', ...over })
  const listed = (wrapper: ReturnType<typeof mount>) => wrapper.findAll('[data-testid="session-link"]').map((row) => row.attributes('data-session-id'))

  async function searching(showArchived = false) {
    const wire = await Wire.connect()
    const sessions = useSessionsStore()
    sessions.byId = { live: { ...hit('live'), status: 'busy', open: true, snippet: undefined, name: 'renamed since' } as unknown as (typeof sessions.byId)[string] }
    sessions.showArchived = showArchived
    router = createAppRouter(createMemoryHistory())
    const wrapper = mount(SessionSidebar, { props: { activeId: null }, global: { plugins: [router] } })
    await wrapper.find('input[type="search"]').setValue('octopus')
    await new Promise((resolve) => setTimeout(resolve, 400))
    const queries = () => wire.sent('session.list').filter((frame) => (frame.params as { find?: string }).find === 'octopus')
    return { wire, wrapper, sessions, queries }
  }

  it('shows why a search failed, and does not call it "no matches"', async () => {
    const { wire, wrapper, queries } = await searching()
    wire.socket.fail(-32000, 'internal_error', 'the index is locked', queries()[0]!.id)
    await flush()
    await wrapper.vm.$nextTick()

    expect(wrapper.find('[data-testid="sidebar-error"]').text()).toBe('the index is locked')
    expect(wrapper.find('[data-testid="search-empty"]').exists()).toBe(false)
  })

  it('says in the language of the page that there is no connection', async () => {
    const wire = await Wire.connect()
    router = createAppRouter(createMemoryHistory())
    const wrapper = mount(SessionSidebar, { props: { activeId: null }, global: { plugins: [router] } })
    setWebStrings({ 'web.chrome.connection.lost': 'Die Verbindung zum Server ist abgebrochen' })
    try {
      const asked = () => wire.sent('session.list').filter((frame) => (frame.params as { find?: string }).find === 'octopus')
      wire.socket.drop(1006, '')
      await wrapper.find('input[type="search"]').setValue('octopus')
      await new Promise((resolve) => setTimeout(resolve, 400))
      expect(wrapper.find('[data-testid="sidebar-error"]').text()).toBe('Die Verbindung zum Server ist abgebrochen')
      expect(wrapper.find('[data-testid="search-empty"]').exists()).toBe(false)
      expect(asked()).toHaveLength(0)
    } finally {
      resetWebStrings()
    }
  })

  it('asks for the archived ones as well while they are shown, and lists them after the others', async () => {
    const { wire, wrapper, queries, sessions } = await searching(true)
    expect(queries().map((frame) => (frame.params as { archived?: boolean }).archived)).toEqual([undefined, true])
    wire.socket.answer({ items: [hit('old', { archived: true })], nextCursor: null }, queries()[1]!.id)
    wire.socket.answer({ items: [hit('live')], nextCursor: null }, queries()[0]!.id)
    await flush()
    await wrapper.vm.$nextTick()
    expect(listed(wrapper)).toEqual(['live', 'old'])

    // Hiding them again asks again, for the live ones alone.
    sessions.showArchived = false
    await new Promise((resolve) => setTimeout(resolve, 400))
    expect(queries().slice(2).map((frame) => (frame.params as { archived?: boolean }).archived)).toEqual([undefined])
  })

  it('lists the pinned hits first, an archived one and one pinned meanwhile among them', async () => {
    const { wire, wrapper, queries, sessions } = await searching(true)
    wire.socket.answer({ items: [hit('live'), hit('other')], nextCursor: null }, queries()[0]!.id)
    wire.socket.answer({ items: [hit('old', { archived: true, pinned: true })], nextCursor: null }, queries()[1]!.id)
    await flush()
    await wrapper.vm.$nextTick()
    expect(listed(wrapper)).toEqual(['old', 'live', 'other'])

    sessions.byId = { ...sessions.byId, other: { ...hit('other'), pinned: true } as unknown as (typeof sessions.byId)[string] }
    await wrapper.vm.$nextTick()
    expect(listed(wrapper)).toEqual(['other', 'old', 'live'])
  })

  it('names the branch picked when that, and not the search, leaves nothing', async () => {
    const { wire, wrapper, queries, sessions } = await searching()
    sessions.loaded = true
    sessions.byId = { ...sessions.byId, there: { ...hit('there'), branch: 'fix/walrus' } as unknown as (typeof sessions.byId)[string] }
    await wrapper.vm.$nextTick()
    await wrapper.find('[data-testid="branch-filter"]').setValue('fix/walrus')
    wire.socket.answer({ items: [hit('live')], nextCursor: null }, queries()[0]!.id)
    await flush()
    await wrapper.vm.$nextTick()
    expect(listed(wrapper)).toEqual([])
    expect(wrapper.find('[data-testid="search-empty"]').text()).toMatch(/fix\/walrus.*octopus/)

    await wrapper.find('input[type="search"]').setValue('octopus arm')
    await new Promise((resolve) => setTimeout(resolve, 400))
    wire.socket.answer({ items: [], nextCursor: null }, wire.sent('session.list').at(-1)!.id)
    await flush()
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="search-empty"]').text()).not.toContain('fix/walrus')
  })

  it('says when there are more hits than it lists, until a search has them all', async () => {
    const { wire, wrapper, queries, sessions } = await searching()
    sessions.capped = true
    wire.socket.answer({ items: [hit('live'), hit('other')], nextCursor: 'other' }, queries()[0]!.id)
    await flush()
    await wrapper.vm.$nextTick()
    const notice = wrapper.find('[data-testid="search-capped"]')
    expect(notice.attributes('role')).toBe('status')
    expect(notice.text()).toContain('2')
    expect(wrapper.find('[data-testid="sessions-capped"]').exists(), 'which is about the list, not the search').toBe(false)

    await wrapper.find('input[type="search"]').setValue('octopus arm')
    await new Promise((resolve) => setTimeout(resolve, 400))
    wire.socket.answer({ items: [hit('live')], nextCursor: null }, wire.sent('session.list').at(-1)!.id)
    await flush()
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="search-capped"]').exists()).toBe(false)
  })

  it('paints what is known of a hit by now, and drops one that was deleted', async () => {
    const { wire, wrapper, queries } = await searching()
    wire.socket.answer({ items: [hit('live'), hit('other')], nextCursor: null }, queries()[0]!.id)
    await flush()
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-session-id="live"]').text()).toContain('renamed since')
    expect(wrapper.find('[data-session-id="live"] .dot').classes()).toContain('busy')
    expect(wrapper.find('[data-session-id="live"] [data-testid="session-snippet"]').text()).toBe('the [live]')

    wire.serverEvent('session.deleted', { id: 'other' })
    await flush()
    await wrapper.vm.$nextTick()
    expect(listed(wrapper)).toEqual(['live'])
  })
})

describe('sidebar list-cap notice (M-20)', () => {
  // The store walks at most PAGE x listCap rows and raises `capped` when a
  // page budget runs out mid-walk. The index itself hides the truncation —
  // a 2001st session is invisibly nonexistent unless the sidebar says so.
  it('announces the cap loudly when the walk was truncated', async () => {
    const wrapper = await mountSidebar(['s1', 's2'])
    const sessions = useSessionsStore()
    expect(wrapper.find('[data-testid="sessions-capped"]').exists()).toBe(false)
    sessions.capped = true
    await wrapper.vm.$nextTick()
    const notice = wrapper.find('[data-testid="sessions-capped"]')
    expect(notice.exists()).toBe(true)
    expect(notice.attributes('role')).toBe('status')
    expect(notice.text()).toContain(String(sessions.listCap))
  })

  it('stays silent when the list was not capped', async () => {
    const wrapper = await mountSidebar(['s1', 's2'])
    expect(useSessionsStore().capped).toBe(false)
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="sessions-capped"]').exists()).toBe(false)
  })
})

describe('sidebar cold-load failure (F-cfe observation)', () => {
  it('names the listing refusal instead of painting a silent blank list', async () => {
    const wire = await Wire.connect()
    router = createAppRouter(createMemoryHistory())
    await router.push({ name: 'session', params: { id: 'x' } })
    await router.isReady()
    const wrapper = mount(SessionSidebar, {
      props: { activeId: null },
      global: { plugins: [router] },
    })
    // The connect-time cold listing is still in flight (Wire answers only the
    // hello). Refusing it is a cold-load failure: the store keeps `loaded`
    // false and lands the refusal in `sessions.error`. The list area must
    // voice it — an empty index beside a failed load is a silence that reads
    // as "none exist", which is exactly the observation this test retires.
    const listFrame = wire.sent('session.list')[0]
    expect(listFrame, 'the cold listing is in flight').toBeDefined()
    // Targeted by id on purpose: the handshake arms a `session.shares` read
    // alongside the listing, so `last()` would refuse the wrong flight — and
    // a refused shares listing is a swallowed best-effort by design.
    wire.socket.fail(-32001, 'unavailable', 'the host refused the cold listing', listFrame!.id)
    await flush()
    await wrapper.vm.$nextTick()
    const line = wrapper.find('[data-testid="sidebar-error"]')
    expect(line.exists(), 'the refusal reaches the sidebar error line').toBe(true)
    expect(line.text()).toContain('the host refused the cold listing')
    expect(wrapper.text(), 'no empty-state claim paints beside the failure').not.toContain('No sessions yet.')
  })
})

describe('sidebar list-region busy mark (B-81/CW-UX-A NIT-5)', () => {
  // The m21 row and the cfe alert are separate lines OUTSIDE the list region.
  // A screen reader parked on the rows needed the region itself to say
  // "working" — during a cold index AND during a server query. One predicate
  // rules both surfaces; its cold arm mirrors m21's byte-exactly.
  it('marks the list busy during a cold load and settles it once warm', async () => {
    const wrapper = await mountSidebar(['s1', 's2'])
    const sessions = useSessionsStore()
    expect(sessions.loaded).toBe(false)
    expect(sessions.error).toBe(null)
    const list = wrapper.find('[data-testid="session-list"]')
    expect(list.exists(), 'the list region carries a stable test id').toBe(true)
    expect(list.attributes('aria-busy'), 'cold index in flight reads as busy').toBe('true')
    expect(wrapper.find('[data-testid="sidebar-loading"]').exists(), 'the m21 row is untouched').toBe(true)
    sessions.loaded = true
    await wrapper.vm.$nextTick()
    expect(list.attributes('aria-busy'), 'warm index settles the busy mark').toBe('false')
    expect(wrapper.find('[data-testid="sidebar-loading"]').exists()).toBe(false)
  })

  it('marks the stale painted set busy while a server search is in flight', async () => {
    const wrapper = await mountSidebar(['s1', 's2'])
    const sessions = useSessionsStore()
    sessions.loaded = true
    await wrapper.vm.$nextTick()
    const list = wrapper.find('[data-testid="session-list"]')
    expect(list.attributes('aria-busy'), 'warm idle is not busy').toBe('false')
    // The exact NIT-5 shape: the query runs while the OLD result set stays painted.
    sessions.searching = true
    await wrapper.vm.$nextTick()
    expect(list.attributes('aria-busy'), 'an in-flight query marks the stale set busy').toBe('true')
    expect(wrapper.findAll('[data-testid="session-link"]'), 'old rows stay painted mid-search').toHaveLength(2)
    sessions.searching = false
    await wrapper.vm.$nextTick()
    expect(list.attributes('aria-busy'), 'a settled search is done, not busy').toBe('false')
  })

  it('treats a refused cold load as an error, not a spinner', async () => {
    const wrapper = await mountSidebar([])
    const sessions = useSessionsStore()
    const list = wrapper.find('[data-testid="session-list"]')
    expect(list.attributes('aria-busy'), 'cold in flight is busy before any failure lands').toBe('true')
    sessions.error = 'the host refused the cold listing'
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="sidebar-error"]').exists(), 'the cfe alert line is untouched').toBe(true)
    expect(list.attributes('aria-busy'), 'a failed load is not claimed as busy — same arm m21 uses').toBe('false')
  })

  it('is one state machine: a query in flight stays busy even past a cold failure', async () => {
    const wrapper = await mountSidebar(['s1', 's2'])
    const sessions = useSessionsStore()
    sessions.searching = true
    await wrapper.vm.$nextTick()
    const list = wrapper.find('[data-testid="session-list"]')
    expect(list.attributes('aria-busy'), 'cold + searching marks busy once').toBe('true')
    sessions.error = 'the host refused the cold listing'
    await wrapper.vm.$nextTick()
    expect(list.attributes('aria-busy'), 'the searching arm still holds it — the query really is running').toBe('true')
    sessions.searching = false
    await wrapper.vm.$nextTick()
    expect(list.attributes('aria-busy'), 'idle-and-refused: the alert voices it, busy goes false').toBe('false')
    expect(wrapper.find('[data-testid="sidebar-error"]').exists()).toBe(true)
  })
})
