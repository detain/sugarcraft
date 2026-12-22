import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { Wire } from '../../../stores/agents/__tests__/harness'
import ContextPanel from '../ContextPanel.vue'

/**
 * Editing an instruction file from the Context panel. The editor starts from
 * the file's text, names it by its row's `entry` and never by a path, and
 * saves under the revision that text had. A client without the write scope is
 * offered no Edit, and neither is a row that is no file on the server.
 */

let wire: Wire

const PROJECT = '/repo/CLAUDE.md'
const PERSONAL = '/home/op/.candy-code/AGENTS.md'

const SOURCES = {
  instructionFiles: [
    { path: PROJECT, bytes: 2048, tier: 'project', entry: 'e-project' },
    { path: PERSONAL, bytes: 512, tier: 'personal', entry: 'e-personal' },
    { path: 'https://example.org/rules.md', bytes: 64, tier: 'project' },
  ],
  memorySections: [],
  skills: [],
  mcp: {
    status: 'trusted', error: null, skipped: [],
    userStatus: 'absent', userError: null, userSkipped: [],
    servers: [],
  },
  untrusted: [],
  breakdown: {
    window: 131072,
    sections: [],
    toolCount: 0,
    toolTokens: 0,
    historyTokens: 0,
    historyMessages: 0,
    uiOnlyRows: 0,
    largest: [],
    lastCache: null,
    sessionCache: null,
    pruning: null,
    cacheBreaks: null,
  },
}

const MODAL = '[data-testid="instruction-edit-modal"]'
const TEXT = '[data-testid="instruction-edit-text"]'
const SAVE = '[data-testid="instruction-edit-save"]'
const ERROR = '[data-testid="instruction-edit-error"]'
const CANCEL = '[data-testid="instruction-edit-cancel"]'
const AGAIN = '[data-testid="instruction-edit-again"]'
const BACKDROP = '[data-testid="instruction-edit-backdrop"]'

async function openPanel(scopes: string[] = ['read', 'write', 'approve', 'admin']) {
  await wire.connect(() => {}, { principal: { kind: 'owner', scopes } })
  const wrapper = mount(ContextPanel, { props: { sessionId: 's1' } })
  await flushPromises()
  await wire.answer('context.sources', SOURCES)
  await flushPromises()
  return wrapper
}

type Panel = Awaited<ReturnType<typeof openPanel>>

/** Edit on $path's row, and the file's text as the server answers it. */
async function openEditor(wrapper: Panel, path = PROJECT, content = 'one\ntwo\n', revision = 'r1') {
  await wrapper.find(`[data-testid="context-edit-${path}"]`).trigger('click')
  await flushPromises()
  await wire.answer('context.instructionRead', { entry: 'e', bytes: content.length, revision, content })
  await flushPromises()
}

const value = (wrapper: Panel) => wrapper.find<HTMLTextAreaElement>(TEXT).element.value
const lastSave = () => wire.sent('context.instructionWrite').at(-1)?.params as Record<string, unknown>

beforeEach(() => {
  vi.unstubAllGlobals()
  setActivePinia(createPinia())
  wire = new Wire()
  try {
    globalThis.localStorage?.clear()
  } catch {
    // no storage
  }
})

