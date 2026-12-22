import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { PastedDocument, PastedImage } from '../../lib/paste'
import type { CommandInfo } from '../../stores/session'
import Composer from '../Composer.vue'

const PNG_BYTES = Uint8Array.from([0x89, 0x50, 0x4e, 0x47, 0x0d, 0x0a, 0x1a, 0x0a])

function pngFile(name = 'shot.png'): File {
  return new File([PNG_BYTES], name, { type: 'image/png' })
}

function clipboardItem(file: File) {
  return { kind: 'file', type: file.type, getAsFile: () => file }
}

const compact: CommandInfo = { name: 'compact', description: 'Compact', source: 'builtin', runsIn: 'server' }

function mountComposer(props: Record<string, unknown> = {}) {
  return mount(Composer, { props: { modelValue: '', busy: false, commands: [], ...props } })
}

async function typeInto(wrapper: ReturnType<typeof mountComposer>, modelValue: string) {
  await wrapper.setProps({ modelValue })
  await flushPromises()
}

describe('Composer @file popup (WEB-5b)', () => {
  it('opens fs.search on a trailing mention and Enter accepts the highlighted file', async () => {
    const searchFiles = vi.fn(async (query: string) => (query === 'sr' ? ['src/a.rs', 'src/b.rs'] : []))
    const wrapper = mountComposer({ searchFiles })
    await typeInto(wrapper, '@sr')
    const items = wrapper.findAll('[data-testid="file-suggestions"] li')
    expect(searchFiles).toHaveBeenCalledWith('sr')
    expect(items).toHaveLength(2)
    await wrapper.find('[data-testid="composer-input"]').trigger('keydown', { key: 'Enter' })
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['@src/a.rs '])
    expect(wrapper.emitted('send')).toBeUndefined()
  })

  it('shares the keyboard: arrows cycle, Tab completes second, closing edge drops the popup', async () => {
    const searchFiles = vi.fn(async () => ['src/a.rs', 'src/b.rs'])
    const wrapper = mountComposer({ searchFiles })
    await typeInto(wrapper, '@a')
    const input = wrapper.find('[data-testid="composer-input"]')
    await input.trigger('keydown', { key: 'ArrowDown' })
    await input.trigger('keydown', { key: 'Tab' })
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['@src/b.rs '])
    await typeInto(wrapper, '@src/b.rs ')
    expect(wrapper.find('[data-testid="file-suggestions"]').exists()).toBe(false)
  })

  it('the slash popup owns the line, and a failed search shows nothing', async () => {
    const searchFiles = vi.fn(async () => {
      throw new Error('transport closed')
    })
    const wrapper = mountComposer({ searchFiles, commands: [compact] })
    await typeInto(wrapper, '/co')
    expect(searchFiles).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="command-suggestions"]').exists()).toBe(true)
    await typeInto(wrapper, '@co')
    expect(searchFiles).toHaveBeenCalledWith('co')
    expect(wrapper.find('[data-testid="file-suggestions"]').exists()).toBe(false)
  })
})

describe('Enter on a half-typed command', () => {
  const rows: CommandInfo[] = [
    { name: 'context', source: 'builtin', runsIn: 'server', aliases: ['tokens'] },
    { name: 'stats', source: 'file', runsIn: 'server' },
    { name: 'status', source: 'builtin', runsIn: 'server' },
  ]

  async function enter(modelValue: string, before: string[] = []) {
    const wrapper = mountComposer({ commands: rows, modelValue })
    for (const key of [...before, 'Enter']) await wrapper.find('[data-testid="composer-input"]').trigger('keydown', { key })
    return { filled: wrapper.emitted('update:modelValue')?.at(-1)?.[0], sent: wrapper.emitted('send')?.[0]?.[0] }
  }

  it('takes the highlighted row instead of sending the fragment to the model', async () => {
    expect(await enter('/stat')).toEqual({ filled: '/stats ', sent: undefined })
    expect(await enter('/stat', ['ArrowDown'])).toEqual({ filled: '/status ', sent: undefined })
    expect(await enter('/STATUS')).toEqual({ filled: '/status ', sent: undefined })
  })

  it('sends a name typed in full, by its own spelling or another one, and one no row starts with', async () => {
    expect(await enter('/status')).toEqual({ filled: undefined, sent: '/status' })
    expect(await enter('/tokens')).toEqual({ filled: undefined, sent: '/tokens' })
    expect(await enter('/statsu')).toEqual({ filled: undefined, sent: '/statsu' })
  })

  it('offers a row under each of its spellings', async () => {
    const wrapper = mountComposer({ commands: rows, modelValue: '/tok' })
    expect(wrapper.findAll('[data-testid="command-suggestions"] .cmd').map((n) => n.text())).toEqual(['/context'])
  })
})

