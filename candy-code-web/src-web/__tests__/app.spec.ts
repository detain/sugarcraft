import { flushPromises, mount } from '@vue/test-utils'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory } from 'vue-router'
import App from '../App.vue'
import { SIGN_IN_CODE } from '../keys'
import { createAppRouter } from '../router'
import { useConnectionStore } from '../stores/connection'
import { useDraftsStore } from '../stores/drafts'
import { useLayoutStore } from '../stores/layout'
import { readPastedImages } from '../lib/paste'
import { FakeSocket, FakeTimers, helloResult } from './fakes'

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

// candy-code-web-001: the push-navigate handler trusts only the controlling
// service worker posting from this origin. Specs speak as that sender unless
// a pin is about a hostile one; happy-dom has no real SW, so the controller
// is stubbed onto navigator below and the trusted event names it as source.
const pushController = { id: 'fake-sw-controller' } as unknown as ServiceWorker

function trustedNavigateMessage(data: unknown): MessageEvent {
  return new MessageEvent('message', { data, source: pushController, origin: location.origin })
}

async function mountApp(options: { code?: string | null; fetch: (url: string, init?: RequestInit) => Promise<Response>; attach?: boolean; path?: string }) {
  // The push-navigate guard reads the controlling service worker; happy-dom
  // has none, so the fake controller above is what trustedNavigateMessage names.
  Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { controller: pushController } })
  vi.stubGlobal('fetch', vi.fn(options.fetch))
  const pinia = createPinia()
  setActivePinia(pinia)
  const sockets: FakeSocket[] = []
  useConnectionStore().configure({
    socket: (url, protocols) => {
      const socket = new FakeSocket(url, protocols)
      sockets.push(socket)
      return socket
    },
    timers: new FakeTimers(),
  }, (fn) => fn())
  const router = createAppRouter(createMemoryHistory())
  await router.push(options.path ?? '/')
  await router.isReady()
  const wrapper = mount(App, {
    global: { plugins: [pinia, router], provide: { [SIGN_IN_CODE as symbol]: options.code ?? null } },
    // Focus legs (candy-code-web-005) act on the real document, which a
    // detached wrapper is not part of — same attachTo pattern as useDialog.spec.
    ...(options.attach === true ? { attachTo: document.body } : {}),
  })
  await flushPromises()
  return { wrapper, router, sockets }
}

beforeEach(() => {
  vi.unstubAllGlobals()
})

describe('router', () => {
  it('sends unknown paths to the dashboard and opens a session by id', async () => {
    const router = createAppRouter(createMemoryHistory())
    await router.push('/no/such/page')
    expect(router.currentRoute.value.name).toBe('dashboard')
    await router.push('/s/abc')
    expect(router.currentRoute.value.name).toBe('session')
    expect(router.currentRoute.value.params.id).toBe('abc')
  })
})

