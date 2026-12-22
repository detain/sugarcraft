/**
 * The rewind dialog: the terminal's three choices (conversation, files, both)
 * for any prompt the server still has a checkpoint for.
 */
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { Wire } from '../grid/__tests__/harness'
import SessionView from '../../views/SessionView.vue'
import Transcript from '../Transcript.vue'
import { useLayoutStore } from '../../stores/layout'
import { useSessionStore } from '../../stores/session'

let wire: Wire
const at = (name: string): string => `[data-testid="${name}"]`
const snapshot = { sessionId: 's1', status: 'idle', lastSeq: 0, pendingAsks: [], queue: [], messages: [{ id: 'r1', role: 'user', content: 'first prompt', checkpoint: true }] }
const POINTS = [
  { index: 2, messageId: 'r3', prompt: 'second prompt', createdAt: '2026-12-21 10:00:00', files: true },
  { index: 1, messageId: 'r1', prompt: 'first prompt', createdAt: '2026-12-21 09:00:00', files: false },
]

beforeEach(() => {
  setActivePinia(createPinia())
  globalThis.localStorage?.clear()
})

async function opened(): Promise<VueWrapper> {
  wire = await Wire.connect()
  const subscribed = useSessionStore('s1').subscribe()
  wire.answer('session.subscribe', { reset: true, throughSeq: 0, pendingAsks: [], snapshot })
  await subscribed
  return mount(SessionView, { props: { id: 's1' }, attachTo: document.body })
}

async function escEsc(wrapper: VueWrapper): Promise<void> {
  const input = wrapper.find(at('composer-input'))
  await input.trigger('keydown', { key: 'Escape' })
  await input.trigger('keydown', { key: 'Escape' })
}

async function listed(items: unknown[] = POINTS): Promise<void> {
  wire.answer('checkpoints.list', { items })
  await flushPromises()
}

/** Answer the rewind the dialog sent, and the snapshot fetched after it. */
async function settle(result: Record<string, unknown>): Promise<void> {
  wire.answer('command.exec', { rows: [], ...result })
  await flushPromises()
  if ((result.effects as string[]).length > 0) {
    wire.answer('session.subscribe', { reset: true, throughSeq: 1, pendingAsks: [], snapshot: { ...snapshot, messages: [] } })
    await flushPromises()
  }
}

describe('rewind dialog', () => {
  it('Esc Esc with nothing running or typed opens it on the newest prompt', async () => {
    const wrapper = await opened()
    await wrapper.find(at('composer-input')).setValue('half a thought')
    await escEsc(wrapper)
    expect(wrapper.find(at('rewind-dialog')).exists(), 'a draft is not thrown away by a reflex').toBe(false)
    await wrapper.find(at('composer-input')).setValue('')
    await escEsc(wrapper)
    await listed()
    expect(wrapper.findAll(at('rewind-point')).map((row) => row.find('.prompt').text())).toEqual(['second prompt', 'first prompt'])

    expect((document.activeElement as HTMLInputElement).value, 'arrow keys pick a prompt at once').toBe('r3')

    expect(wrapper.find(at('rewind-files-warning')).exists(), 'the conversation alone overwrites nothing').toBe(false)
    await wrapper.find(at('rewind-scope-both')).trigger('change')
    expect(wrapper.find(at('rewind-files-warning')).text(), 'before the count is known').toContain('files created since are deleted')
    expect(wire.sent('checkpoints.changes').at(-1)?.params).toEqual({ sessionId: 's1', messageId: 'r3' })
    wire.answer('checkpoints.changes', { overwritten: 12, deleted: 3 })
    await flushPromises()
    expect(wrapper.find(at('rewind-files-warning')).text()).toContain('12 to overwrite, 3 to delete')
    await wrapper.find(at('rewind-confirm')).trigger('click')
    expect(wire.sent('command.exec').at(-1)?.params).toMatchObject({ name: 'rewind', args: '--to r3 --both' })
    await settle({ effects: ['restore-checkpoint'], effectData: { draft: 'second prompt' } })
    expect(wrapper.find(at('rewind-dialog')).exists()).toBe(false)
    expect(useLayoutStore().draft('s1'), 'the prompt is back to edit, as in the terminal').toBe('second prompt')
    wrapper.unmount()
  })

  it('a row opens it on its own prompt, and one without captured files offers only the conversation', async () => {
    const wrapper = await opened()
    wrapper.findComponent(Transcript).vm.$emit('rewind', { kind: 'user', key: 'r1', messageId: 'r1', content: 'first prompt' })
    await flushPromises()
    await listed()
    expect(wrapper.find(at('rewind-scope-files')).attributes('disabled')).toBeDefined()
    expect(wrapper.find(at('rewind-no-files')).exists()).toBe(true)
    await wrapper.find(at('rewind-confirm')).trigger('click')
    expect(wire.sent('command.exec').at(-1)?.params).toMatchObject({ args: '--to r1 --chat' })
    wrapper.unmount()
  })

  it('restoring only the files leaves the draft alone; restoring the conversation says it will not', async () => {
    const wrapper = await opened()
    useLayoutStore().setDraft('s1', 'unsent typing')
    wrapper.findComponent(Transcript).vm.$emit('rewind', { kind: 'user', key: 'r3', messageId: 'r3', content: 'second prompt' })
    await flushPromises()
    await listed()
    expect(wrapper.find(at('rewind-draft')).exists()).toBe(true)
    await wrapper.find(at('rewind-scope-files')).trigger('change')
    wire.answer('checkpoints.changes', { overwritten: null, deleted: null })
    await flushPromises()
    expect(wrapper.find(at('rewind-files-warning')).text(), 'nothing would be overwritten').toBe('The files cannot be put back as things stand. Trying changes nothing and says why.')
    expect(wrapper.find(at('rewind-draft')).exists()).toBe(false)
    await wrapper.find(at('rewind-confirm')).trigger('click')
    expect(wire.sent('command.exec').at(-1)?.params).toMatchObject({ args: '--to r3 --files' })
    await settle({ effects: [] })
    expect(useLayoutStore().draft('s1')).toBe('unsent typing')
    wrapper.unmount()
  })

  it('a prompt whose checkpoint is gone, and a session with none, cannot be confirmed', async () => {
    const wrapper = await opened()
    wrapper.findComponent(Transcript).vm.$emit('rewind', { kind: 'user', key: 'r9', messageId: 'r9', content: 'pruned' })
    await flushPromises()
    await listed()
    expect(wrapper.find(at('rewind-error')).text()).toContain('no longer in the transcript')
    expect(wrapper.find(at('rewind-confirm')).attributes('disabled')).toBeDefined()
    await wrapper.find(at('rewind-dialog')).trigger('keydown', { key: 'Escape' })
    expect(wrapper.find(at('rewind-dialog')).exists()).toBe(false)

    await escEsc(wrapper)
    await listed([])
    expect(wrapper.find(at('rewind-none')).exists()).toBe(true)
    expect(wrapper.find(at('rewind-confirm')).attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })

  it('does not open while a turn runs', async () => {
    const wrapper = await opened()
    wire.event('s1', 'session.status', { status: 'busy' })
    await flushPromises()
    wrapper.findComponent(Transcript).vm.$emit('rewind', { kind: 'user', key: 'r1', messageId: 'r1', content: 'first prompt' })
    await flushPromises()
    expect(wrapper.find(at('rewind-dialog')).exists()).toBe(false)
    expect(wrapper.find(at('session-error')).text()).toContain('running turn')
    wrapper.unmount()
  })
})