describe('Composer image paste (WEB-5b)', () => {
  it('a pasted raster previews as a chip and rides the send payload', async () => {
    const wrapper = mountComposer({ modelValue: 'look' })
    await wrapper.find('[data-testid="composer-input"]').trigger('paste', { clipboardData: { items: [clipboardItem(pngFile())] } })
    await flushPromises()
    const chip = wrapper.find('[data-testid="paste-chips"] img')
    expect(chip.exists()).toBe(true)
    expect(chip.attributes('src')).toMatch(/^data:image\/png;base64,/)
    await wrapper.find('[data-testid="composer-send"]').trigger('click')
    const send = wrapper.emitted('send')?.[0]
    expect(send?.[0]).toBe('look')
    expect(send?.[2]).toEqual([{ name: 'shot.png', mime: 'image/png', data: btoa(String.fromCharCode(...PNG_BYTES)) }])
  })

  it('text pastes fall through and a chip is removable', async () => {
    const wrapper = mountComposer({ modelValue: 'look' })
    await wrapper.find('[data-testid="composer-input"]').trigger('paste', {
      clipboardData: { items: [{ kind: 'string', type: 'text/plain', getAsFile: () => null }] },
    })
    await flushPromises()
    expect(wrapper.find('[data-testid="paste-chips"]').exists()).toBe(false)
    await wrapper.find('[data-testid="composer-input"]').trigger('paste', { clipboardData: { items: [clipboardItem(pngFile())] } })
    await flushPromises()
    await wrapper.find('[data-testid="paste-chip-remove"]').trigger('click')
    expect(wrapper.find('[data-testid="paste-chips"]').exists()).toBe(false)
  })

  it('chips outlive a draft deleted by hand and go with the accepted send', async () => {
    const wrapper = mountComposer({ modelValue: 'look' })
    await wrapper.find('[data-testid="composer-input"]').trigger('paste', { clipboardData: { items: [clipboardItem(pngFile())] } })
    await flushPromises()
    expect(wrapper.find('[data-testid="paste-chips"]').exists()).toBe(true)
    await typeInto(wrapper, 'edited')
    expect(wrapper.find('[data-testid="paste-chips"]').exists()).toBe(true)
    await typeInto(wrapper, '')
    expect(wrapper.find('[data-testid="paste-chips"]').exists()).toBe(true)

    await typeInto(wrapper, 'look again')
    await wrapper.find('[data-testid="composer-send"]').trigger('click')
    const [, , images, documents] = wrapper.emitted('send')?.[0] as [string, string, PastedImage[], PastedDocument[]]
    // One added while the send is on its way stays for the next message.
    await wrapper.find('[data-testid="composer-input"]').trigger('paste', { clipboardData: { items: [clipboardItem(pngFile('next.png'))] } })
    await flushPromises()
    wrapper.vm.accepted('', images, documents)
    await flushPromises()
    expect(wrapper.findAll('[data-testid="paste-chips"] img').map((img) => img.attributes('alt'))).toEqual(['next.png'])
  })

  it('attachments and collapsed pastes stay with the session they were put in', async () => {
    setActivePinia(createPinia())
    const long = Array.from({ length: 12 }, (_, i) => `line ${i}`).join('\n')
    const wrapper = mountComposer({ sessionId: 's1' })
    const input = wrapper.find('[data-testid="composer-input"]')
    await input.trigger('paste', { clipboardData: { items: [clipboardItem(pngFile())] } })
    await input.trigger('paste', { clipboardData: { items: [], getData: () => long } })
    await flushPromises()
    const chip = wrapper.emitted('update:modelValue')?.at(-1)?.[0] as string
    await typeInto(wrapper, chip)

    await wrapper.setProps({ modelValue: 'another matter', sessionId: 's2' })
    expect(wrapper.find('[data-testid="paste-chips"]').exists()).toBe(false)

    await wrapper.setProps({ modelValue: chip, sessionId: 's1' })
    expect(wrapper.findAll('[data-testid="paste-chips"] img')).toHaveLength(1)
    await wrapper.find('[data-testid="composer-send"]').trigger('click')
    expect(wrapper.emitted('send')?.[0]?.[0]).toBe(long)

    // The answer comes after the reader moved on again.
    const [, , images, documents] = wrapper.emitted('send')?.[0] as [string, string, PastedImage[], PastedDocument[]]
    await wrapper.setProps({ modelValue: 'another matter', sessionId: 's2' })
    wrapper.vm.accepted('s1', images, documents)
    await wrapper.setProps({ modelValue: '', sessionId: 's1' })
    expect(wrapper.find('[data-testid="paste-chips"]').exists()).toBe(false)
  })

  it('mid-turn a pasted image rides queue and steer as well as interrupt', async () => {
    for (const delivery of ['queue', 'steer', 'interrupt'] as const) {
      const busy = mountComposer({ modelValue: 'look', busy: true })
      await busy.find('[data-testid="composer-input"]').trigger('paste', { clipboardData: { items: [clipboardItem(pngFile())] } })
      await flushPromises()
      await busy.find('[data-testid="composer-delivery"]').setValue(delivery)
      await flushPromises()
      const send = busy.find('[data-testid="composer-send"]')
      expect(send.attributes('disabled')).toBeUndefined()
      await send.trigger('click')
      const emitted = busy.emitted('send')?.[0]
      expect(emitted?.[1]).toBe(delivery)
      expect(emitted?.[2]).toEqual([{ name: 'shot.png', mime: 'image/png', data: btoa(String.fromCharCode(...PNG_BYTES)) }])
    }
  })

  it('mid-turn the image cap and the kind filter still hold', async () => {
    const busy = mountComposer({ modelValue: 'look', busy: true })
    const svg = new File(['<svg/>'], 'art.svg', { type: 'image/svg+xml' })
    const items = [clipboardItem(svg), ...['1', '2', '3', '4', '5'].map((n) => clipboardItem(pngFile(`${n}.png`)))]
    await busy.find('[data-testid="composer-input"]').trigger('paste', { clipboardData: { items } })
    await flushPromises()
    await busy.find('[data-testid="composer-delivery"]').setValue('queue')
    await busy.find('[data-testid="composer-send"]').trigger('click')
    const images = busy.emitted('send')?.[0]?.[2] as Array<{ name: string }>
    expect(images.map((image) => image.name)).toEqual(['1.png', '2.png', '3.png', '4.png'])
  })

  it('mirrors the server law: an image never rides a /command, busy or idle', async () => {
    for (const busy of [false, true]) {
      const command = mountComposer({ modelValue: '/model sonnet', busy })
      await command.find('[data-testid="composer-input"]').trigger('paste', { clipboardData: { items: [clipboardItem(pngFile())] } })
      await flushPromises()
      const send = command.find('[data-testid="composer-send"]')
      expect(send.attributes('disabled')).toBeDefined()
      expect(send.attributes('title')).toBe('Images ride a prose prompt; a /command or !bang takes none.')
    }
  })
})

