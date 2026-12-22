import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, type Router } from 'vue-router'
import App from '../App.vue'
import { SIGN_IN_CODE } from '../keys'
import { canRunClientAction, runClientAction, type ClientAction } from '../lib/clientActions'
import { createAppRouter } from '../router'
import { usePanelsStore } from '../stores/agents/panels'
import { useConnectionStore } from '../stores/connection'
import { useLayoutStore } from '../stores/layout'
import { useSettingsStore } from '../stores/settings'
import { FakeSocket, FakeTimers, helloResult } from './fakes'

/**
 * The page can do every action the server's command list may name: what a
 * command means is the server's to say, and an action nobody here offers
 * would be a dead end.
 */

/** Typed against the generated protocol, so a new action fails the type check until it is listed. */
const ACTIONS = Object.keys({
  'new-session': 1, 'find-session': 1, 'delete-session': 1, 'rename-session': 1, 'pin-session': 1, 'rewind-session': 1,
  'export-session': 1, 'share-session': 1, 'close-tab': 1, 'close-other-tabs': 1, 'copy-reply': 1,
  'pick-model': 1, 'pick-mode': 1, generate: 1, 'play-media': 1, 'change-theme': 1, 'open-settings': 1,
  'show-keys': 1, 'open-docs': 1,
} satisfies Record<ClientAction, 1>) as ClientAction[]

let app: VueWrapper
let router: Router
let socket: FakeSocket

function answer(method: string, result: unknown): void {
  for (const frame of socket.sent.filter((sent) => sent.method === method)) socket.answer(result, frame.id)
}

beforeEach(async () => {
  localStorage.clear()
  vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ ticket: 'tk', expiresInSeconds: 30 }), { headers: { 'Content-Type': 'application/json' } })))
  const pinia = createPinia()
  setActivePinia(pinia)
  const sockets: FakeSocket[] = []
  useConnectionStore().configure({
    socket: (url, protocols) => {
      sockets.push(new FakeSocket(url, protocols))
      return sockets[sockets.length - 1]!
    },
    timers: new FakeTimers(),
  }, (fn) => fn())
  router = createAppRouter(createMemoryHistory())
  await router.push('/s/s1')
  await router.isReady()
  app = mount(App, { attachTo: document.body, global: { plugins: [pinia, router], provide: { [SIGN_IN_CODE as symbol]: null } } })
  await flushPromises()
  socket = sockets[0]!
  socket.open()
  socket.answer(helloResult(), 'hello')
  await flushPromises()
  const row = { name: 's', provider: 'p', model: 'm', status: 'idle', createdAt: null, updatedAt: null, lastSeq: 1, preview: null }
  answer('session.list', { items: ['s1', 's2', 's3'].map((id) => ({ ...row, id })), nextCursor: null })
  answer('server.info', { providers: ['p', 'q'] })
  answer('session.subscribe', {
    reset: true, throughSeq: 1, pendingAsks: [],
    snapshot: {
      sessionId: 's1', status: 'idle', lastSeq: 1, pendingAsks: [], queue: [],
      messages: [{ ref: 1, id: 'a1', role: 'assistant', content: 'The answer.\n```sh\nls\n```' }, { ref: 2, id: 'a2', role: 'assistant', content: 'App: 1.0', uiOnly: true }],
    },
  })
  await flushPromises()
})

afterEach(() => {
  app.unmount()
  vi.unstubAllGlobals()
  document.body.innerHTML = ''
})

const run = (action: ClientAction, args = ''): Promise<string | null> => runClientAction(action, { args, sessionId: 's1' })

describe('what the page does for a command', () => {
  it('offers every action the protocol knows on a session\'s page', () => {
    expect(ACTIONS.filter((action) => !canRunClientAction(action))).toEqual([])
  })

  it('opens the shortcuts, the settings and the panel meant', async () => {
    await run('show-keys')
    await flushPromises()
    expect(app.find('[data-testid="help-overlay"]').exists()).toBe(true)
    await run('generate')
    expect(usePanelsStore().active).toBe('generate')
    await run('open-settings', 'compaction')
    expect(router.currentRoute.value).toMatchObject({ name: 'settings', query: { q: 'compaction' } })
    await router.push('/s/s1')
    await flushPromises()
    await run('open-settings', 'reload')
    expect(router.currentRoute.value.query, 'a command word, not a search').toEqual({})
    await flushPromises()
    expect(canRunClientAction('rename-session')).toBe(false)
  })

  it('changes the theme, by name too, and names the themes it has', async () => {
    await run('change-theme', 'tokyo-night')
    expect(useSettingsStore().theme).toBe('tokyoNight')
    await run('change-theme')
    expect(useSettingsStore().theme).toBe('auto')
    await expect(run('change-theme', 'solarized')).rejects.toThrow('dracula')
  })

  it('looks for a session in the list', async () => {
    await run('find-session', 'auth')
    await flushPromises()
    const filter = app.get<HTMLInputElement>('[data-testid="sidebar"] input[type="search"]')
    expect(filter.element.value).toBe('auth')
    expect(document.activeElement).toBe(filter.element)
  })

  it('closes this tab, or the others', async () => {
    const layout = useLayoutStore()
    layout.openTab('s2')
    layout.openTab('s3')
    await run('close-other-tabs')
    expect(layout.tabs).toEqual(['s1'])
    layout.openTab('s2')
    await run('close-tab')
    await flushPromises()
    expect(layout.tabs).toEqual(['s2'])
    expect(router.currentRoute.value.params.id).toBe('s2')
  })

  it('copies the last reply of the model, or a code block of it', async () => {
    const writeText = vi.fn(async () => {})
    vi.stubGlobal('navigator', { ...navigator, clipboard: { writeText } })
    await run('copy-reply')
    expect(writeText).toHaveBeenLastCalledWith('The answer.\n```sh\nls\n```')
    await run('copy-reply', '1')
    expect(writeText).toHaveBeenLastCalledWith('ls')
    await expect(run('copy-reply', '2')).rejects.toThrow('has 1 code blocks')
  })

  it('takes no directory for a new session where the server allows none', async () => {
    await expect(run('new-session', '/elsewhere')).rejects.toThrow('/new on its own')
    expect(socket.sent.some((frame) => frame.method === 'session.create')).toBe(false)
  })

  it('opens the lists of models and modes', async () => {
    await run('pick-mode')
    expect((document.activeElement as HTMLElement).dataset.testid).toBe('mode-select')
    await run('pick-model')
    expect((document.activeElement as HTMLElement).dataset.testid).toBe('model-picker-search')
  })
})
