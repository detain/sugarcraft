import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flush } from '../../__tests__/fakes'

/**
 * What a page sent and heard nothing about is known to the page after it, and
 * to the tab beside it: neither asks the server to do it twice, and neither
 * loses it.
 */

const RealChannel = globalThis.BroadcastChannel
let channels: BroadcastChannel[] = []

beforeEach(() => {
  globalThis.localStorage?.clear()
  globalThis.BroadcastChannel = class extends RealChannel {
    constructor(name: string) {
      super(name)
      channels.push(this)
    }
  }
})

afterEach(() => {
  gone()
  globalThis.BroadcastChannel = RealChannel
})

/** The pages there are so far are closed. */
function gone(): void {
  for (const channel of channels) channel.close()
  channels = []
}

const IDLE = { reset: true, throughSeq: 0, pendingAsks: [], snapshot: { sessionId: 's1', status: 'idle', lastSeq: 0, pendingAsks: [], queue: [], messages: [] } }

/** A page of its own, with modules of its own, let in as $account and following s1. */
async function open(account = 'a0a0a0a0', subscription: Record<string, unknown> = IDLE) {
  vi.resetModules()
  setActivePinia(createPinia())
  const storage = await import('../storage')
  const { Wire } = await import('../../components/grid/__tests__/harness')
  const { useLayoutStore } = await import('../layout')
  const { useSessionStore } = await import('../session')
  storage.enterCacheScope(account)
  const wire = await Wire.connect()
  const session = useSessionStore('s1')
  const layout = useLayoutStore()
  const subscribed = session.subscribe()
  wire.answer('session.subscribe', subscription)
  await subscribed
  await flush()
  return {
    wire,
    session,
    layout,
    storage,
    /** What Enter does. */
    async send(text: string, files: never[] = []) {
      layout.setDraft('s1', text)
      layout.persistDrafts()
      const answer = session.send(text.trim(), 'steer', files, [], text)
      answer.catch(() => {})
      await flush()
      return { answer, key: (wire.sent('session.send').at(-1)?.params as Record<string, unknown>).idempotencyKey as string }
    },
    asked: () => wire.sent('session.received').map((frame) => (frame.params as { keys: string[] }).keys),
  }
}

type Page = Awaited<ReturnType<typeof open>>

/** The page asks other tabs first, which takes a moment. */
const asks = (page: Page, times = 1) => vi.waitFor(() => expect(page.asked()).toHaveLength(times), { timeout: 5_000 })

function sends(): Record<string, unknown> {
  return JSON.parse(globalThis.localStorage?.getItem('candy-code-web:a0a0a0a0/sends') ?? '{}') as Record<string, unknown>
}

const nothing = { stored: [], held: [], interrupted: false }