describe('Composer @search debounce (WEB-5-P3 client half)', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })
  afterEach(() => {
    vi.useRealTimers()
  })

  async function typePartial(wrapper: ReturnType<typeof mountComposer>, value: string, gapMs: number) {
    if (gapMs > 0) await vi.advanceTimersByTimeAsync(gapMs)
    await wrapper.setProps({ modelValue: value })
    await flushPromises()
  }

  it('five partials inside 120 ms send exactly the first and the last searches, and the popup shows the last answer', async () => {
    const searchFiles = vi.fn(async (query: string) => [query])
    const wrapper = mountComposer({ searchFiles })
    await typePartial(wrapper, '@a', 0) // leading edge: the first `@` opens at once
    await typePartial(wrapper, '@ab', 20)
    await typePartial(wrapper, '@abc', 20)
    await typePartial(wrapper, '@abcd', 20)
    await typePartial(wrapper, '@abcde', 20)
    expect(searchFiles).toHaveBeenCalledTimes(1) // every follow-up partial is still windowed
    await vi.advanceTimersByTimeAsync(120) // the window closes: one trailing search, newest partial
    await flushPromises()
    expect(searchFiles).toHaveBeenCalledTimes(2)
    expect(searchFiles.mock.calls.map((call) => call[0])).toEqual(['a', 'abcde'])
    const items = wrapper.findAll('[data-testid="file-suggestions"] li')
    expect(items.map((item) => item.text())).toEqual(['abcde'])
    wrapper.unmount()
  })

  it('a stale answer that arrives after a newer search was dispatched is dropped (the fileSeq latch)', async () => {
    let releaseStale: (found: string[]) => void = () => {}
    const searchFiles = vi.fn((query: string) => {
      if (query === 'a') return new Promise<string[]>((resolve) => { releaseStale = resolve })
      return Promise.resolve([query])
    })
    const wrapper = mountComposer({ searchFiles })
    await typePartial(wrapper, '@a', 0) // leading search, left unresolved
    await typePartial(wrapper, '@ab', 20)
    await vi.advanceTimersByTimeAsync(120)
    await flushPromises()
    expect(searchFiles).toHaveBeenCalledTimes(2)
    expect(wrapper.findAll('[data-testid="file-suggestions"] li').map((item) => item.text())).toEqual(['ab'])
    releaseStale(['stale answer']) // the superseded search lands late
    await flushPromises()
    expect(wrapper.findAll('[data-testid="file-suggestions"] li').map((item) => item.text())).toEqual(['ab'])
    wrapper.unmount()
  })

  it('a null partial cancels the pending trailing search and resets the window', async () => {
    const searchFiles = vi.fn(async (query: string) => [query])
    const wrapper = mountComposer({ searchFiles })
    await typePartial(wrapper, '@a', 0) // leading search
    await typePartial(wrapper, '@ab', 20) // trailing search now pending
    await typePartial(wrapper, '@ab ', 20) // the closing edge: partial goes null
    expect(wrapper.find('[data-testid="file-suggestions"]').exists()).toBe(false)
    await vi.advanceTimersByTimeAsync(240)
    await flushPromises()
    expect(searchFiles).toHaveBeenCalledTimes(1) // the pending trailing search never ran
    await typePartial(wrapper, '@ac', 20) // window reset: the next partial leads at once
    expect(searchFiles).toHaveBeenCalledTimes(2)
    expect(searchFiles.mock.calls[1]?.[0]).toBe('ac')
    wrapper.unmount()
  })

  it('unmount clears the pending timer — no search runs from a dead composer', async () => {
    const searchFiles = vi.fn(async (query: string) => [query])
    const wrapper = mountComposer({ searchFiles })
    await typePartial(wrapper, '@a', 0)
    await typePartial(wrapper, '@ab', 20)
    wrapper.unmount()
    await vi.advanceTimersByTimeAsync(240)
    await flushPromises()
    expect(searchFiles).toHaveBeenCalledTimes(1)
  })
})

