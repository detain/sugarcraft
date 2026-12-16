import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flush } from '../../__tests__/fakes'
import { ask, summary, Wire } from '../../components/grid/__tests__/harness'
import { useApprovalsStore } from '../approvals'
import { useConnectionStore } from '../connection'
import { useContextSourcesStore } from '../contextSources'
import { useLayoutStore } from '../layout'
import { useSessionsStore } from '../sessions'
import { useSettingsStore } from '../settings'
import { readJson, storageKey } from '../storage'

/**
 * candy-code-web-STEP-37 (covers candy-code-web-038): signOut is not only a
 * disk sweep. `logout()`'s `dropCacheScope()` erases the persisted half and
 * the layout store's erase-bus handlers empty that half's memory — but the
 * principal-scoped records the sweep never touches (the sessions index and
 * its share rows, the approvals roster, the contextSources measured record
 * and trust shelf, the memory-only layout state) used to survive sign-out
 * in this tab. The 038 ghost-badge scenario is what that leaked: A signs
 * out, B signs in on the same tab, and until B's handshake re-reads every
 * shelf the badges pre-light from A's open asks and trust prompts, the
 * sidebar lists A's sessions, and the context panel's measured record
 * satisfies the reload gate for A's root. signOut now resets all of it —
 * the in-memory twin of the OD-28 sweep — while the keep-list (theme, diff
 * style, display mode, notify: preferences, not principal state) survives.
 */

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

function sourcesFor(id: string): Record<string, unknown> {
  return {
    instructionFiles: [{ path: `/repo-${id}/CLAUDE.md`, bytes: 10, tier: 'project' }],
    memorySections: [],
    skills: [],
    mcp: { status: 'trusted', error: null, skipped: [], servers: [] },
    untrusted: [],
    breakdown: null,
    trusts: [],
  }
}

let wire: Wire

beforeEach(async () => {
  setActivePinia(createPinia())
  try {
    globalThis.localStorage?.clear()
  } catch {
    // no storage
  }
  // The logout POST: the sweep under test runs in `logout()`'s finally, so a
  // plain 200 is enough; the fetch seam is auth.ts's default parameter.
  vi.stubGlobal('fetch', vi.fn(async () => json(200, { ok: true })))
  wire = await Wire.connect()
})

afterEach(() => {
  vi.unstubAllGlobals()
})

/** Seed all four principal-scoped stores from A's live session. */
async function seedPrincipalState(): Promise<void> {
  const sessions = useSessionsStore()
  const context = useContextSourcesStore()
  const layout = useLayoutStore()

  // sessions: one row in the index, one live share page, one queued search.
  wire.serverEvent('session.created', summary('sA'))
  wire.answer('session.shares', {
    items: [{ sessionId: 'sA', sessionName: 'A work', token: 'tok', tokenPrefix: 'to', path: '/p', format: 'html', expiresAt: 1 }],
  })
  sessions.search('A secret query')

  // approvals: one open question for A.
  wire.serverEvent('permission.asked', ask('kA', 'sA'))

  // contextSources: a measured record for A's root plus a pending trust.
  const load = context.load('sA')
  await flush()
  wire.answer('context.sources', {
    ...sourcesFor('sA'),
    trusts: [{ askId: 'trust-A', kind: 'trust', target: 'mcp', root: '/repo-sA', status: 'asked', persisted: false }],
  })
  await load

  // layout: a persisted draft, the tab pointers, and the memory-only state.
  layout.focus('sA')
  layout.lastSessionId = 'sA'
  layout.setDraft('sA', 'pasted while signed in')
  layout.persistDrafts()
  layout.unseen = { sA: true }
  layout.show({ sessionIds: ['sA'], foreground: 'sA', narrate: true })
  await flush()
}