describe('a page loaded anew before the look-up', () => {
  it('takes a message that arrived out of the box, and keeps what was typed after it', async () => {
    const before = await open()
    const { key } = await before.send('hello ')
    before.layout.setDraft('s1', 'hello and then this')
    before.layout.persistDrafts()
    gone()

    const after = await open()
    expect(after.layout.draft('s1')).toBe('hello and then this')
    await asks(after)
    expect(after.asked()).toEqual([[key]])
    after.wire.answer('session.received', { ...nothing, stored: [key] })
    await flush()
    expect(after.layout.draft('s1').trim()).toBe('and then this')
    expect(after.session.sendNotice).toBeNull()
    expect(sends()).toEqual({})
    expect(after.wire.sent('session.send')).toHaveLength(0)
    gone()
    expect((await open()).layout.draft('s1').trim()).toBe('and then this')
  })

  it('says so when the turn of a command that arrived was cut off', async () => {
    const { key } = await (await open()).send('!make all')
    gone()
    const after = await open()
    await asks(after)
    after.wire.answer('session.received', { ...nothing, stored: [key], interrupted: true })
    await flush()
    expect(after.layout.draft('s1')).toBe('')
    expect(after.session.sendNotice).toContain('cut off')
    expect(after.wire.sent('session.send')).toHaveLength(0)
  })

  it('leaves one that never arrived in the box, with what was typed after it, and says so', async () => {
    const before = await open()
    await before.send('hello', [{ name: 'a.png', mime: 'image/png', data: 'AAAA' }] as never)
    before.layout.setDraft('s1', 'hello\nand then this')
    before.layout.persistDrafts()
    gone()
    const after = await open()
    await asks(after)
    after.wire.answer('session.received', nothing)
    await flush()
    expect(after.layout.draft('s1')).toBe('hello\nand then this')
    expect(after.session.sendNotice).toMatch(/never got this message.*added again/)
    expect(after.wire.sent('session.send')).toHaveLength(0)
    expect(sends()).toEqual({})
  })

  it('puts one back whose text the box had not stored, or not in full', async () => {
    const before = await open()
    before.layout.setDraft('s1', 'see [Pasted text #1]')
    before.layout.persistDrafts()
    void before.session.send('see all of it', 'steer', [], [], 'see [Pasted text #1]').catch(() => {})
    void before.session.send('from a tile', 'steer').catch(() => {})
    await flush()
    gone()
    const after = await open()
    await asks(after)
    after.wire.answer('session.received', nothing)
    await flush()
    expect(after.layout.draft('s1')).toBe('see all of it\n\nfrom a tile')
  })

  it('knows of messages that waited behind a turn, and of those taken out of the queue by hand', async () => {
    const before = await open()
    for (const [text, queueId] of [['one', 'q1'], ['two', 'q2']] as const) {
      const { answer } = await before.send(text)
      before.wire.answer('session.send', { admitted: 'queued', queuePosition: 1, queueId })
      await answer
      before.layout.setDraft('s1', '')
      before.layout.persistDrafts()
      before.wire.event('s1', 'turn.queued', { queueId, text, position: 1 })
    }
    before.wire.event('s1', 'turn.dequeued', { queueId: 'q1', reason: 'removed' })
    before.layout.setDraft('s1', 'two of them')
    before.layout.persistDrafts()
    const key = Object.keys(sends())[0]
    gone()

    const after = await open()
    await asks(after)
    expect(after.asked()).toEqual([[key]])
    after.wire.answer('session.received', { ...nothing, held: [key] })
    await flush()
    expect(after.layout.draft('s1')).toBe('two of them')
    gone()

    const later = await open()
    await asks(later)
    later.wire.answer('session.received', nothing)
    await flush()
    expect(later.layout.draft('s1')).toBe('two of them\n\ntwo')
    expect(later.session.sendNotice).toContain('message box: 1.')
  })

  it('asks before Enter sends the same text again, also when it could not ask at first', async () => {
    const { key } = await (await open()).send('hello')
    gone()
    const after = await open()
    await asks(after)
    after.wire.socket.fail(-32603, 'workspace_failed', 'gone')
    await flush()
    expect(after.session.sendNotice).toContain('may or may not have been done')
    expect(after.layout.draft('s1')).toBe('hello')

    const again = after.session.send('hello', 'steer', [], [], 'hello')
    await asks(after, 2)
    after.wire.answer('session.received', { ...nothing, stored: [key] })
    await expect(again).resolves.toEqual({ admitted: 'pending' })
    expect(after.session.sendNotice).toContain('already has the message “hello”')
    expect(after.wire.sent('session.send')).toHaveLength(0)

    const third = after.session.send('hello')
    await flush()
    expect(after.wire.sent('session.send')).toHaveLength(1)
    after.wire.answer('session.send', { admitted: 'started' })
    await third
    expect(sends()).toEqual({})
  })

  it('does not say that the text is in the box when another one is', async () => {
    await (await open()).send('hello')
    gone()
    const after = await open()
    after.layout.setDraft('s1', 'something else, no hello')
    await asks(after)
    after.wire.socket.fail(-32603, 'internal', 'it broke')
    await flush()
    expect(after.session.sendNotice).toContain('may or may not have been done')
    expect(after.session.sendNotice).not.toContain('in the box')
  })

  it('sends it once more by hand when it never arrived', async () => {
    const { key } = await (await open()).send('hello')
    gone()
    const after = await open()
    const again = after.session.send('hello', 'steer', [], [], 'hello')
    await asks(after)
    after.wire.answer('session.received', nothing)
    await flush()
    expect(after.session.sendNotice).toBeNull()
    expect((after.wire.sent('session.send').at(-1)?.params as Record<string, unknown>).idempotencyKey).not.toBe(key)
    after.wire.answer('session.send', { admitted: 'started' })
    await again
  })

  it('asks nothing when the answer came, was a refusal, or is about a deleted session', async () => {
    const before = await open()
    const first = await before.send('one')
    before.wire.answer('session.send', { admitted: 'started' })
    await first.answer
    const second = await before.send('two')
    before.wire.socket.fail(-32009, 'refused', 'no')
    await expect(second.answer).rejects.toThrow('no')
    expect(sends()).toEqual({})
    await before.send('three')
    expect(Object.keys(sends())).toHaveLength(1)
    before.layout.forget('s1')
    expect(sends()).toEqual({})
  })

  it('is not kept from sending by a server too old to be asked, and says once that nobody knows', async () => {
    await (await open()).send('hello')
    gone()
    const after = await open()
    after.layout.setDraft('s1', 'something else')
    await asks(after)
    after.wire.socket.fail(-32601, 'method_not_found', 'unknown method')
    await flush()
    expect(after.session.sendNotice).toMatch(/may or may not have been done.*back in the box, and Enter sends it/)
    expect(after.layout.draft('s1')).toBe('something else\n\nhello')
    expect(sends()).toEqual({})
    const again = after.session.send('hello', 'steer', [], [], 'hello')
    await flush()
    expect(after.wire.sent('session.send')).toHaveLength(1)
    after.wire.answer('session.send', { admitted: 'started' })
    await again
    expect(after.asked()).toHaveLength(1)
  })

  it('does not send at once what it only now learns nobody can tell about', async () => {
    await (await open()).send('hello')
    gone()
    const after = await open()
    const again = after.session.send('hello', 'steer', [], [], 'hello')
    again.catch(() => {})
    await asks(after)
    after.wire.socket.fail(-32601, 'method_not_found', 'unknown method')
    await expect(again).rejects.toMatchObject({ kind: 'outcome_unknown' })
    expect(after.wire.sent('session.send')).toHaveLength(0)
  })

  it('does not say that Enter sends it while the server fails to look it up', async () => {
    await (await open()).send('hello')
    gone()
    const after = await open()
    await asks(after)
    after.wire.socket.fail(-32603, 'internal', 'it broke')
    await flush()
    for (const asked of [2, 3]) {
      const again = after.session.send('hello', 'steer', [], [], 'hello')
      again.catch(() => {})
      await asks(after, asked)
      after.wire.socket.fail(-32603, 'internal', 'it broke')
      await expect(again).rejects.toThrow(/may or may not have been done(?!.*Enter sends it)/)
    }
    expect(after.wire.sent('session.send')).toHaveLength(0)

    const sent = after.session.send('hello', 'steer', [], [], 'hello')
    await asks(after, 4)
    after.wire.answer('session.received', nothing)
    await vi.waitFor(() => expect(after.wire.sent('session.send')).toHaveLength(1))
    after.wire.answer('session.send', { admitted: 'started' })
    await sent
  })

  it('lets go of what was sent to a session nobody opens any more', async () => {
    const page = await open()
    const old = { key: 'k', sessionId: 'deleted', text: 'x', box: 'x', files: false, at: Date.now() - 31 * 24 * 60 * 60 * 1000 }
    page.storage.writeJson('sends', { k: old, m: { ...old, key: 'm', at: Date.now() } })
    const { key } = await page.send('hello')
    expect(Object.keys(sends())).toEqual(['m', key])
  })

  it('says once that this browser stores nothing', async () => {
    const page = await open()
    const real = globalThis.localStorage
    vi.stubGlobal('localStorage', { getItem: (name: string) => real.getItem(name), setItem: () => { throw new Error('full') }, removeItem: () => {} })
    try {
      for (const expected of [true, false]) {
        const { answer } = await page.send('hello')
        expect(page.session.sendNotice?.includes('storage is full') === true).toBe(expected)
        page.wire.answer('session.send', { admitted: 'started' })
        await answer
      }
    } finally {
      vi.unstubAllGlobals()
    }
  })

  it('says it cannot tell about one the server has forgotten by now', async () => {
    await (await open()).send('hello')
    gone()
    const now = Date.now()
    const later = vi.spyOn(Date, 'now').mockReturnValue(now + 8 * 24 * 60 * 60 * 1000)
    const after = await open()
    await asks(after)
    after.wire.answer('session.received', nothing)
    await flush()
    later.mockRestore()
    expect(after.session.sendNotice).toContain('may or may not have been done')
    expect(after.layout.draft('s1')).toBe('hello')
  })

  it('belongs to who sent it, and goes with a sign-out', async () => {
    const before = await open()
    await before.send('mine')
    gone()
    const other = await open('b1b1b1b1')
    await new Promise((resolve) => setTimeout(resolve, 400))
    expect(other.asked()).toEqual([])
    gone()
    const back = await open()
    await asks(back)
    back.storage.dropCacheScope()
    expect(sends()).toEqual({})
  })
})