describe('Composer @agent popup (C-AGT-4.d)', () => {
  // Each row is two sibling spans (keyword + description); the DOM text runs
  // them together, so join per span to assert the row's two halves at once.
  const label = (li: { findAll: (selector: string) => Array<{ text(): string }> }) =>
    li.findAll('span').map((span) => span.text()).join(' ')

  it('screens the launch roster on an @agent: partial and Enter inserts the keyword', async () => {
    const agentRoster = () => ['reviewer', 'researcher', 'tester']
    const searchFiles = vi.fn(async () => ['src/a.rs'])
    const wrapper = mountComposer({ agentRoster, searchFiles })
    await typeInto(wrapper, '@agent:res')
    const items = wrapper.findAll('[data-testid="agent-suggestions"] li')
    expect(items.map(label)).toEqual(['agent:researcher delegate this prompt'])
    expect(searchFiles).not.toHaveBeenCalled()
    await wrapper.find('[data-testid="composer-input"]').trigger('keydown', { key: 'Enter' })
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['@agent:researcher '])
    expect(wrapper.emitted('send')).toBeUndefined()
  })

  it('sorts the full roster and Tab accepts the highlighted second row', async () => {
    const agentRoster = () => ['tester', 'reviewer', 'researcher']
    const wrapper = mountComposer({ agentRoster })
    await typeInto(wrapper, '@agent:')
    const items = wrapper.findAll('[data-testid="agent-suggestions"] li')
    expect(items.map(label)).toEqual([
      'agent:researcher delegate this prompt',
      'agent:reviewer delegate this prompt',
      'agent:tester delegate this prompt',
    ])
    const input = wrapper.find('[data-testid="composer-input"]')
    await input.trigger('keydown', { key: 'ArrowDown' })
    await input.trigger('keydown', { key: 'Tab' })
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual(['@agent:reviewer '])
  })

  it('an unmatched partial hands the line back to the file search, as @mcp: does', async () => {
    const agentRoster = () => ['reviewer']
    const searchFiles = vi.fn(async (query: string) => (query === 'agent:nope' ? ['nope.txt'] : []))
    const wrapper = mountComposer({ agentRoster, searchFiles })
    await typeInto(wrapper, '@agent:nope')
    expect(wrapper.find('[data-testid="agent-suggestions"]').exists()).toBe(false)
    expect(searchFiles).toHaveBeenCalledWith('agent:nope')
    expect(wrapper.find('[data-testid="file-suggestions"]').exists()).toBe(true)
  })

  it('a view without the roster prop keeps the pre-C-AGT-4.d file behaviour', async () => {
    const searchFiles = vi.fn(async () => ['src/a.rs'])
    const wrapper = mountComposer({ searchFiles })
    await typeInto(wrapper, '@agent:rev')
    expect(wrapper.find('[data-testid="agent-suggestions"]').exists()).toBe(false)
    expect(searchFiles).toHaveBeenCalledWith('agent:rev')
  })
})

