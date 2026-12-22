import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { createMemoryHistory } from 'vue-router'
import { createAppRouter } from '../../router'
import { Wire } from '../../stores/agents/__tests__/harness'
import { useNewSessionStore } from '../../stores/newSession'
import { useSessionsStore } from '../../stores/sessions'
import DirectoryPicker from '../DirectoryPicker.vue'

/** The directory picker's filter: narrowed here, and by the server where its listing was cut. */

const ROOT = '/home/me/src'
const HELLO = { features: { methods: [], events: [], dirBrowse: { enabled: true, root: '/home/me' } }, server: { version: '1', connectionId: 'c1', root: ROOT, pid: 1 } }

let wire: Wire
let wrapper: VueWrapper

function dir(path: string, names: string[], truncated = false): Record<string, unknown> {
  return { root: '/home/me', path, parent: '/home/me', entries: names.map((name) => ({ name, path: `${path}/${name}`, project: false, readable: true })), truncated, readable: true, project: false }
}

const rows = (): (string | undefined)[] => wrapper.findAll('[data-testid="picker-entry"]').map((row) => row.attributes('data-name'))
const asked = (): Record<string, unknown>[] => wire.sent('fs.listDirs').map((frame) => frame.params as Record<string, unknown>)
const type = (text: string): Promise<void> => wrapper.find('[data-testid="picker-filter"]').setValue(text)

async function open(names: string[], truncated = false): Promise<void> {
  const pinia = createPinia()
  setActivePinia(pinia)
  wire = new Wire()
  await wire.connect(() => useSessionsStore(), HELLO)
  wrapper = mount(DirectoryPicker, { global: { plugins: [pinia, createAppRouter(createMemoryHistory())] }, attachTo: document.body })
  void useNewSessionStore().start()
  await flushPromises()
  await wire.answer('workspace.recent', { items: [] })
  await flushPromises()
  await wire.answer('fs.listDirs', dir(ROOT, names, truncated))
  await flushPromises()
}

async function pause(): Promise<void> {
  vi.advanceTimersByTime(200)
  await flushPromises()
}

beforeEach(() => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'], shouldAdvanceTime: true, advanceTimeDelta: 1 }))
afterEach(() => {
  wrapper.unmount()
  vi.useRealTimers()
})

it('narrows a whole listing here, in any case, and asks nobody', async () => {
  await open(['alpha', 'Beta', 'notes'])
  await type('BE')
  expect(rows()).toEqual(['Beta'])
  await type('zz')
  expect(rows()).toEqual([])
  expect(wrapper.text()).toContain('No subdirectory matches the filter.')
  await pause()
  expect(asked()).toHaveLength(1)
})

it('asks the server where the listing was cut, once the typing pauses', async () => {
  await open(['a-one', 'a-two'], true)
  await type('n')
  await type('ne')
  expect(rows()).toEqual(['a-one'])
  expect(asked()).toHaveLength(1)
  await pause()
  expect(asked().slice(1)).toEqual([{ path: ROOT, showHidden: false, filter: 'ne' }])
  await wire.answer('fs.listDirs', dir(ROOT, ['a-one', 'needle', 'nest']))
  await flushPromises()
  expect(rows()).toEqual(['a-one', 'needle', 'nest'])

  // All of them are here now, so a longer filter is settled here...
  await type('need')
  await pause()
  expect(rows()).toEqual(['needle'])
  expect(asked()).toHaveLength(2)
  // ...and one it does not cover is asked again.
  await type('x')
  await pause()
  expect(asked()).toHaveLength(3)
})

it('drops an answer for a filter or a directory no longer on screen', async () => {
  await open(['a'], true)
  await type('old')
  await pause()
  await type('new')
  await wire.answer('fs.listDirs', dir(ROOT, ['old-and-new']))
  await flushPromises()
  expect(rows()).toEqual([])
})

it('is reached by typing in the list, opens the first match on Enter, and starts empty there', async () => {
  await open(['alpha', 'beta'])
  await wrapper.find('[data-testid="picker-list"]').trigger('keydown', { key: 'b' })
  const filter = wrapper.find('[data-testid="picker-filter"]')
  expect(document.activeElement).toBe(filter.element)
  expect((filter.element as HTMLInputElement).value).toBe('b')
  expect(rows()).toEqual(['beta'])

  await filter.trigger('keydown', { key: 'Enter' })
  expect(asked().at(-1)).toEqual({ path: `${ROOT}/beta`, showHidden: false })
  await wire.answer('fs.listDirs', dir(`${ROOT}/beta`, ['inner']))
  await flushPromises()
  expect((filter.element as HTMLInputElement).value).toBe('')
  expect(rows()).toEqual(['inner'])
})
