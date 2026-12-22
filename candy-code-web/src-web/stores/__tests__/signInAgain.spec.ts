import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { FakeSocket, FakeTimers, flush, helloResult } from '../../__tests__/fakes'
import { clearLoginSecret, SECRET_KEY, storedLoginSecret } from '../../protocol/auth'
import { useConnectionStore } from '../connection'
import { useDraftsStore } from '../drafts'
import { useLayoutStore } from '../layout'
import { dropCacheScope, SCOPE_POINTER } from '../storage'

/**
 * A page that the server let in and then refuses: who comes back to it finds
 * the text that was not sent, and somebody else finds nothing, and deletes
 * nothing.
 */

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

/** A server that knows one sign-in at a time. */
class FakeServer {
  account = 'a1'
  secret: string | null = null
  minted = 0
  readonly calls: string[] = []
  /** What the page presented, URLs and bodies: a secret belongs into neither. */
  readonly seen: string[] = []

  fetch = async (url: string, init?: RequestInit): Promise<Response> => {
    const path = String(url).replace(/^.*\/api\//, '')
    this.calls.push(path)
    this.seen.push(String(url), String(init?.body ?? ''))
    if (path === 'login') {
      if (JSON.parse(String(init?.body)).code === 'spent') return json(401, { error: { kind: 'unauthorized', message: 'no' } })
      this.secret = `secret-${++this.minted}`
      return json(200, { ok: true, loginSecret: this.secret, account: this.account })
    }
    const presented = (init?.headers as Record<string, string>)['X-Candy-Code-Auth']
    if (this.secret === null || presented !== this.secret) return json(401, { error: { kind: 'unauthorized', message: 'sign in' } })
    return json(200, { ticket: 'tk', expiresInSeconds: 30, account: this.account })
  }
}

let server: FakeServer
let timers: FakeTimers
let sockets: FakeSocket[]

function page(): ReturnType<typeof useConnectionStore> {
  setActivePinia(createPinia())
  timers = new FakeTimers()
  sockets = []
  const connection = useConnectionStore()
  connection.configure({
    socket: (url, protocols) => {
      const socket = new FakeSocket(url, protocols)
      sockets.push(socket)
      return socket
    },
    timers,
  }, (fn) => fn())
  return connection
}

/** A page that shares nothing with the ones before but what the browser stores. */
function newTab(): ReturnType<typeof useConnectionStore> {
  const stored = Object.entries(localStorage)
  dropCacheScope()
  localStorage.clear()
  for (const [key, value] of stored) localStorage.setItem(key, String(value))
  return page()
}

async function shakeHands(): Promise<void> {
  await flush()
  const socket = sockets[sockets.length - 1]
  socket?.open()
  socket?.answer(helloResult(), 'hello')
  await flush()
}

/** The server restarts: the socket drops, and the page asks for its next ticket. */
async function restart(): Promise<void> {
  sockets[sockets.length - 1]?.drop(1001, 'server shutting down')
  timers.advance(2_000)
  await flush()
}

function type(): void {
  useLayoutStore().setDraft('s1', 'half a prompt')
  useLayoutStore().persistDrafts()
  useDraftsStore().put('note', 'half a note')
}

function typed(): string[] {
  return [useLayoutStore().draft('s1'), useDraftsStore().texts.note ?? '']
}

beforeEach(() => {
  dropCacheScope()
  localStorage.clear()
  clearLoginSecret()
  server = new FakeServer()
  vi.stubGlobal('fetch', vi.fn(server.fetch))
})

describe('a restarted server', () => {
  it('that still knows the sign-in is joined again without asking, with the text kept', async () => {
    const connection = page()
    await connection.signIn({ code: 'good' })
    await shakeHands()
    type()

    await restart()
    expect(connection.signInAgain).toBe(false)
    await shakeHands()
    expect(connection.status).toBe('connected')
    expect(connection.takeovers).toBe(0)
    expect(typed()).toEqual(['half a prompt', 'half a note'])
    expect(server.calls.filter((call) => call === 'login')).toHaveLength(1)
  })

  it('that does not is signed in to on the spot, and the same operator finds the text', async () => {
    const connection = page()
    await connection.signIn({ code: 'good' })
    await shakeHands()
    type()

    server.secret = null
    await restart()
    expect(connection.status).toBe('signed-out')
    expect(connection.signInAgain).toBe(true)
    expect(storedLoginSecret()).toBeNull()

    await connection.signIn({ token: 'the owner token' })
    await shakeHands()
    expect(connection.status).toBe('connected')
    expect(connection.signInAgain).toBe(false)
    expect(connection.takeovers).toBe(0)
    expect(typed()).toEqual(['half a prompt', 'half a note'])
  })

  it('that is somebody else\'s hides what the last one typed, and shows it when that one is back', async () => {
    const connection = page()
    await connection.signIn({ code: 'good' })
    await shakeHands()
    type()

    server.secret = null
    server.account = 'b2'
    await restart()
    await connection.signIn({ code: 'good' })
    await shakeHands()
    expect(typed()).toEqual(['', ''])
    expect(connection.takeovers).toBe(1)
    useLayoutStore().setDraft('s1', 'of the other')
    useDraftsStore().put('note', 'of the other')

    server.secret = null
    server.account = 'a1'
    await restart()
    await connection.signIn({ code: 'good' })
    expect(typed()).toEqual(['half a prompt', 'half a note'])
  })

  it('that names no account gets a page that starts from nothing', async () => {
    const connection = page()
    await connection.signIn({ code: 'good' })
    await shakeHands()
    type()

    server.secret = null
    server.account = ''
    await restart()
    await connection.signIn({ code: 'good' })
    expect(typed()).toEqual(['', ''])
  })
})

describe('a sign-in link', () => {
  it('opened while signed in changes nothing of what is there', async () => {
    const first = page()
    await first.signIn({ code: 'good' })
    await shakeHands()
    type()

    const second = page()
    await second.signIn({ code: 'good' })
    await shakeHands()
    expect(useLayoutStore().draft('s1')).toBe('half a prompt')
  })

  it('opened when the last sign-in is over shows the same operator what is stored, and nobody else', async () => {
    const first = page()
    await first.signIn({ code: 'good' })
    await shakeHands()
    type()
    server.secret = null

    server.account = 'b2'
    await newTab().signIn({ code: 'good' })
    expect(useLayoutStore().draft('s1')).toBe('')

    server.account = 'a1'
    const third = newTab()
    expect(useLayoutStore().draft('s1')).toBe('')
    await third.signIn({ code: 'good' })
    expect(useLayoutStore().draft('s1')).toBe('half a prompt')
  })

  it('that was used before does not sign out the browser it signed in', async () => {
    const first = page()
    await first.signIn({ code: 'good' })
    const held = storedLoginSecret()

    const second = page()
    await expect(second.signIn({ code: 'spent' })).rejects.toThrow()
    expect(storedLoginSecret()).toBe(held)
    second.start()
    await shakeHands()
    expect(second.status).toBe('connected')
  })
})

describe('another tab of the browser', () => {
  /** What the browser tells this tab about a key the other one changed. */
  function changed(key: string): void {
    window.dispatchEvent(new StorageEvent('storage', { key, newValue: localStorage.getItem(key) }))
  }

  it('that signed in again takes this page along', async () => {
    const connection = page()
    await connection.signIn({ code: 'good' })
    await shakeHands()
    useDraftsStore().put('note', 'half a note')
    server.secret = null
    await restart()

    server.secret = 'from the other tab'
    localStorage.setItem(SECRET_KEY, 'from the other tab')
    changed(SECRET_KEY)
    await shakeHands()
    expect(connection.status).toBe('connected')
    expect(connection.signInAgain).toBe(false)
    expect(useDraftsStore().texts.note).toBe('half a note')
  })

  it('that signed in while this page was connected ends its sign-in, and takes it along whichever word comes first', async () => {
    for (const socketFirst of [true, false]) {
      const connection = page()
      await connection.signIn({ code: 'good' })
      await shakeHands()
      const before = connection.signIns
      useDraftsStore().put('note', 'half a note')

      server.secret = 'from the other tab'
      if (socketFirst) sockets[0]?.drop(4001, 'this browser signed in again')
      localStorage.setItem(SECRET_KEY, 'from the other tab')
      changed(SECRET_KEY)
      if (!socketFirst) sockets[0]?.drop(4001, 'this browser signed in again')
      await shakeHands()

      expect(sockets).toHaveLength(2)
      expect(connection.status).toBe('connected')
      expect(connection.signInAgain).toBe(false)
      expect(connection.signIns).toBe(before + 1)
      expect(useDraftsStore().texts.note).toBe('half a note')
    }
  })

  it('that signs in while this page asks for a ticket does not lose its new sign-in to the refusal', async () => {
    const connection = page()
    await connection.signIn({ code: 'good' })
    await shakeHands()
    server.secret = 'from the other tab'
    const asked = server.fetch
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      const answer = await asked(url, init)
      localStorage.setItem(SECRET_KEY, 'from the other tab')
      return answer
    }))
    await restart()
    await shakeHands()
    expect(storedLoginSecret()).toBe('from the other tab')
    expect(connection.status).toBe('connected')
  })

  it('that signed out leaves nothing here, whichever word of it comes first', async () => {
    for (const socketFirst of [true, false]) {
      const connection = page()
      await connection.signIn({ code: 'good' })
      await shakeHands()
      type()

      server.secret = null
      if (socketFirst) sockets[0]?.drop(4001, 'signed out')
      // The other tab sweeps the storage; this one hears of it only through events.
      const erased = useDraftsStore().texts.note
      dropCacheScope()
      useDraftsStore().put('note', erased ?? '')
      changed(SCOPE_POINTER)
      if (!socketFirst) sockets[0]?.drop(4001, 'signed out')

      expect(connection.status).toBe('signed-out')
      expect(connection.signInAgain).toBe(false)
      expect(typed()).toEqual(['', ''])
    }
  })
})

it('no address, body or stored value but the one made for it holds the login secret', async () => {
  const connection = page()
  await connection.signIn({ code: 'good' })
  await shakeHands()
  type()
  await restart()
  await shakeHands()

  const secret = storedLoginSecret() ?? 'none'
  expect([...server.seen, ...sockets.map((socket) => socket.url), ...sockets.flatMap((socket) => socket.sent.map((frame) => JSON.stringify(frame)))].join('\n')).not.toContain(secret)
  expect(Object.entries(localStorage).filter(([, value]) => String(value).includes(secret)).map(([key]) => key)).toEqual([SECRET_KEY])
})