describe('signOut resets the in-memory principal stores (candy-code-web-STEP-37)', () => {
  it('every seeded store is empty after signOut', async () => {
    await seedPrincipalState()

    // The seed is real: all four shelves hold A's state.
    const sessions = useSessionsStore()
    const approvals = useApprovalsStore()
    const context = useContextSourcesStore()
    const layout = useLayoutStore()
    expect(Object.keys(sessions.byId)).toEqual(['sA'])
    expect(sessions.sharesBySession.sA).toHaveLength(1)
    expect(sessions.searching).toBe(true)
    expect(approvals.total).toBe(1)
    expect(context.sources).not.toBeNull()
    expect(context.pendingTrusts.map((row) => row.askId)).toEqual(['trust-A'])
    expect(layout.draft('sA')).toBe('pasted while signed in')
    expect(layout.tabs).toEqual(['sA'])
    expect(layout.unseen.sA).toBe(true)
    expect(layout.showing.sessionIds).toEqual(['sA'])

    await useConnectionStore().signOut()

    // sessions index + share rows + search state: gone.
    expect(sessions.byId).toEqual({})
    expect(sessions.loaded).toBe(false)
    expect(sessions.sharesBySession).toEqual({})
    expect(sessions.searching).toBe(false)
    expect(sessions.searchResults).toBeNull()
    expect(sessions.searchError).toBeNull()
    // approvals roster: gone — the badge has nothing left to count.
    expect(approvals.total).toBe(0)
    expect(approvals.byAsk).toEqual({})
    // contextSources measured record and trust shelf: gone.
    expect(context.sources).toBeNull()
    expect(context.sessionId).toBeNull()
    expect(context.loaded).toBe(false)
    expect(context.pendingTrusts).toEqual([])
    // layout: the erase-bus half (draft/tabs/pointers) AND the memory-only half.
    expect(layout.draft('sA')).toBe('')
    expect(layout.tabs).toEqual([])
    expect(layout.focused).toBeNull()
    expect(layout.lastSessionId).toBeNull()
    expect(layout.unseen).toEqual({})
    expect(layout.showing).toEqual({ sessionIds: [], foreground: null, narrate: false })
    expect(useConnectionStore().status).toBe('signed-out')
  })

  it('the OD-28 keep-list survives: theme, diff style, display mode, notify (pin)', async () => {
    const settings = useSettingsStore()
    const layout = useLayoutStore()
    settings.theme = 'dracula'
    settings.diffStyle = 'split'
    settings.notify = true
    layout.setMode('grid')
    await flush()
    await seedPrincipalState()

    await useConnectionStore().signOut()

    // Preferences are the viewer's, not the principal's: memory and disk both keep them.
    expect(settings.theme).toBe('dracula')
    expect(settings.diffStyle).toBe('split')
    expect(settings.notify).toBe(true)
    expect(layout.mode).toBe('grid')
    expect(readJson('theme', 'auto')).toBe('dracula')
    expect(readJson('diffStyle', 'auto')).toBe('split')
    expect(readJson('mode', 'tabs')).toBe('grid')
    // And the principal state's disk copies are gone beside their memory ones.
    expect(globalThis.localStorage?.getItem(storageKey('drafts')) ?? null).toBeNull()
    // The tab-restore disk copy holds no remembered id: the sweep deletes it
    // and the erase-bus watcher's own empty re-write is the expected shape
    // (layout.ts:243 — "an empty re-write is fine; a remembered id is not").
    const tabsRaw = globalThis.localStorage?.getItem('candy-code-web:tabs') ?? null
    expect(tabsRaw === null || (JSON.parse(tabsRaw) as string[]).length === 0).toBe(true)
  })

  it('038 contrast pin: after signOut the badge shelves are empty BEFORE the next handshake re-reads', async () => {
    // The ghost-badge scenario: A leaves open asks and a trust prompt behind,
    // B signs in on the same tab, and between sign-in and B's first
    // `permission.pending` / measured answer the badge reads THESE stores.
    // Pre-STEP-37 they still held A's rows, so B's badge pre-lit on A's shelf.
    await seedPrincipalState()
    await useConnectionStore().signOut()

    const approvals = useApprovalsStore()
    const context = useContextSourcesStore()
    // The two sources the ApprovalsButton/StatusBar count: both zero at the
    // moment the login view hands over, whatever A left open.
    expect(approvals.total).toBe(0)
    expect(context.pendingTrusts).toHaveLength(0)
    // And the measured record that satisfies the reload gate is gone: the
    // store no longer re-dials `context.sources` for A's root on A's events.
    expect(context.sources).toBeNull()
    expect(context.loaded).toBe(false)
  })

  it('the memory reset rides the finally: a failing logout POST still clears every store', async () => {
    await seedPrincipalState()
    vi.stubGlobal('fetch', vi.fn(async () => json(500, { error: { kind: 'boom', message: 'boom' } })))

    await expect(useConnectionStore().signOut()).rejects.toBeDefined()

    expect(useSessionsStore().byId).toEqual({})
    expect(useApprovalsStore().total).toBe(0)
    expect(useContextSourcesStore().sources).toBeNull()
    expect(useLayoutStore().unseen).toEqual({})
  })

  it('signOut is safe when none of the principal stores was ever seeded', async () => {
    // A tab that never opened the sessions/approvals/context/layout shelves:
    // the reset reaches each store at call time, and the freshly created
    // (empty) stores make it a no-op — sign-out resolves and lands on the
    // signed-out status regardless.
    setActivePinia(createPinia())
    const connection = useConnectionStore()
    connection.configure({ connectUrl: async () => 'ws://x/ws?ticket=t' }, (fn) => fn())
    await expect(connection.signOut()).resolves.toBeUndefined()
    expect(connection.status).toBe('signed-out')
  })
})
