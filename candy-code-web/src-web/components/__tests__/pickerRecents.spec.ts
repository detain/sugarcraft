import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { createMemoryHistory, type Router } from 'vue-router'
import { createAppRouter } from '../../router'
import { Wire } from '../../stores/agents/__tests__/harness'
import { useNewSessionStore } from '../../stores/newSession'
import { useSessionsStore } from '../../stores/sessions'
import DirectoryPicker from '../DirectoryPicker.vue'

/** Where the directory picker opens, and its list of recent directories. */

const OWN = '/home/me/src/app'
const HELLO = { features: { methods: [], events: [], dirBrowse: { enabled: true, root: '/home/me' } }, server: { version: '1', connectionId: 'c1', root: OWN, pid: 1 } }

let pinia: ReturnType<typeof createPinia>
let wire: Wire
let router: Router
let wrapper: VueWrapper

function dir(path: string): Record<string, unknown> {
  return { root: '/home/me', path, parent: '/home/me', entries: [], truncated: false, readable: true, project: false }
}

function used(root: string, exists: boolean | null = true): Record<string, unknown> {
  return { root, name: root.split('/').pop(), lastUsedAt: '2026-12-01 08:00:00', sessions: 1, exists, primary: root === OWN, running: false }
}

const asked = (): unknown[] => wire.sent('fs.listDirs').map((frame) => (frame.params as { path?: string }).path)
const shown = (): string => wrapper.find('[data-testid="picker-current"]').text()
const refuse = (): Promise<void> => wire.fail('fs.listDirs', -32003, 'outside_browse_root', 'outside the browse root')

/** Open the picker with the session $directory on screen, if any. */
async function open(directory?: string): Promise<void> {
  await wire.connect(() => useSessionsStore(), HELLO)
  await wire.answer('session.list', { items: directory === undefined ? [] : [{ id: 's1', open: true, status: 'idle', cwd: directory }], nextCursor: null })
  if (directory !== undefined) await router.push({ name: 'session', params: { id: 's1' } })
  wrapper = mount(DirectoryPicker, { global: { plugins: [pinia, router] }, attachTo: document.body })
  void useNewSessionStore().start()
  await flushPromises()
}

async function answerRecent(...items: Record<string, unknown>[]): Promise<void> {
  await wire.answer('workspace.recent', { items })
  await flushPromises()
}

beforeEach(() => {
  pinia = createPinia()
  setActivePinia(pinia)
  wire = new Wire()
  router = createAppRouter(createMemoryHistory())
})

afterEach(() => wrapper.unmount())

describe('where the picker opens', () => {
  it('at the directory of the session on screen, before the recent ones are known', async () => {
    await open('/home/me/current')
    expect(asked()).toEqual(['/home/me/current'])
    await wire.answer('fs.listDirs', dir('/home/me/current'))
    await answerRecent(used('/home/me/last'))
    expect(asked()).toEqual(['/home/me/current'])
    expect(shown()).toBe('/home/me/current')
  })

  it('else where a session last ran, passing one that is gone', async () => {
    await open()
    expect(asked()).toEqual([])
    await answerRecent(used('/home/me/gone', false), used('/home/me/last'))
    expect(asked()).toEqual(['/home/me/last'])
    await wire.answer('fs.listDirs', dir('/home/me/last'))
    await flushPromises()
    expect(shown()).toBe('/home/me/last')
  })

  it('falls back to the server\'s root and then the browse root, showing no error on the way', async () => {
    await open('/elsewhere')
    await answerRecent(used('/home/me/last'))
    await refuse()
    await flushPromises()
    await refuse()
    await flushPromises()
    await refuse()
    await flushPromises()
    expect(asked()).toEqual(['/elsewhere', '/home/me/last', OWN, undefined])
    await wire.answer('fs.listDirs', dir('/home/me'))
    await flushPromises()
    expect(shown()).toBe('/home/me')
    expect(wrapper.find('[data-testid="picker-error"]').exists()).toBe(false)
  })

  it('at the server\'s root when the server has no recent directories to give', async () => {
    await open()
    await wire.fail('workspace.recent', -32601, 'method_not_found')
    await flushPromises()
    expect(asked()).toEqual([OWN])
    expect(wrapper.find('[data-testid="picker-recents"]').exists()).toBe(false)
  })

  it('stays where the reader went while it was still looking', async () => {
    await open()
    await wrapper.find('[data-testid="picker-path"]').setValue('/home/me/typed')
    await wrapper.find('form.path').trigger('submit')
    await answerRecent(used('/home/me/last'))
    expect(asked()).toEqual(['/home/me/typed'])
  })

  it('shows the newest answer only', async () => {
    await open('/home/me/slow')
    const slow = wire.sent('fs.listDirs')[0]!
    await wrapper.find('[data-testid="picker-path"]').setValue('/home/me/fast')
    await wrapper.find('form.path').trigger('submit')
    await wire.answer('fs.listDirs', dir('/home/me/fast'))
    wire.socket().answer(dir('/home/me/slow'), slow.id)
    await flushPromises()
    expect(shown()).toBe('/home/me/fast')
  })
})

