import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { createMemoryHistory } from 'vue-router'
import { createAppRouter } from '../../router'
import { useSessionsStore } from '../../stores/sessions'
import { Wire } from '../grid/__tests__/harness'
import SessionSidebar from '../SessionSidebar.vue'

/**
 * ccweb-parity-STEP-05 (ccweb-parity-005): the pinned marker. The store has
 * recorded `pinned` since the 0210-session-pin command landed, but the flag
 * had zero wire presence — `session.list` summaries never carried it, so a
 * session pinned in the TUI was invisible in the browser. The server now
 * rides it on every `SessionSummary`, and the sidebar row paints a ★ with a
 * tooltip. Marker only, by the step's shape: the listing stays newest-first
 * (no sort grouping), and pinning itself stays a terminal act (no
 * session.pin RPC).
 */

async function settle(): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve, 0))
}

async function mountSidebar(rows: Array<Record<string, unknown>>) {
  await Wire.connect()
  const sessions = useSessionsStore()
  sessions.byId = Object.fromEntries(
    rows.map((row) => [
      String(row.id),
      {
        id: String(row.id),
        name: `session ${String(row.id)}`,
        status: 'idle',
        open: false,
        updatedAt: '2026-12-21 00:00:00',
        createdAt: '2026-12-21 00:00:00',
        permissionMode: 'default',
        root: '/repo',
        ...row,
      },
    ]),
  )
  await settle()
  const router = createAppRouter(createMemoryHistory())
  await router.push({ name: 'session', params: { id: String(rows[0]?.id ?? 'x') } })
  await router.isReady()
  return mount(SessionSidebar, {
    props: { activeId: String(rows[0]?.id ?? null) },
    global: { plugins: [router] },
  })
}

beforeEach(() => {
  setActivePinia(createPinia())
})

describe('SessionSidebar pinned marker (ccweb-parity-STEP-05)', { retry: 0 }, () => {
  it('paints ★ on the row whose summary carries the pin flag, with a tooltip', async () => {
    const wrapper = await mountSidebar([
      { id: 'kept', pinned: true },
      { id: 'loose', pinned: false },
    ])
    const anchored = (id: string): Element | null =>
      wrapper.find(`[data-session-id="${id}"]`).element.closest('li')
    const mark = anchored('kept')?.querySelector('[data-testid="session-pinned"]')
    expect(mark).not.toBeNull()
    expect(mark?.textContent).toBe('★')
    expect(mark?.getAttribute('title')).toBe('Pinned session')
    expect(mark?.children).toHaveLength(0)
    // Flip-the-flag discrimination: the unpinned row of the same fixture
    // carries no marker, and only the pinned row is marked.
    expect(anchored('loose')?.querySelector('[data-testid="session-pinned"]')).toBeNull()
    expect(wrapper.findAll('[data-testid="session-pinned"]')).toHaveLength(1)
  })

  it('stays silent when the summary carries no pin flag at all (older server)', async () => {
    const wrapper = await mountSidebar([{ id: 's1' }])
    expect(wrapper.find('[data-testid="session-pinned"]').exists()).toBe(false)
  })
})