describe('App', () => {
  it('signing out asks first while there is text that was not sent or saved', async () => {
    const calls: string[] = []
    const { wrapper } = await mountApp({
      fetch: async (url) => {
        calls.push(String(url).replace(/^.*\/api\//, ''))
        return json(200, { ticket: 'tk', expiresInSeconds: 30 })
      },
    })
    const confirm = vi.fn(() => false)
    vi.stubGlobal('confirm', confirm)
    useDraftsStore().put('note', 'half a thought')
    const button = () => wrapper.findAll('.topbar button').find((candidate) => candidate.text() === 'sign out')
    await button()?.trigger('click')
    await flushPromises()
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(calls).not.toContain('logout')
    expect(useDraftsStore().texts).toEqual({ note: 'half a thought' })

    confirm.mockReturnValue(true)
    await button()?.trigger('click')
    await flushPromises()
    expect(calls).toContain('logout')
    expect(useDraftsStore().unsaved).toBe(false)
  })

  it('trades a sign-in code for a cookie, then connects with a ticket', async () => {
    const calls: string[] = []
    const { wrapper, sockets } = await mountApp({
      code: 'abcdef0123456789',
      fetch: async (url, init) => {
        calls.push(`${String(url).replace(/^.*\/api\//, '')} ${init?.body ?? ''}`)
        return String(url).endsWith('/login') ? json(200, { ok: true }) : json(200, { ticket: 'tk', expiresInSeconds: 30 })
      },
    })
    expect(calls).toEqual(['login {"code":"abcdef0123456789"}', 'ticket {}'])
    expect(sockets[0]?.url).toMatch(/\/ws\?ticket=tk$/)
    sockets[0]?.open()
    sockets[0]?.answer(helloResult(), 'hello')
    await flushPromises()
    expect(wrapper.find('[data-testid="connection-status"]').text()).toContain('connected')
    expect(wrapper.find('[data-testid="dashboard"]').exists()).toBe(true)
    expect(wrapper.find('.root').text()).toBe('/repo')
  })

  it('carries the WEB-7a live region for question arrivals at the app root', async () => {
    const { wrapper } = await mountApp({ fetch: async () => json(200, { ticket: 'tk', expiresInSeconds: 30 }) })
    const region = wrapper.find('[data-testid="question-announcement"]')
    expect(region.exists()).toBe(true)
    expect(region.attributes('role')).toBe('status')
    expect(region.attributes('aria-live')).toBe('polite')
  })

  it('surfaces a skipped untyped paste at the app root instead of swallowing it (NIT web58-1)', async () => {
    const { wrapper } = await mountApp({ fetch: async () => json(200, { ticket: 'tk', expiresInSeconds: 30 }) })
    expect(wrapper.find('[data-testid="paste-notice"]').exists()).toBe(false)
    await readPastedImages({ items: [{ kind: 'file', type: '', getAsFile: () => null }] })
    await flushPromises()
    const line = wrapper.find('[data-testid="paste-notice"]')
    expect(line.exists()).toBe(true)
    expect(line.text()).toContain('skipped')
    expect(line.attributes('role')).toBe('status')
  })

  it('routes a navigate message from the push worker to the session it names (CW-6)', async () => {
    const { wrapper, router } = await mountApp({ fetch: async () => json(200, { ticket: 'tk', expiresInSeconds: 30 }) })
    expect(wrapper.exists()).toBe(true)
    window.dispatchEvent(trustedNavigateMessage({ type: 'navigate', href: '#/s/s-42_x' }))
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('session')
    expect(router.currentRoute.value.params.id).toBe('s-42_x')
  })

  it('refuses a forged or off-shape navigate message (CW-6)', async () => {
    // A message is data, not authority: even arriving through the trusted
    // sender arm, only the anchored session-route shape is allowed to drive a
    // navigation.
    const { router } = await mountApp({ fetch: async () => json(200, { ticket: 'tk', expiresInSeconds: 30 }) })
    const before = router.currentRoute.value.fullPath
    for (const data of [
      { type: 'navigate', href: 'javascript:alert(1)' },
      { type: 'navigate', href: '#/settings' },
      { type: 'navigate', href: '#/s/../etc' },
      { type: 'navigate', href: 42 },
      { type: 'other', href: '#/s/abc' },
      'not an object at all',
    ]) {
      window.dispatchEvent(trustedNavigateMessage(data))
    }
    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe(before)
  })

  it('ignores a well-shaped navigate message from any other sender or origin (candy-code-web-001)', async () => {
    // The sandboxed CanvasCard frame (model-generated HTML, opaque origin) can
    // post straight into this listener, and so can any same-page script. The
    // payload shape is belt-and-braces only: identity and origin are the arms
    // that earn a navigation, and each leg below fails one of them.
    const { router } = await mountApp({ fetch: async () => json(200, { ticket: 'tk', expiresInSeconds: 30 }) })
    const before = router.currentRoute.value.fullPath
    const shaped = { type: 'navigate', href: '#/s/stealth-42' }
    // Opaque-origin frame: wrong source AND wrong origin.
    window.dispatchEvent(new MessageEvent('message', { data: shaped, source: window, origin: 'null' }))
    // Same-origin window post: right origin, wrong source.
    window.dispatchEvent(new MessageEvent('message', { data: shaped, source: window, origin: location.origin }))
    // Controller source from a foreign origin: the arms are a conjunction.
    window.dispatchEvent(new MessageEvent('message', { data: shaped, source: pushController, origin: 'https://evil.example' }))
    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe(before)
  })

  it('stops listening once unmounted, so a dead app shell never re-routes (CW-6)', async () => {
    const { wrapper, router } = await mountApp({ fetch: async () => json(200, { ticket: 'tk', expiresInSeconds: 30 }) })
    wrapper.unmount()
    window.dispatchEvent(new MessageEvent('message', { data: { type: 'navigate', href: '#/s/gone-after-unmount' } }))
    await flushPromises()
    expect(router.currentRoute.value.name).not.toBe('session')
  })

  it('shows the sign-in form when the browser holds no session', async () => {
    const { wrapper, router } = await mountApp({ fetch: async () => json(401, { error: { kind: 'unauthorized', message: 'sign in' } }) })
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('login')
    expect(wrapper.find('[data-testid="login"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="connection-status"]').text()).toBe('signed out')
  })
})

describe('a page whose sign-in is over', () => {
  /** An app signed in on $path; `over()` ends the sign-in behind its back. */
  async function signedInAt(path: string, attach = false) {
    let known = true
    let account = 'a1'
    const { wrapper, router, sockets } = await mountApp({
      attach,
      fetch: async (url) => {
        if (String(url).endsWith('/login')) known = true
        return known ? json(200, { ok: true, ticket: 'tk', loginSecret: 'ls', expiresInSeconds: 30, account }) : json(401, { error: { kind: 'unauthorized', message: 'sign in' } })
      },
    })
    const hello = async () => {
      sockets[sockets.length - 1]?.open()
      sockets[sockets.length - 1]?.answer(helloResult(), 'hello')
      await flushPromises()
    }
    await hello()
    await router.push(path)
    await flushPromises()
    return {
      wrapper,
      router,
      hello,
      over: async (next = 'a1') => {
        known = false
        account = next
        sockets[sockets.length - 1]?.drop(1001, 'gone')
        useConnectionStore().retryNow()
        await flushPromises()
      },
      signIn: async () => {
        await wrapper.find('[data-testid="login-secret"]').setValue('the owner token')
        await wrapper.find('[data-testid="login"] form').trigger('submit')
        await flushPromises()
        await hello()
      },
    }
  }

  it('asks on the spot, keeps the page behind it as it was, and goes on there', async () => {
    const { wrapper, router, over, signIn } = await signedInAt('/s/s1', true)
    const composer = wrapper.find('[data-testid="composer-input"]').element as HTMLTextAreaElement
    composer.focus()
    await wrapper.find('[data-testid="composer-input"]').setValue('half a prompt')
    expect(wrapper.find('[data-testid="sign-in-again"]').exists()).toBe(false)

    await over()
    const dialog = wrapper.find('[data-testid="sign-in-again"]')
    expect(dialog.exists()).toBe(true)
    expect(dialog.text()).toContain('still in this page')
    expect(document.activeElement).toBe(wrapper.find('[data-testid="login-secret"]').element)
    expect(router.currentRoute.value.fullPath).toBe('/s/s1')
    const page = wrapper.find('.page')
    expect((page.element as HTMLElement).style.display).toBe('none')
    expect(page.attributes('inert')).toBeDefined()
    expect(wrapper.find('[data-testid="settings-link"]').exists()).toBe(false)

    await signIn()
    expect(wrapper.find('[data-testid="sign-in-again"]').exists()).toBe(false)
    expect(router.currentRoute.value.fullPath).toBe('/s/s1')
    expect((page.element as HTMLElement).style.display).toBe('')
    // The very element, not one made anew: attachments, open editors and cards live in what is mounted.
    expect(wrapper.find('[data-testid="composer-input"]').element).toBe(composer)
    expect(composer.value).toBe('half a prompt')
    expect(document.activeElement).toBe(composer)
    wrapper.unmount()
  })

  it('is left for the dashboard, mounted anew, when somebody else signs in', async () => {
    const { wrapper, router, over, signIn } = await signedInAt('/s/s1')
    await wrapper.find('[data-testid="composer-input"]').setValue('half a prompt')
    const page = wrapper.find('.page').element
    await over('b2')
    await signIn()
    expect(router.currentRoute.value.name).toBe('dashboard')
    expect(wrapper.find('.page').element).not.toBe(page)
    expect(useLayoutStore().draft('s1')).toBe('')
  })

  it('can be cleared instead', async () => {
    const { wrapper, router, over } = await signedInAt('/s/s1')
    await wrapper.find('[data-testid="composer-input"]').setValue('half a prompt')
    await over()
    await wrapper.find('[data-testid="sign-in-forget"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.name).toBe('login')
    expect(wrapper.find('[data-testid="sign-in-again"]').exists()).toBe(false)
    expect(useLayoutStore().draft('s1')).toBe('')
  })

  it('opened by an address before any sign-in shows that address after it', async () => {
    let known = false
    const { wrapper, router } = await mountApp({
      path: '/s/s1',
      fetch: async (url) => {
        if (String(url).endsWith('/login')) known = true
        return known ? json(200, { ok: true, ticket: 'tk', expiresInSeconds: 30, account: 'a1' }) : json(401, { error: { kind: 'unauthorized', message: 'sign in' } })
      },
    })
    expect(router.currentRoute.value.name).toBe('login')
    await wrapper.find('[data-testid="login-secret"]').setValue('the owner token')
    await wrapper.find('[data-testid="login"] form').trigger('submit')
    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe('/s/s1')
  })
})

describe('session drawer shell (F-m39 / UX-A F4)', () => {
  const signedIn = { fetch: async () => json(200, { ticket: 'tk', expiresInSeconds: 30 }) }

  it('puts a click-to-close scrim over the content while the drawer is open', async () => {
    const { wrapper } = await mountApp(signedIn)
    const layout = useLayoutStore()
    expect(wrapper.find('[data-testid="drawer-scrim"]').exists()).toBe(false)
    layout.toggleSidebar(true)
    await flushPromises()
    const scrim = wrapper.find('[data-testid="drawer-scrim"]')
    expect(scrim.exists()).toBe(true)
    // Presentational catcher: the accessible closes stay the ☰ button and Escape.
    expect(scrim.attributes('aria-hidden')).toBe('true')
    await scrim.trigger('click')
    expect(layout.sidebarOpen).toBe(false)
    expect(wrapper.find('[data-testid="drawer-scrim"]').exists()).toBe(false)
  })

  it('closes the drawer on Escape, on the window like the approvals drawer answers it', async () => {
    await mountApp(signedIn)
    const layout = useLayoutStore()
    layout.toggleSidebar(true)
    await flushPromises()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    expect(layout.sidebarOpen).toBe(false)
  })

  it('leaves the drawer alone when Escape was consumed or belongs to a layer above it', async () => {
    await mountApp(signedIn)
    const layout = useLayoutStore()
    layout.toggleSidebar(true)
    await flushPromises()
    // An overlay in front answers the key first: help/About/spine dialogs
    // preventDefault during dispatch (a flag set before dispatchEvent is
    // reset by the dispatch algorithm itself), so imitate them with a capture
    // listener — the exact phase the help chord runs in. The key rides from
    // the body like a real one: a window-TARGETED event fires every window
    // listener in registration order regardless of phase, hiding the ordering.
    const swallow = (event: Event) => event.preventDefault()
    window.addEventListener('keydown', swallow, true)
    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
    window.removeEventListener('keydown', swallow, true)
    expect(layout.sidebarOpen).toBe(true)
    // The sidebar's own inner surfaces — share dialog [role=dialog], row menu
    // [role=menu] — own their Escape legs; closing the drawer on top of them
    // would be a double-close. Cancelable but NOT prevented here: this leg
    // alone must discriminate the role guard. The host rides document.body,
    // not the (by default detached) wrapper — the key must really reach window.
    const host = document.createElement('div')
    host.setAttribute('role', 'dialog')
    const inner = document.createElement('button')
    host.append(inner)
    document.body.append(host)
    const innerKey = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })
    inner.dispatchEvent(innerKey)
    expect(innerKey.defaultPrevented).toBe(false)
    expect(layout.sidebarOpen).toBe(true)
    host.remove()
    // With nothing in front, the plain key does land — the guards are selective, not blanket.
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    expect(layout.sidebarOpen).toBe(false)
  })

  it('is inert while the drawer is closed and answers to its unmount, dead shell never closing later state', async () => {
    const { wrapper } = await mountApp(signedIn)
    const layout = useLayoutStore()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    expect(layout.sidebarOpen).toBe(false)
    layout.toggleSidebar(true)
    await flushPromises()
    wrapper.unmount()
    // The window listener must not survive the shell: a later drawer from a
    // remounted app is not this instance's to close.
    layout.toggleSidebar(true)
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    expect(layout.sidebarOpen).toBe(true)
  })
})

/**
 * candy-code-web-005: the closed mobile drawer used to be only translated
 * off-canvas — every stop inside it stayed focusable, clickable and read by
 * assistive tech. The cure is three-armed: the media block carries
 * visibility hidden/visible, App.vue binds `inert` on the sidebar while it is
 * off-canvas, and the ☰ control exposes the disclosure state
 * (aria-expanded + aria-controls) with the focus move/return the dialog spine
 * runs for the approvals drawer.
 */
describe('closed drawer drops the off-canvas stops (candy-code-web-005)', () => {
  const signedIn = { fetch: async () => json(200, { ticket: 'tk', expiresInSeconds: 30 }) }

  function setViewport(width: number): void {
    Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: width })
  }

  afterEach(() => {
    setViewport(1024)
  })

  it('the mobile media block keeps its visibility arms (source-shape pin)', () => {
    // Scoped SFC styles never apply under happy-dom, so the CSS half is
    // pinned where it is written — the dialogLayerRoster/focusRing discipline.
    const source = readFileSync(resolve(process.cwd(), 'src-web/App.vue'), 'utf8')
    const media = source.slice(source.indexOf('@media (max-width: 760px)'))
    const side = /\.side\s*\{([^}]*)\}/.exec(media)
    if (side?.[1] === undefined) throw new Error('the .side rule is gone from the 760px block — the pin must go red, not vacuous')
    // Match the DECLARATION (semicolon-anchored), not the prose: the rule's
    // own comment cites `visibility: hidden`, so a bare substring check
    // survives deleting the arm — measured by mutation on 2026-12-17.
    expect(side[1], '.side hides off-canvas').toMatch(/visibility:\s*hidden\s*;/)
    expect(side[1]).toContain('translateX(-100%)')
    const open = /\.drawer-open \.side\s*\{([^}]*)\}/.exec(media)
    if (open?.[1] === undefined) throw new Error('the .drawer-open .side rule is gone — the pin must go red, not vacuous')
    expect(open[1], 'the open drawer shows again').toMatch(/visibility:\s*visible\s*;/)
  })

  it('inerts the closed sidebar and carries the disclosure state on the ☰ control at drawer widths', async () => {
    setViewport(500)
    const { wrapper } = await mountApp({ ...signedIn, attach: true })
    const menu = wrapper.get('[data-testid="menu-button"]')
    const sidebar = wrapper.get('#session-sidebar')
    expect(menu.attributes('aria-expanded')).toBe('false')
    expect(menu.attributes('aria-controls')).toBe('session-sidebar')
    // Vue renders the boolean attr as the empty string when set.
    expect(sidebar.attributes('inert')).toBe('')
    // A direct focus attempt on a stop inside the inert subtree is refused
    // (happy-dom honors inert for focus): the off-canvas stops are dropped.
    const filter = sidebar.element.querySelector<HTMLInputElement>('input[type="search"]')
    if (filter === null) throw new Error('the sidebar filter input vanished — the pin must go red, not vacuous')
    filter.focus()
    expect(document.activeElement).not.toBe(filter)
    wrapper.unmount()
  })

  it('open moves focus into the drawer and Escape returns it to the ☰ control', async () => {
    setViewport(500)
    const { wrapper } = await mountApp({ ...signedIn, attach: true })
    const layout = useLayoutStore()
    const menu = wrapper.get('[data-testid="menu-button"]')
    const sidebar = wrapper.get('#session-sidebar')
    layout.toggleSidebar(true)
    await flushPromises()
    expect(menu.attributes('aria-expanded')).toBe('true')
    expect(sidebar.attributes('inert')).toBeUndefined()
    expect(sidebar.element.contains(document.activeElement)).toBe(true)
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await flushPromises()
    expect(menu.attributes('aria-expanded')).toBe('false')
    expect(document.activeElement).toBe(menu.element)
    expect(sidebar.attributes('inert')).toBe('')
    wrapper.unmount()
  })

  it('never inerts the sidebar at desktop widths, where it is a static column', async () => {
    setViewport(1200)
    const { wrapper } = await mountApp({ ...signedIn, attach: true })
    // sidebarOpen is false by default here too — inert must track the
    // off-canvas STATE, not the open flag alone.
    expect(wrapper.get('#session-sidebar').attributes('inert')).toBeUndefined()
    wrapper.unmount()
  })
})
