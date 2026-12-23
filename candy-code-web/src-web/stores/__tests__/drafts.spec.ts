import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { DRAFT_MAX_PERSISTED_CHARS, useLayoutStore } from '../layout'
import { markIncognito } from '../incognito'
import { dropCacheScope, enterCacheScope, storageKey } from '../storage'

/**
 * The draft map: what it costs per keystroke (debounce), what it promises
 * across tabs (read-modify-write + storage fan-out), what it refuses to do
 * (resurrect text sign-out erased, swallow a quota failure silently).
 */

let layout: ReturnType<typeof useLayoutStore>

function storedDrafts(): Record<string, string> | null {
  const raw = globalThis.localStorage?.getItem(storageKey('drafts')) ?? null
  return raw === null ? null : (JSON.parse(raw) as Record<string, string>)
}

beforeEach(() => {
  setActivePinia(createPinia())
  try {
    globalThis.localStorage?.clear()
  } catch {
    // no storage
  }
  vi.useFakeTimers()
  layout = useLayoutStore()
})

afterEach(() => {
  vi.useRealTimers()
})

describe('draft persistence (MA-14/MA-15)', () => {
  it('does not serialize on the keystroke; it flushes on the trailing edge', () => {
    layout.setDraft('s1', 'hel')
    layout.setDraft('s1', 'hell')
    layout.setDraft('s1', 'hello')
    expect(storedDrafts()).toBeNull()
    vi.advanceTimersByTime(300)
    expect(storedDrafts()).toEqual({ s1: 'hello' })
  })

  it('keeps another tab drafts it never held (read-modify-write)', () => {
    // Tab B's persisted text, absent from this tab's snapshot in memory:
    globalThis.localStorage?.setItem(storageKey('drafts'), JSON.stringify({ other: 'tab B newer text' }))
    layout.setDraft('mine', 'x')
    vi.advanceTimersByTime(300)
    expect(storedDrafts()).toEqual({ other: 'tab B newer text', mine: 'x' })
  })

  it('stores no draft of an incognito session, and takes back one stored before it was known', () => {
    layout.setDraft('kept', 'k')
    layout.setDraft('incog-1', 'a secret')
    vi.advanceTimersByTime(300)
    expect(storedDrafts()).toEqual({ kept: 'k', 'incog-1': 'a secret' })
    markIncognito('incog-1')
    expect(storedDrafts()).toEqual({ kept: 'k' })
    layout.setDraft('incog-1', 'a secret more')
    vi.advanceTimersByTime(300)
    expect(storedDrafts()).toEqual({ kept: 'k' })
    // Another tab's write is no news of it.
    window.dispatchEvent(new StorageEvent('storage', { key: storageKey('drafts'), newValue: JSON.stringify({ kept: 'k2' }) }))
    expect(layout.draft('incog-1')).toBe('a secret more')
    expect(layout.draft('kept')).toBe('k2')
  })

  it('treats an emptied draft as a deletion, not a preservation', () => {
    globalThis.localStorage?.setItem(storageKey('drafts'), JSON.stringify({ ghost: 'old' }))
    layout.setDraft('ghost', 'new')
    vi.advanceTimersByTime(300)
    layout.setDraft('ghost', '')
    vi.advanceTimersByTime(300)
    expect(storedDrafts()).toEqual({})
  })

  it('clamps one pasted megabyte at the persisted bound, memory keeps it whole', () => {
    const huge = 'a'.repeat(DRAFT_MAX_PERSISTED_CHARS + 4096)
    layout.setDraft('s1', huge)
    vi.advanceTimersByTime(300)
    expect(storedDrafts()?.s1).toHaveLength(DRAFT_MAX_PERSISTED_CHARS)
    expect(layout.draft('s1')).toHaveLength(huge.length)
  })

  it('surfaces a swallowed quota failure once, instead of silently diverging', () => {
    // Replace the whole accessor: happy-dom's Storage instance ignores own
    // property assignments over its prototype methods, so the seam has to be
    // globalThis.localStorage itself (writeJson reads it per call).
    const original = Object.getOwnPropertyDescriptor(globalThis, 'localStorage')
    const blocker = {
      getItem: () => null,
      setItem: (): never => {
        throw new Error('QuotaExceededError')
      },
      removeItem: () => undefined,
    }
    Object.defineProperty(globalThis, 'localStorage', { value: blocker, configurable: true })
    try {
      layout.setDraft('s1', 'text')
      vi.advanceTimersByTime(300)
    } finally {
      if (original !== undefined) Object.defineProperty(globalThis, 'localStorage', original)
    }
    expect(layout.storageDegraded).toBe(true)
  })

  it('hydrates from another tab write, and empties on another tab erase', () => {
    window.dispatchEvent(
      new StorageEvent('storage', {
        key: storageKey('drafts'),
        newValue: JSON.stringify({ fromB: 'live' }),
      }),
    )
    expect(layout.draft('fromB')).toBe('live')

    window.dispatchEvent(new StorageEvent('storage', { key: storageKey('drafts'), newValue: null }))
    expect(layout.draft('fromB')).toBe('')
  })

  it('a sign-out erasure cancels the pending flush so drafts cannot resurrect', () => {
    layout.setDraft('s1', 'typed while signed in')
    layout.clearAllDrafts()
    vi.advanceTimersByTime(300)
    expect(storedDrafts()).toBeNull()
    expect(layout.draft('s1')).toBe('')
  })

  it('flushes on pagehide instead of losing the last words', () => {
    layout.setDraft('s1', 'ending')
    window.dispatchEvent(new Event('pagehide'))
    expect(storedDrafts()).toEqual({ s1: 'ending' })
  })
})

