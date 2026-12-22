import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import type { SessionSummary } from '../../protocol/generated'
import { ProtocolError } from '../../protocol/jsonrpc'
import { flush } from '../../__tests__/fakes'
import { Wire } from '../agents/__tests__/harness'
import { useLayoutStore } from '../layout'
import { describe as wording } from '../session'
import { useSessionsStore } from '../sessions'

/**
 * Every candy-code of one user shares one session database, so the server's
 * own listing holds the sessions of every directory. A row's `cwd` says where
 * it runs; the page must say so from the first listing on, before any other
 * directory's process has been started or asked.
 */

function row(id: string, overrides: Partial<SessionSummary> = {}): SessionSummary {
  return { id, name: id, status: 'closed', open: false, updatedAt: '2026-12-01 10:00:00', ...overrides }
}

async function connected(items: SessionSummary[], workspaces: { root: string; primary: boolean; running: boolean }[]): Promise<Wire> {
  setActivePinia(createPinia())
  const wire = new Wire()
  await wire.connect(() => useSessionsStore())
  await wire.answer('session.list', { items, nextCursor: null })
  await wire.answer('workspace.list', { items: workspaces })
  return wire
}

describe('sessions of other directories', () => {
  it('places a listed session by its cwd with no other process running and none asked', async () => {
    const wire = await connected(
      [row('here', { cwd: '/repo' }), row('there', { cwd: '/work/other' }), row('unknown', { cwd: null })],
      [{ root: '/repo', primary: true, running: true }],
    )
    const sessions = useSessionsStore()

    expect(sessions.rootOf('here')).toBeUndefined()
    expect(sessions.rootOf('there')).toBe('/work/other')
    expect(sessions.rootOf('unknown')).toBeUndefined()
    expect(sessions.rootOf('never listed')).toBeUndefined()
    expect(wire.sent('session.list')).toHaveLength(1)
  })

  it('takes the live state of a session from its own running process', async () => {
    const wire = await connected(
      [row('there', { cwd: '/work/other' })],
      [{ root: '/repo', primary: true, running: true }, { root: '/work/other', primary: false, running: true }],
    )
    await wire.answer('session.list', { items: [row('there', { cwd: '/work/other', root: '/work/other', open: true, status: 'busy' })], nextCursor: null })

    expect(useSessionsStore().byId.there).toMatchObject({ open: true, status: 'busy' })
  })

  it('remembers which process an announced session came from', async () => {
    const wire = await connected([], [])
    wire.socket().receive({ jsonrpc: '2.0', method: 'event', params: { sessionId: null, type: 'session.updated', ts: 1, durable: false, data: { ...row('there', { cwd: '/work/other' }) }, root: '/work/other' } })
    await flush()

    expect(useSessionsStore().byId.there?.root).toBe('/work/other')
  })

  it('keeps the drafts of a closed directory and closes its tabs', async () => {
    const wire = await connected([row('there', { cwd: '/work/other', root: '/work/other' })], [])
    const layout = useLayoutStore()
    layout.openTab('there')
    layout.setDraft('there', 'half a thought')

    const closing = useSessionsStore().closeRoot('/work/other')
    await wire.answer('workspace.close', { closed: true })
    await wire.answer('session.list', { items: [row('there', { cwd: '/work/other' })], nextCursor: null })
    await wire.answer('workspace.list', { items: [] })
    await closing

    expect(layout.tabs).not.toContain('there')
    expect(layout.draft('there')).toBe('half a thought')
    expect(useSessionsStore().byId.there).toBeDefined()
  })

  it('names the directory that is gone when a session cannot run', () => {
    const gone = new ProtocolError(-32004, 'gone', 'session_root_missing', { kind: 'session_root_missing', root: '/work/gone' })
    expect(wording(gone)).toContain('/work/gone')
    // A viewer is not told the path; the server's own sentence stands.
    expect(wording(new ProtocolError(-32004, 'the directory is gone', 'session_root_missing', {}))).toBe('the directory is gone')
  })
})
