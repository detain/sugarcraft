import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory } from 'vue-router'
import { provideClientAction } from '../../../lib/clientActions'
import { createAppRouter } from '../../../router'
import { usePanelsStore } from '../../../stores/agents/panels'
import { useLayoutStore } from '../../../stores/layout'
import { useSessionStore, type CommandInfo } from '../../../stores/session'
import { writeJson } from '../../../stores/storage'
import { Wire } from '../../grid/__tests__/harness'
import CommandPalette from '../CommandPalette.vue'

/** What the palette offers beside sessions and panels: the page's own actions and the server's catalogue. */

let pinia: ReturnType<typeof createPinia>
let wire: Wire

beforeEach(() => {
  pinia = createPinia()
  setActivePinia(pinia)
  globalThis.localStorage?.clear()
})

const commands: CommandInfo[] = [
  { name: 'compact', source: 'builtin', runsIn: 'server', scope: 'write', label: 'Compact the conversation' },
  { name: 'usage', source: 'builtin', runsIn: 'server', scope: 'read', aliases: ['tokens'] },
  { name: 'undo', source: 'builtin', runsIn: 'server', scope: 'write' },
  { name: 'model', source: 'builtin', runsIn: 'server', scope: 'write', argumentHint: '<provider>', action: 'pick-model' },
  { name: 'close-other-tabs', source: 'builtin', runsIn: 'client', scope: 'read', slash: false, label: 'Close other tabs', action: 'close-other-tabs' },
  { name: 'exit', source: 'builtin', runsIn: 'client', instead: 'close this page' },
]

async function open(hello: Record<string, unknown> = {}) {
  wire = await Wire.connect(hello)
  const session = useSessionStore('s1')
  session.commands = commands
  const router = createAppRouter(createMemoryHistory())
  await router.push('/')
  const wrapper = mount(CommandPalette, { props: { sessionId: 's1' }, global: { plugins: [pinia, router] }, attachTo: document.body })
  await show()
  const ids = () => wrapper.findAll('[data-testid="palette-entry"]').map((entry) => entry.attributes('data-entry'))
  const pick = async (id: string) => {
    await wrapper.find(`[data-entry="${id}"]`).trigger('mousedown')
    await flushPromises()
  }
  return { wrapper, session, router, ids, pick }
}

async function show(permissionModes = ['default', 'accept-edits', 'plan', 'auto']): Promise<void> {
  usePanelsStore().togglePalette(true)
  await flushPromises()
  if (wire.sent('server.info').length > 0) wire.answer('server.info', { permissionModes })
  await flushPromises()
}