/**
 * M42 (cc-review-1111): the textarea already owned the highlight — arrows,
 * Tab and Enter complete a row, and `aria-activedescendant` rides the
 * selection — but the combobox never named the listbox it opens. Screen
 * readers announce "listbox" only when `aria-controls` points at the live
 * one, so the association attribute, not the keyboard, was the real gap.
 */
describe('Composer combobox association (M42)', () => {
  const input = (wrapper: ReturnType<typeof mountComposer>) => wrapper.find('[data-testid="composer-input"]')

  it('a commands popup names itself to the combobox, id and all', async () => {
    const wrapper = mountComposer({ commands: [compact] })
    await typeInto(wrapper, '/co')
    expect(input(wrapper).attributes('aria-controls')).toBe('composer-list-commands')
    expect(wrapper.find('[data-testid="command-suggestions"]').attributes('id')).toBe('composer-list-commands')
  })

  it('the file popup takes over the association, and the closing edge drops it', async () => {
    const searchFiles = vi.fn(async () => ['src/a.rs'])
    const wrapper = mountComposer({ searchFiles })
    await typeInto(wrapper, '@sr')
    expect(input(wrapper).attributes('aria-controls')).toBe('composer-list-files')
    await typeInto(wrapper, '@sr ') // the closing edge: no list, no association
    expect(input(wrapper).attributes('aria-controls')).toBeUndefined()
  })
})