describe('recent directories', () => {
  it('shows the chosen one and starts nothing; one that is gone does nothing', async () => {
    await open(OWN)
    await wire.answer('fs.listDirs', dir(OWN))
    await answerRecent(used(OWN), used('/home/me/gone', false), used('/home/me/other'))
    const rows = wrapper.findAll('[data-testid="picker-recent"]')
    expect(rows.map((row) => row.attributes('aria-disabled'))).toEqual([undefined, 'true', undefined])
    expect(rows[0]!.attributes('aria-current')).toBe('location')
    expect(rows[1]!.text()).toContain('no longer exists')

    await rows[1]!.trigger('click')
    expect(asked()).toHaveLength(1)
    await rows[2]!.trigger('click')
    expect(asked()).toEqual([OWN, '/home/me/other'])
    await wire.answer('fs.listDirs', dir('/home/me/other'))
    await flushPromises()
    expect(shown()).toBe('/home/me/other')
    expect(wire.sent('workspace.open')).toHaveLength(0)
  })

  it('says which one does not answer, does not open there by itself, and tries it when asked', async () => {
    await open()
    await answerRecent(used('/home/me/share', null), used('/home/me/last'))
    expect(asked()).toEqual(['/home/me/last'])
    const row = wrapper.findAll('[data-testid="picker-recent"]')[0]!
    expect(row.text()).toContain('Not answering')
    expect(row.attributes('aria-disabled')).toBeUndefined()

    await row.trigger('click')
    expect(asked()).toEqual(['/home/me/last', '/home/me/share'])
    await wire.fail('fs.listDirs', -32010, 'dir_slow', '/home/me/share does not answer')
    await flushPromises()
    expect(wrapper.find('[data-testid="picker-error"]').text()).toContain('does not answer')
  })

  it('is one tab stop, and the arrows move inside it', async () => {
    await open(OWN)
    await answerRecent(used(OWN), used('/home/me/a'), used('/home/me/b'))
    const tabs = (): (string | undefined)[] => wrapper.findAll('[data-testid="picker-recent"]').map((row) => row.attributes('tabindex'))
    expect(tabs()).toEqual(['0', '-1', '-1'])
    await wrapper.findAll('[data-testid="picker-recent"]')[0]!.trigger('keydown', { key: 'ArrowDown' })
    expect(tabs()).toEqual(['-1', '0', '-1'])
    expect(document.activeElement?.getAttribute('data-root')).toBe('/home/me/a')
  })
})

it.each(['ctrlKey', 'metaKey'])('%s+Enter starts in the directory on screen, also from the list', async (modifier) => {
  await open(OWN)
  await wire.answer('fs.listDirs', { ...dir(OWN), entries: [{ name: 'lib', path: `${OWN}/lib`, project: false, readable: true }] })
  await wrapper.find('[data-testid="picker-list"]').trigger('keydown', { key: 'Enter', [modifier]: true })
  expect(asked()).toEqual([OWN])
  expect(wire.sent('workspace.open').map((frame) => frame.params)).toMatchObject([{ root: OWN, browse: true }])
})

describe('starting with a path typed and not gone to yet', () => {
  const type = (path: string) => wrapper.find('[data-testid="picker-path"]').setValue(path)
  const started = (): unknown[] => wire.sent('workspace.open').map((frame) => (frame.params as { root?: string }).root)

  beforeEach(async () => {
    await open(OWN)
    await wire.answer('fs.listDirs', dir(OWN))
    await type('/home/me/typed')
  })

  it.each([
    ['Ctrl+Enter', () => wrapper.find('[data-testid="picker-path"]').trigger('keydown', { key: 'Enter', ctrlKey: true })],
    ['the button', () => wrapper.find('[data-testid="picker-start"]').trigger('click')],
  ])('%s goes there first and starts there', async (_, press) => {
    await press()
    expect(asked()).toEqual([OWN, '/home/me/typed'])
    expect(started()).toEqual([])
    await wire.answer('fs.listDirs', dir('/home/me/typed'))
    await flushPromises()
    expect(started()).toEqual(['/home/me/typed'])
  })

  it('starts nowhere when that path cannot be listed', async () => {
    await wrapper.find('[data-testid="picker-start"]').trigger('click')
    await wire.fail('fs.listDirs', -32004, 'dir_not_found', 'no directory at /home/me/typed')
    await flushPromises()
    expect(started()).toEqual([])
    expect(wrapper.find('[data-testid="picker-error"]').text()).toContain('no directory at /home/me/typed')
  })

  it('starts nowhere while a directory is loading', async () => {
    await wrapper.find('form.path').trigger('submit')
    expect(wrapper.find('[data-testid="picker-start"]').attributes('disabled')).toBeDefined()
    await wrapper.find('[data-testid="picker-list"]').trigger('keydown', { key: 'Enter', ctrlKey: true })
    await wire.answer('fs.listDirs', dir('/home/me/typed'))
    await flushPromises()
    expect(asked()).toEqual([OWN, '/home/me/typed'])
    expect(started()).toEqual([])
  })
})