describe('forgetting a session (MA-12)', () => {
  it('drops the draft, the pointers and the tab for a deleted session', () => {
    layout.focus('s1')
    layout.lastSessionId = 's1'
    layout.setDraft('s1', 'pasted credentials')
    layout.setDraft('keep', 'another session stays')
    vi.advanceTimersByTime(300)

    layout.forget('s1')
    vi.advanceTimersByTime(300)

    expect(storedDrafts()).toEqual({ keep: 'another session stays' })
    expect(layout.tabs).toEqual([])
    expect(layout.focused).toBeNull()
    expect(layout.lastSessionId).toBeNull()
  })
})

/**
 * candy-code-web-004: a foreign whole-map write arriving inside this tab's
 * debounce window used to REPLACE the memory map wholesale — discarding the
 * keystroke still in flight, and letting the pending flush re-persist the
 * foreign stale text over storage. Now the merge is per-key: a dirty key
 * keeps its in-flight value (and a pending erase keeps its absence), the
 * rest adopt the foreign map, and the flush lands the merged result.
 */
describe('cross-tab merge preserves a locally-dirty key (candy-code-web-004)', () => {
  it('an in-flight keystroke survives a foreign stale write and lands in storage', () => {
    // Both tabs flush s1 + s2 first, so this tab's map is on disk.
    layout.setDraft('s1', 'shared')
    layout.setDraft('s2', 'shared')
    vi.advanceTimersByTime(300)

    // This tab types into s1 — inside the 300 ms window nothing is on disk.
    layout.setDraft('s1', 'typed here')

    // Tab B flushes a map built BEFORE this keystroke: it carries the stale
    // s1 plus its own new key.
    window.dispatchEvent(
      new StorageEvent('storage', {
        key: storageKey('drafts'),
        newValue: JSON.stringify({ s1: 'stale from B', s2: 'shared', sB: 'B only' }),
      }),
    )

    // Memory: the dirty key kept its in-flight value, the rest adopted B's.
    expect(layout.draft('s1')).toBe('typed here')
    expect(layout.draft('sB')).toBe('B only')

    // Disk after the trailing edge: the merged result, not the stale map.
    vi.advanceTimersByTime(300)
    expect(storedDrafts()).toEqual({ s1: 'typed here', s2: 'shared', sB: 'B only' })
  })

  it('a pending erase stays erased through a foreign write that still holds the key', () => {
    layout.setDraft('s1', 'doomed')
    vi.advanceTimersByTime(300)

    layout.setDraft('s1', '')
    window.dispatchEvent(
      new StorageEvent('storage', {
        key: storageKey('drafts'),
        newValue: JSON.stringify({ s1: 'doomed', sB: 'B only' }),
      }),
    )
    expect(layout.draft('s1')).toBe('')

    vi.advanceTimersByTime(300)
    expect(storedDrafts()).toEqual({ sB: 'B only' })
  })

  it('a clean key adopts the foreign value (merge, not preservation, of everything else)', () => {
    layout.setDraft('s1', 'flushed')
    vi.advanceTimersByTime(300)

    window.dispatchEvent(
      new StorageEvent('storage', {
        key: storageKey('drafts'),
        newValue: JSON.stringify({ s1: 'B rewrote it' }),
      }),
    )
    expect(layout.draft('s1')).toBe('B rewrote it')
  })
})

