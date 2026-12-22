import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { createMemoryHistory } from 'vue-router'
import { runClientAction } from '../../lib/clientActions'
import { createAppRouter } from '../../router'
import { useSessionsStore } from '../../stores/sessions'
import { Wire } from '../grid/__tests__/harness'
import SessionSidebar from '../SessionSidebar.vue'

/**
 * Pinned sessions: `session.list` says which they are, the row carries a ★
 * with a tooltip, the list puts them on top as the terminal's picker does,
 * and the row's menu and `/session-pin` change it through `session.pin`.
 */

async function settle(): Promise<void> {
  await new Promise((resolve) => setTimeout(resolve, 0))
}

let wire: Wire

async function mountSidebar(rows: Array<Record<string, unknown>>, hello: Record<string, unknown> = {}) {
  wire = await Wire.connect(hello)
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

describe('SessionSidebar pinned sessions', { retry: 0 }, () => {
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

  const order = (wrapper: Awaited<ReturnType<typeof mountSidebar>>) => wrapper.findAll('[data-testid="session-link"]').map((row) => row.attributes('data-session-id'))

  it('lists them first, each part newest first', async () => {
    const wrapper = await mountSidebar([
      { id: 'new', updatedAt: '2026-12-21 09:00:00' },
      { id: 'kept-old', pinned: true, updatedAt: '2026-12-01 00:00:00' },
      { id: 'old', updatedAt: '2026-12-20 09:00:00' },
      { id: 'kept-new', pinned: true, updatedAt: '2026-12-02 00:00:00' },
    ])
    expect(order(wrapper)).toEqual(['kept-new', 'kept-old', 'new', 'old'])
  })

  it('pins and unpins from the row menu', async () => {
    const wrapper = await mountSidebar([{ id: 'a', updatedAt: '2026-12-21 09:00:00' }, { id: 'b' }])
    const click = async (): Promise<string> => {
      await wrapper.find('[data-testid="row-menu-b"]').trigger('click')
      const item = wrapper.find('[data-testid="row-pin-b"]')
      const label = item.text()
      await item.trigger('click')
      return label
    }
    expect(await click()).toBe('Pin')
    expect(wire.sent('session.pin').at(-1)?.params).toMatchObject({ sessionId: 'b', pinned: true })
    wire.answer('session.pin', { id: 'b', status: 'idle', open: false, pinned: true })
    await settle()
    expect(order(wrapper)).toEqual(['b', 'a'])

    expect(await click()).toBe('Unpin')
    expect(wire.sent('session.pin').at(-1)?.params).toMatchObject({ sessionId: 'b', pinned: false })
  })

  it('does it for /session-pin and says which way it went', async () => {
    await mountSidebar([{ id: 'b', name: 'the plan' }])
    const said = runClientAction('pin-session', { args: '', sessionId: 'b' })
    await settle()
    wire.answer('session.pin', { id: 'b', status: 'idle', open: false, pinned: true })
    expect(await said).toBe('Pinned “the plan”: it lists first here and in the terminal.')

    const back = runClientAction('pin-session', { args: '', sessionId: 'b' })
    await settle()
    expect(wire.sent('session.pin').at(-1)?.params).toMatchObject({ pinned: false })
    wire.answer('session.pin', { id: 'b', status: 'idle', open: false, pinned: false })
    expect(await back).toBe('Unpinned “the plan”.')
  })

  it('offers neither pin nor rename to a reader, nor for an incognito session', async () => {
    const reader = await mountSidebar([{ id: 'a' }], { principal: { kind: 'viewer', scopes: ['read'] } })
    await reader.find('[data-testid="row-menu-a"]').trigger('click')
    expect(reader.find('[data-testid="row-pin-a"]').exists()).toBe(false)
    expect(reader.find('[data-testid="row-rename-a"]').exists()).toBe(false)
    reader.unmount()

    setActivePinia(createPinia())
    const wrapper = await mountSidebar([{ id: 'a', ephemeral: true }])
    await wrapper.find('[data-testid="row-menu-a"]').trigger('click')
    expect(wrapper.find('[data-testid="row-pin-a"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="row-rename-a"]').exists()).toBe(false)
  })
})