describe('a message that arrived, sent again by hand', () => {
  const picture = { name: 'a.png', mime: 'image/png', data: 'AAAA' } as never

  /** Sent with $files, and nobody could say what became of it. */
  async function unheard(files: never[]) {
    const page = await open()
    const { answer, key } = await page.send('fix this', files)
    page.wire.socket.fail(-32603, 'host_timeout', 'late')
    await flush()
    page.wire.socket.fail(-32603, 'workspace_failed', 'gone')
    await expect(answer).rejects.toMatchObject({ kind: 'host_timeout' })
    return { page, key }
  }

  it('leaves a picture that was added since where it is, and says that it was not sent', async () => {
    const { page, key } = await unheard([])
    const again = page.session.send('fix this', 'steer', [picture], [], 'fix this')
    again.catch(() => {})
    await asks(page, 2)
    page.wire.answer('session.received', { ...nothing, stored: [key] })
    await expect(again).rejects.toMatchObject({ kind: 'files_not_sent', message: expect.stringContaining('still here') })
    expect(page.session.sendNotice).toContain('It is in the conversation')
    expect(page.wire.sent('session.send')).toHaveLength(1)
    expect(page.layout.draft('s1')).toBe('')
  })

  it('counts a picture as sent that went with it', async () => {
    const { page, key } = await unheard([picture])
    const again = page.session.send('fix this', 'steer', [picture], [], 'fix this')
    await asks(page, 2)
    page.wire.answer('session.received', { ...nothing, stored: [key] })
    await expect(again).resolves.toEqual({ admitted: 'pending' })
  })

  it('says of one that waits behind a turn that it waits', async () => {
    const { page, key } = await unheard([])
    const again = page.session.send('fix this', 'steer', [], [], 'fix this')
    await asks(page, 2)
    page.wire.answer('session.received', { ...nothing, held: [key] })
    await again
    expect(page.session.sendNotice).toContain('It waits for its turn')
    expect(page.session.sendNotice).not.toContain('in the conversation')
  })
})