/**
 * CW-DBA-5 (reviews-1103): the map is bounded to DRAFT_LIMIT entries by
 * dropping insertion-first keys — but a TOUCH (re-setting a draft that
 * already has a slot) kept the original slot, so the draft you keep
 * editing was the first to be evicted once the map filled. A touch is
 * use: it must move the entry to the recency tail, and eviction keeps
 * dropping only what has gone stale.
 */
describe('draft touch keeps recency (CW-DBA-5)', () => {
  it('a re-touched draft is not evicted when a newcomer overflows the limit', () => {
    for (let i = 0; i < 50; i++) layout.setDraft(`s${i}`, `text ${i}`)
    layout.setDraft('s0', 'revisited')
    layout.setDraft('newcomer', 'fresh')

    expect(layout.drafts.s0).toBe('revisited')
    expect(layout.drafts.newcomer).toBe('fresh')
    expect(layout.drafts.s1).toBeUndefined()
  })
})

/**
 * L-DBA MAJOR-1 (reviews-1103): the watcher once compared the event key
 * against the name the drafts had when the store was set up, before the
 * sign-in moved them. The sign-out in the other tab then silently stopped
 * emptying this tab, and this tab's pagehide flush stored the text again.
 */
describe('cross-tab drafts watcher survives scope transitions (L-DBA MAJOR-1)', () => {
  // The other tab is simulated as it actually arrives here: the storage
  // changed directly, then the event, never this tab's own functions.
  const POINTER = 'candy-code-web:cacheScope'
  const KEY = 'candy-code-web:a0a0a0a0/drafts'

  beforeEach(() => {
    dropCacheScope()
    enterCacheScope('a0a0a0a0')
    layout.setDraft('s1', 'half a prompt')
    vi.advanceTimersByTime(300)
    expect(storageKey('drafts')).toBe(KEY)
  })
  afterEach(dropCacheScope)

  it('a sign-out there empties the map, and what this tab wrote meanwhile goes too', () => {
    globalThis.localStorage?.removeItem(POINTER)
    window.dispatchEvent(new StorageEvent('storage', { key: KEY, newValue: null }))
    expect(layout.draft('s1')).toBe('')
    expect(globalThis.localStorage?.getItem(KEY)).toBeNull()

    window.dispatchEvent(new Event('pagehide'))
    vi.advanceTimersByTime(400)
    expect(globalThis.localStorage?.getItem(KEY) ?? '{}').toBe('{}')
  })

  it('what another account does there is neither shown nor cleared here', () => {
    const other = 'candy-code-web:b1b1b1b1/drafts'
    globalThis.localStorage?.setItem(POINTER, 'b1b1b1b1')
    window.dispatchEvent(new StorageEvent('storage', { key: other, newValue: JSON.stringify({ s1: 'of b', s2: 'of b' }) }))
    expect(layout.drafts).toEqual({ s1: 'half a prompt' })
    window.dispatchEvent(new StorageEvent('storage', { key: other, newValue: null }))
    expect(layout.drafts).toEqual({ s1: 'half a prompt' })

    layout.setDraft('s1', 'half a prompt more')
    vi.advanceTimersByTime(300)
    expect(JSON.parse(globalThis.localStorage?.getItem(KEY) ?? 'null')).toEqual({ s1: 'half a prompt more' })
    expect(globalThis.localStorage?.getItem(other)).toBeNull()
  })

  it('text typed before the server let the page in stays, beside what was stored', () => {
    globalThis.localStorage?.setItem(KEY, JSON.stringify({ s1: 'stored', s2: 'stored' }))
    dropCacheScope()
    globalThis.localStorage?.setItem(KEY, JSON.stringify({ s1: 'stored', s2: 'stored' }))
    layout.setDraft('s1', 'typed at once')
    vi.advanceTimersByTime(300)
    enterCacheScope('a0a0a0a0', true)
    expect(layout.drafts).toEqual({ s1: 'typed at once', s2: 'stored' })
    expect(JSON.parse(globalThis.localStorage?.getItem(KEY) ?? 'null')).toEqual({ s1: 'typed at once', s2: 'stored' })
  })
})