describe('CommandPalette entries', () => {
  it('offers what the page can do for a command, and nothing it cannot', async () => {
    const { wrapper, ids } = await open()
    expect(ids()).toEqual(expect.arrayContaining(['cmd-compact', 'cmd-usage', 'cmd-model', 'cmd-close-other-tabs', 'new-incognito', 'grid', 'approvals', 'diff-style', 'plan', 'mode-plan']))
    expect(ids()).not.toContain('cmd-exit')
    expect(ids(), 'the mode it is in is no change').not.toContain('mode-default')
    expect(ids(), 'nothing runs').not.toContain('stop')
    expect(wrapper.find('[data-entry="cmd-close-other-tabs"] .label').text(), 'a row without a /name goes by its label').toBe('Close other tabs')
    wrapper.unmount()
  })

  it('finds a command by its label and its other names', async () => {
    const { wrapper, ids } = await open()
    await wrapper.find('[data-testid="palette-input"]').setValue('tokens')
    expect(ids()).toEqual(['cmd-usage'])
    await wrapper.find('[data-testid="palette-input"]').setValue('compact the')
    expect(ids()).toEqual(['cmd-compact'])
    wrapper.unmount()
  })

  it('a viewer is offered only what changes nothing', async () => {
    const { wrapper, session, ids } = await open({ principal: { kind: 'viewer', scopes: ['read'] } })
    session.state.status = 'busy'
    await flushPromises()
    expect(ids().filter((id) => id?.startsWith('cmd-'))).toEqual(['cmd-usage', 'cmd-close-other-tabs'])
    for (const id of ['new-session', 'new-incognito', 'plan', 'mode-plan', 'stop', 'stop-soft']) expect(ids(), id).not.toContain(id)
    wrapper.unmount()
  })

  it('changes the mode, and stops a running turn both ways', async () => {
    const { wrapper, session, pick } = await open()
    await pick('plan')
    expect(wire.sent('session.setMode').at(-1)?.params).toMatchObject({ sessionId: 's1', permissionMode: 'plan' })
    wire.answer('session.setMode', { permissionMode: 'plan' })
    await flushPromises()

    session.state.status = 'busy'
    await show()
    expect(wrapper.find('[data-entry="plan"] .label').text()).toBe('Leave plan mode')
    await pick('stop-soft')
    expect(wire.sent('session.cancel').at(-1)?.params).toMatchObject({ sessionId: 's1', mode: 'soft' })
    wrapper.unmount()
  })

  it('offers the modes the server admits, asks before bypass, and never puts a mode first', async () => {
    const { wrapper, ids, pick } = await open()
    expect(ids()).toContain('mode-auto')
    expect(ids(), 'not on this server').not.toContain('mode-bypass-permissions')
    expect(ids()).not.toContain('mode-dont-ask')

    usePanelsStore().togglePalette(false)
    await flushPromises()
    await show(['default', 'plan', 'bypass-permissions'])
    const confirm = vi.fn((_question: string) => true).mockReturnValueOnce(false)
    vi.stubGlobal('confirm', confirm)
    await pick('mode-bypass-permissions')
    expect(confirm.mock.calls[0]?.[0]).toContain('bypass-permissions')
    expect(wire.sent('session.setMode')).toHaveLength(0)

    await show(['default', 'plan', 'bypass-permissions'])
    await pick('mode-bypass-permissions')
    expect(wire.sent('session.setMode').at(-1)?.params).toMatchObject({ permissionMode: 'bypass-permissions' })
    wire.answer('session.setMode', { permissionMode: 'bypass-permissions' })
    await flushPromises()
    vi.unstubAllGlobals()

    wrapper.unmount()
    writeJson('paletteRecent', ['mode-bypass-permissions', 'grid'])
    pinia = createPinia()
    setActivePinia(pinia)
    const next = await open()
    usePanelsStore().togglePalette(false)
    await flushPromises()
    await show(['default', 'plan', 'bypass-permissions'])
    expect(next.ids()[0], 'nor one an older page kept').toBe('grid')
    next.wrapper.unmount()
  })

  it('does an action on the page after getting out of its way', async () => {
    const { wrapper, pick } = await open()
    let paletteWasOpen: boolean | null = null
    provideClientAction('pick-model', () => {
      paletteWasOpen = usePanelsStore().paletteOpen
    })
    await pick('cmd-model')
    expect(paletteWasOpen).toBe(false)
    expect(useLayoutStore().draft('s1'), 'the bare command needs no argument').toBe('')
    wrapper.unmount()
  })

  it('comes back with the reason when an action is refused', async () => {
    const { wrapper, pick } = await open()
    provideClientAction('close-other-tabs', () => {
      throw new Error('no other tab')
    })
    await pick('cmd-close-other-tabs')
    expect(wrapper.find('[role="alert"]').text()).toContain('no other tab')
    wrapper.unmount()
  })

  it('puts the prompt a command took back into the composer', async () => {
    const { wrapper, pick } = await open()
    await pick('cmd-undo')
    wire.answer('command.exec', { rows: [], effects: ['restore-checkpoint'], effectData: { draft: 'the old prompt' } })
    await flushPromises()
    // It rewrote the transcript, so the page fetches that before it goes on.
    wire.answer('session.subscribe', { reset: true, throughSeq: 3, pendingAsks: [], snapshot: { sessionId: 's1', status: 'idle', lastSeq: 3, pendingAsks: [], queue: [], messages: [] } })
    await flushPromises()
    expect(useLayoutStore().draft('s1')).toBe('the old prompt')
    wrapper.unmount()
  })

  it('lists what was used last first, also after a reload, until a word is typed', async () => {
    const first = await open()
    await first.pick('grid')
    await show()
    await first.pick('diff-style')
    first.wrapper.unmount()

    pinia = createPinia()
    setActivePinia(pinia)
    const second = await open()
    expect(second.ids().slice(0, 2)).toEqual(['diff-style', 'grid'])
    expect(second.ids().filter((id) => id === 'grid')).toHaveLength(1)
    second.wrapper.unmount()
  })
})