describe('another tab', () => {
  it('leaves a message alone that is on its way from the first, and does not send it as well', async () => {
    const first = await open()
    const { answer, key } = await first.send('hello')
    const second = await open()
    await new Promise((resolve) => setTimeout(resolve, 400))
    expect(second.asked()).toEqual([])
    expect(second.layout.draft('s1')).toBe('hello')
    await expect(second.session.send('hello', 'steer', [], [], 'hello')).rejects.toMatchObject({ kind: 'under_way_elsewhere' })
    expect(second.wire.sent('session.send')).toHaveLength(0)
    expect(Object.keys(sends())).toEqual([key])
    first.wire.answer('session.send', { admitted: 'started' })
    await answer
    expect(sends()).toEqual({})
  })

  it('settles it once the first is closed', async () => {
    const first = await open()
    const second = await open()
    const { key } = await first.send('hello')
    second.layout.setDraft('s1', 'hello')
    gone()
    const again = second.session.send('hello', 'steer', [], [], 'hello')
    await asks(second)
    second.wire.answer('session.received', { ...nothing, stored: [key] })
    await expect(again).resolves.toEqual({ admitted: 'pending' })
    expect(second.wire.sent('session.send')).toHaveLength(0)
    expect(second.layout.draft('s1')).toBe('')
  })

  it('does nothing when the other settled it meanwhile', async () => {
    await (await open()).send('hello')
    gone()
    const one = await open()
    const two = await open()
    await asks(one)
    await asks(two)
    one.wire.answer('session.received', nothing)
    await flush()
    two.wire.answer('session.received', nothing)
    await flush()
    expect(one.session.sendNotice).toContain('never got this message')
    expect(two.session.sendNotice).toBeNull()
    expect(two.layout.draft('s1')).toBe('hello')
  })
})

describe('a message sent to an incognito session', () => {
  it('is known to this page and stored nowhere', async () => {
    const page = await open()
    const { useSessionsStore } = await import('../sessions')
    const created = useSessionsStore().create({ ephemeral: true })
    page.wire.answer('session.create', { id: 's1', status: 'idle', ephemeral: true })
    await created
    const { key } = await page.send('a secret')
    const { sentMessages } = await import('../sentMessages')
    expect(sends()).toEqual({})
    expect(sentMessages.stands(key)).toBe(true)
    sentMessages.taken(key, 'q1')
    expect(sends()).toEqual({})
    sentMessages.drop(key)
    expect(sentMessages.stands(key)).toBe(false)
  })

  it('is not stored by a page loaded anew either, which no listing tells', async () => {
    const page = await open('a0a0a0a0', { ...IDLE, snapshot: { ...IDLE.snapshot, ephemeral: true } })
    await page.send('a secret')
    expect(sends()).toEqual({})
    expect(globalThis.localStorage?.getItem('candy-code-web:a0a0a0a0/drafts') ?? '').not.toContain('a secret')
  })

  it('is taken back out of the storage once the session is known as one', async () => {
    const page = await open()
    const { key } = await page.send('a secret')
    expect(Object.keys(sends())).toEqual([key])
    const { useSessionsStore } = await import('../sessions')
    const loaded = useSessionsStore().load()
    await page.wire.answer('session.list', { items: [{ id: 's1', status: 'busy', ephemeral: true }], nextCursor: null })
    await loaded
    const { sentMessages } = await import('../sentMessages')
    expect(sends()).toEqual({})
    expect(sentMessages.stands(key)).toBe(true)
  })
})