describe('ContextPanel instruction editing', () => {
  it('offers Edit only to a client that may write, and only for a file of the server', async () => {
    const writable = await openPanel()
    expect(writable.findAll('[data-testid^="context-edit-"]').map((button) => button.attributes('data-testid'))).toEqual([`context-edit-${PROJECT}`, `context-edit-${PERSONAL}`])

    const readonly = await openPanel(['read'])
    expect(readonly.find('[data-testid^="context-edit-"]').exists()).toBe(false)
  })

  it('starts from the text of the file and saves under its revision', async () => {
    const wrapper = await openPanel()
    await openEditor(wrapper)
    expect(wire.sent('context.instructionRead').at(-1)?.params).toEqual({ sessionId: 's1', entry: 'e-project' })
    expect(value(wrapper)).toBe('one\ntwo\n')
    expect(wrapper.find(SAVE).attributes('disabled'), 'nothing to save yet').toBeDefined()

    await wrapper.find(TEXT).setValue('one\n2\n')
    await wrapper.find(SAVE).trigger('click')
    await flushPromises()
    const sent = { ...lastSave() }
    delete sent.idempotencyKey
    expect(sent).toEqual({ sessionId: 's1', entry: 'e-project', content: 'one\n2\n', expectRevision: 'r1' })

    await wire.answer('context.instructionWrite', { path: PROJECT, bytes: 6, mode: 'replace' })
    await flushPromises()
    expect(wrapper.find(MODAL).exists()).toBe(false)
  })

  it('is unchanged again once the edit is taken back, and shows no text before it has it', async () => {
    const wrapper = await openPanel()
    await wrapper.find(`[data-testid="context-edit-${PROJECT}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find(TEXT).exists(), 'an empty box would look like an empty file').toBe(false)
    expect(wrapper.find('[data-testid="instruction-edit-reading"]').exists()).toBe(true)
    await wire.answer('context.instructionRead', { entry: 'e', bytes: 1, revision: 'r1', content: 'a' })
    await flushPromises()
    await wrapper.find(TEXT).setValue('ab')
    expect(wrapper.find(SAVE).attributes('disabled')).toBeUndefined()
    await wrapper.find(TEXT).setValue('a')
    expect(wrapper.find(SAVE).attributes('disabled')).toBeDefined()
  })

  it('keeps the line endings of the file', async () => {
    const wrapper = await openPanel()
    await openEditor(wrapper, PROJECT, 'one\r\ntwo\r\n')
    expect(wrapper.find(SAVE).attributes('disabled'), 'what a textarea does to line endings is no edit').toBeDefined()
    await wrapper.find(TEXT).setValue('one\n2\n')
    await wrapper.find(SAVE).trigger('click')
    await flushPromises()
    expect(lastSave().content).toBe('one\r\n2\r\n')
  })

  it('names a personal file by its own entry', async () => {
    const wrapper = await openPanel()
    await openEditor(wrapper, PERSONAL)
    await wrapper.find(TEXT).setValue('- keep secrets out of the logs\n')
    await wrapper.find(SAVE).trigger('click')
    await flushPromises()
    expect(lastSave()).toMatchObject({ sessionId: 's1', entry: 'e-personal' })
    expect(lastSave()).not.toHaveProperty('path')
  })

  it('a file that changed meanwhile is not overwritten: the text stays, and the file can be loaded again', async () => {
    const confirm = vi.fn(() => true)
    vi.stubGlobal('confirm', confirm)
    const wrapper = await openPanel()
    await openEditor(wrapper)
    await wrapper.find(TEXT).setValue('mine')
    await wrapper.find(SAVE).trigger('click')
    await flushPromises()
    await wire.fail('context.instructionWrite', -32009, 'instruction_changed', 'the file changed')
    await flushPromises()
    expect(wrapper.find(ERROR).text()).toContain('nothing was saved')
    expect(value(wrapper)).toBe('mine')
    // No announcement follows somebody else's change.
    expect(wire.sent('context.sources')).toHaveLength(2)
    await wire.answer('context.sources', SOURCES)

    await wrapper.find(AGAIN).trigger('click')
    await flushPromises()
    expect(confirm).toHaveBeenCalledTimes(1)
    await wire.answer('context.instructionRead', { entry: 'e', bytes: 6, revision: 'r2', content: 'theirs' })
    await flushPromises()
    expect(value(wrapper)).toBe('theirs')
    expect(wrapper.find(ERROR).exists()).toBe(false)
    await wrapper.find(TEXT).setValue('theirs and mine')
    await wrapper.find(SAVE).trigger('click')
    await flushPromises()
    expect(lastSave().expectRevision).toBe('r2')
  })

  it.each([
    ['instruction_too_large', 'at most'],
    ['instruction_symlink', 'is a link'],
    ['instruction_not_text', 'not UTF-8'],
    ['instruction_not_listed', 'no longer in the list'],
  ])('says why a file cannot be opened (%s), and offers nothing to save', async (kind, words) => {
    const wrapper = await openPanel()
    await wrapper.find(`[data-testid="context-edit-${PROJECT}"]`).trigger('click')
    await flushPromises()
    await wire.fail('context.instructionRead', -32009, kind, 'raw')
    await flushPromises()
    expect(wrapper.find(ERROR).text()).toContain(words)
    expect(wrapper.find(TEXT).exists()).toBe(false)
    expect(wrapper.find(SAVE).attributes('disabled')).toBeDefined()
  })

  it('refuses a text over the size limit before sending it, counted in bytes', async () => {
    const wrapper = await openPanel()
    await openEditor(wrapper)
    await wrapper.find(TEXT).setValue('é'.repeat(30_721))
    await wrapper.find(SAVE).trigger('click')
    expect(wrapper.find(ERROR).text()).toContain('61,440')
    expect(wire.sent('context.instructionWrite')).toHaveLength(0)
  })

  it('an edit stays with the session it was opened in when the page shows another', async () => {
    const wrapper = await openPanel()
    await openEditor(wrapper)
    await wrapper.find(TEXT).setValue('mine')
    await wrapper.setProps({ sessionId: 's2' })
    await flushPromises()
    expect(wire.sent('context.sources').at(-1)?.params).toEqual({ sessionId: 's2' })
    expect(value(wrapper)).toBe('mine')
    await wrapper.find(SAVE).trigger('click')
    await flushPromises()
    expect(lastSave()).toMatchObject({ sessionId: 's1', entry: 'e-project' })
  })
})

describe('leaving the instruction editor', () => {
  it('declares itself modal', async () => {
    const wrapper = await openPanel()
    await openEditor(wrapper)
    expect(wrapper.find(MODAL).attributes('aria-modal')).toBe('true')
  })

  it.each([
    ['Escape', (wrapper: Panel) => wrapper.find(MODAL).trigger('keydown', { key: 'Escape' })],
    ['a click beside it', (wrapper: Panel) => wrapper.find(BACKDROP).trigger('click')],
    ['Cancel', (wrapper: Panel) => wrapper.find(CANCEL).trigger('click')],
  ])('%s closes it while nothing was changed', async (_, act) => {
    const confirm = vi.fn(() => false)
    vi.stubGlobal('confirm', confirm)
    const wrapper = await openPanel()
    await openEditor(wrapper)
    await act(wrapper)
    expect(wrapper.find(MODAL).exists()).toBe(false)
    expect(confirm).not.toHaveBeenCalled()
    expect(wire.sent('context.instructionWrite')).toHaveLength(0)
  })

  it('changed text is not lost to Escape without a question, nor to a click beside it', async () => {
    const confirm = vi.fn(() => false)
    vi.stubGlobal('confirm', confirm)
    const wrapper = await openPanel()
    await openEditor(wrapper)
    await wrapper.find(TEXT).setValue('mine')
    await wrapper.find(BACKDROP).trigger('click')
    expect(confirm).not.toHaveBeenCalled()
    await wrapper.find(MODAL).trigger('keydown', { key: 'Escape' })
    expect(confirm).toHaveBeenCalledTimes(1)
    expect(value(wrapper)).toBe('mine')

    confirm.mockReturnValue(true)
    await wrapper.find(MODAL).trigger('keydown', { key: 'Escape' })
    expect(wrapper.find(MODAL).exists()).toBe(false)
  })
})
