import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { parseUnifiedDiff } from '../../lib/diff'
import { markdownToHtml } from '../../lib/markdown'
import type { ToolItem } from '../../stores/reducer'
import { createState } from '../../stores/reducer'
import Composer from '../Composer.vue'
import DiffView from '../DiffView.vue'
import PermissionCard from '../PermissionCard.vue'
import StatusBar from '../StatusBar.vue'
import ToolCard from '../ToolCard.vue'
import Transcript from '../Transcript.vue'

const DIFF = '--- a/notes.txt\n+++ b/notes.txt\n@@ -1,2 +1,2 @@\n alpha\n-beta\n+gamma\n'

// C-WEB-4: ToolCard, Transcript and their ReasoningFolds read the per-viewer
// transcript store, so every mount in this file needs an active Pinia.
beforeEach(() => {
  setActivePinia(createPinia())
})

function tool(overrides: Partial<ToolItem> = {}): ToolItem {
  return { kind: 'tool', key: 'k', toolCallId: 'c1', name: 'Bash', arguments: { command: 'git status' }, status: 'done', content: 'clean', ...overrides }
}

describe('ToolCard', () => {
  it('is collapsed when it succeeded and opens on click', async () => {
    const wrapper = mount(ToolCard, { props: { item: tool({ durationMs: 1500 }) } })
    expect(wrapper.attributes('data-status')).toBe('done')
    expect(wrapper.text()).toContain('git status')
    expect(wrapper.text()).toContain('1.5 s')
    expect(wrapper.find('[data-testid="tool-output"]').exists()).toBe(false)
    await wrapper.find('button.head').trigger('click')
    expect(wrapper.find('[data-testid="tool-output"]').text()).toBe('clean')
    // UXB-F3: the expanded output region is keyboard-scrollable.
    expect(wrapper.find('[data-testid="tool-output"]').attributes('tabindex')).toBe('0')
  })

  it('paints the live tail outside the collapsed body while the call runs (WEB-4)', () => {
    const wrapper = mount(ToolCard, { props: { item: tool({ status: 'running', content: undefined, progressTail: 'gcc -c a.c', progressSeq: 1, progressTruncated: true }) } })
    const tail = wrapper.find('[data-testid="tool-progress"]')
    expect(tail.exists()).toBe(true)
    expect(tail.text()).toContain('gcc -c a.c')
    expect(tail.text()).toContain('older output dropped')
    expect(wrapper.attributes('data-status')).toBe('running')
    // UXB-F3: the live tail rides the same keyboard-scroll affordance.
    expect(tail.find('pre').attributes('tabindex')).toBe('0')
  })

  it('shows no tail once the call is finished', () => {
    const wrapper = mount(ToolCard, { props: { item: tool({ progressTail: 'stale', progressSeq: 1 }) } })
    expect(wrapper.find('[data-testid="tool-progress"]').exists()).toBe(false)
  })

  /**
   * CW-UXB-F1: the head button's accessible name carried no status token, so
   * assistive tech could not tell running / done / denied / interrupted / error
   * apart (done and interrupted were indistinguishable). A visually-hidden
   * span in the head now carries the raw status token — the house raw-token
   * idiom (TodoPanel, StatusBar) and zero new strings.
   */
  it('names every status token in the head for assistive tech', () => {
    for (const status of ['running', 'done', 'denied', 'interrupted', 'error'] as const) {
      const wrapper = mount(ToolCard, { props: { item: tool({ status }) } })
      const head = wrapper.find('button.head')
      expect(head.find('[data-testid="tool-status"]').text()).toBe(status)
      expect(head.text()).toContain(status)
    }
  })

  it('announces an interrupted call politely while other states stay silent', () => {
    const live = (status: ToolItem['status']) =>
      mount(ToolCard, { props: { item: tool({ status }) } })
        .find('[data-testid="tool-status"]')
        .attributes('aria-live')
    // The transcript is deliberately non-live (SessionView), so the flip-on
    // aria-live pattern (SessionTile) is the house mechanism for the one
    // settled state that must reach the user as it arrives.
    expect(live('interrupted')).toBe('polite')
    expect(live('done')).toBe('off')
    expect(live('running')).toBe('off')
  })

  it('opens a refusal and names its kind', () => {
    const wrapper = mount(ToolCard, { props: { item: tool({ status: 'denied', denial: { kind: 'Refused', reason: 'no thanks' } }) } })
    // MA-22: the wire carries the enum case name; the human line names the kind.
    expect(wrapper.text()).toContain('Refused (permission): no thanks')
    const legacy = mount(ToolCard, { props: { item: tool({ status: 'denied', denial: { kind: 'UserRejected', reason: 'nope' } }) } })
    expect(legacy.text()).toContain('Refused (user rejected): nope')
  })

  it('renders a reloaded refusal with the byte-identical label as the live frame (m27)', () => {
    // m27: the LIVE tool.finished frame carries the enum's PHP case name ('Refused'),
    // while a persisted SNAPSHOT row serialises the enum's backing value
    // ('Permission denied:'). Both spellings must land on the same noun, or the
    // reloaded refusal repeats the prefix inside its own label.
    const pairs = [
      { name: 'Refused', value: 'Permission denied:', noun: 'permission' },
      { name: 'Unanswered', value: 'Permission required:', noun: 'no answer' },
      { name: 'Hook', value: 'Hook denied:', noun: 'hook' },
    ]
    for (const { name, value, noun } of pairs) {
      // The reason rides the full error string in both shapes (the server builds
      // it as `value . ' ' . detail`), so it is byte-equal live vs reloaded.
      const reason = `${value} hold off`
      const live = mount(ToolCard, { props: { item: tool({ status: 'denied', denial: { kind: name, reason } }) } })
      const reload = mount(ToolCard, { props: { item: tool({ status: 'denied', denial: { kind: value, reason } }) } })
      expect(reload.text()).toBe(live.text())
      expect(live.text()).toContain(`Refused (${noun}): ${reason}`)
    }
  })

  it('shows the diff with its +/− counts', async () => {
    const wrapper = mount(ToolCard, { props: { item: tool({ name: 'Edit', arguments: { file_path: 'notes.txt' }, diff: DIFF }) } })
    expect(wrapper.find('.stats').text()).toBe('+1 −1')
    await wrapper.find('button.head').trigger('click')
    expect(wrapper.find('[data-testid="diff"]').exists()).toBe(true)
  })

  it('hides terminal color codes from the output (ISS-109)', async () => {
    const item = tool({ content: '\x1b[32madded\x1b[0m \x1b[1mtext\x1b[0m' })
    const wrapper = mount(ToolCard, { props: { item } })
    await wrapper.find('button.head').trigger('click')
    expect(wrapper.find('[data-testid="tool-output"]').text()).toBe('added text')
    expect(item.content).toBe('\x1b[32madded\x1b[0m \x1b[1mtext\x1b[0m')
  })

  it('offers the full output when the event was truncated', async () => {
    const item = tool({ status: 'error', truncated: true })
    const wrapper = mount(ToolCard, { props: { item } })
    await wrapper.find('button.more').trigger('click')
    expect(wrapper.emitted('loadFull')?.[0]).toEqual([item])
  })

  it('routes html refs to CanvasCard and image refs to MediaCard (C-TOOL-6.g)', async () => {
    const fetchImpl = vi.fn(async () => new Response(JSON.stringify({ error: { kind: 'unauthorized', message: 'sign in' } }), { status: 401 }))
    vi.stubGlobal('fetch', fetchImpl)
    const item = tool({
      name: 'Canvas',
      media: [
        { artifactId: 'page-1', kind: 'html' as unknown as 'image', path: '/media/s1/page-1.html', bytes: 0, mime: 'text/html; charset=utf-8' },
        { artifactId: 'img-1', kind: 'image', path: '/media/s1/img-1.png', bytes: 0, mime: 'image/png' },
      ],
    })
    const wrapper = mount(ToolCard, { props: { item, sessionId: 's1' } })
    await wrapper.find('button.head').trigger('click')
    expect(wrapper.find('[data-testid="canvas-card"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="canvas-show"]').text()).toBe('Show canvas')
    const cards = wrapper.findAll('[data-testid="media-card"]')
    expect(cards).toHaveLength(1)
    expect(cards[0]?.attributes('data-kind')).toBe('image')
    vi.unstubAllGlobals()
  })
})

describe('DiffView', () => {
  it('numbers old and new lines', () => {
    const rows = parseUnifiedDiff(DIFF)
    expect(rows.map((r) => [r.kind, r.oldNo, r.newNo])).toEqual([
      ['file', null, null],
      ['file', null, null],
      ['hunk', null, null],
      ['ctx', 1, 1],
      ['del', 2, null],
      ['add', null, 2],
    ])
    const wrapper = mount(DiffView, { props: { diff: DIFF } })
    expect(wrapper.findAll('.row.add')).toHaveLength(1)
    expect(wrapper.findAll('.row.del')).toHaveLength(1)
  })
})

describe('PermissionCard', () => {
  const ask = { askId: 'a1', toolCallId: 'c1', tool: 'Bash', arguments: { command: 'git push' }, reason: 'default mode asks', options: ['once', 'always', 'reject'] as ('once' | 'always' | 'reject')[], alwaysScope: { tool: 'Bash', pattern: 'Bash(git push *)', saves: 'Bash(git push *)' } }

  it('answers once, always, reject, and reject & stop (cascade)', async () => {
    for (const [id, expected] of [['ask-once', ['once', false]], ['ask-always', ['always', false]], ['ask-reject', ['reject', false]], ['ask-reject-stop', ['reject', true]]] as const) {
      const wrapper = mount(PermissionCard, { props: { ask, canAnswer: true } })
      expect(wrapper.text()).toContain('git push')
      await wrapper.find(`[data-testid="${id}"]`).trigger('click')
      expect(wrapper.emitted('answer')?.[0]?.slice(0, 3)).toEqual([...expected, ''])
    }
  })

  it('answers with y / n from the keyboard, once', async () => {
    const wrapper = mount(PermissionCard, { props: { ask, canAnswer: true } })
    await wrapper.trigger('keydown', { key: 'n' })
    await wrapper.trigger('keydown', { key: 'y' })
    expect(wrapper.emitted('answer')?.map((payload) => payload.slice(0, 3))).toEqual([['reject', false, '']])
  })

  it('refuses y / a / n chords and IME composition; bare keys still answer (candy-code-web-002)', async () => {
    for (const key of ['y', 'a', 'n']) {
      for (const modifier of ['ctrlKey', 'metaKey', 'altKey']) {
        const wrapper = mount(PermissionCard, { props: { ask, canAnswer: true } })
        await wrapper.trigger('keydown', { key, [modifier]: true })
        expect(wrapper.emitted('answer')).toBeUndefined()
        // Refusing the chord must not disarm the bare key behind it.
        await wrapper.trigger('keydown', { key })
        expect(wrapper.emitted('answer')?.length).toBe(1)
      }
      const composing = mount(PermissionCard, { props: { ask, canAnswer: true } })
      await composing.trigger('keydown', { key, isComposing: true })
      expect(composing.emitted('answer')).toBeUndefined()
    }
  })

  it('sends the note with a rejection, not with an allow', async () => {
    for (const [id, expected] of [['ask-reject', ['reject', false, 'use rg']], ['ask-once', ['once', false, '']]] as const) {
      const wrapper = mount(PermissionCard, { props: { ask, canAnswer: true } })
      await wrapper.find('[data-testid="ask-note"]').setValue('  use rg ')
      await wrapper.find(`[data-testid="${id}"]`).trigger('click')
      expect(wrapper.emitted('answer')?.[0]?.slice(0, 3)).toEqual(expected)
    }
  })

  it('sends a typed answer with Allow once on a question the agent asked', async () => {
    const question = { ...ask, tool: 'AskUser', source: 'tool:AskUser', options: ['once', 'reject'] as ('once' | 'always' | 'reject')[], alwaysScope: undefined }
    const wrapper = mount(PermissionCard, { props: { ask: question, canAnswer: true } })
    await wrapper.find('[data-testid="ask-note"]').setValue('teal')
    await wrapper.find('[data-testid="ask-note"]').trigger('keydown', { key: 'n' })
    expect(wrapper.emitted('answer')).toBeUndefined()
    await wrapper.find('[data-testid="ask-once"]').trigger('click')
    expect(wrapper.emitted('answer')?.[0]?.slice(0, 3)).toEqual(['once', false, 'teal'])
  })

  it('re-arms the buttons when the caller reports the answer failed (ISS-110)', async () => {
    const wrapper = mount(PermissionCard, { props: { ask, canAnswer: true } })
    await wrapper.find('[data-testid="ask-once"]').trigger('click')
    expect(wrapper.find('[data-testid="ask-once"]').attributes('disabled')).toBeDefined()
    const failed = wrapper.emitted('answer')?.[0]?.[3] as () => void
    failed()
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="ask-once"]').attributes('disabled')).toBeUndefined()
    await wrapper.find('[data-testid="ask-once"]').trigger('click')
    expect(wrapper.emitted('answer')?.length).toBe(2)
  })

  it('cannot answer without the approve scope', async () => {
    const wrapper = mount(PermissionCard, { props: { ask, canAnswer: false } })
    expect(wrapper.find('[data-testid="ask-once"]').attributes('disabled')).toBeDefined()
    await wrapper.trigger('keydown', { key: 'y' })
    expect(wrapper.emitted('answer')).toBeUndefined()
  })
})

describe('Composer', () => {
  const commands = [
    { name: 'clear', description: 'Clear the session', source: 'builtin' as const, runsIn: 'server' as const },
    { name: 'theme', source: 'builtin' as const, runsIn: 'client' as const },
    { name: 'review', source: 'file' as const, runsIn: 'server' as const },
    // C-WEB-2.d: a served skill row. It completes like any server row, and
    // selecting it must type `/shipit` — never become a `command.exec` name.
    { name: 'shipit', description: 'Ship the lane', source: 'skill' as const, runsIn: 'server' as const },
  ]

  it('sends on Enter, not on Shift+Enter', async () => {
    const wrapper = mount(Composer, { props: { modelValue: 'hello', busy: false, commands: [] } })
    await wrapper.find('textarea').trigger('keydown', { key: 'Enter', shiftKey: true })
    expect(wrapper.emitted('send')).toBeUndefined()
    await wrapper.find('textarea').trigger('keydown', { key: 'Enter' })
    expect(wrapper.emitted('send')?.[0]).toEqual(['hello', 'steer', [], []])
  })

  it('offers the server\'s queueMode first while a turn runs, steer unless it says otherwise', async () => {
    const steer = mount(Composer, { props: { modelValue: 'more', busy: true, commands: [] } })
    expect((steer.find('[data-testid="composer-delivery"]').element as HTMLSelectElement).value).toBe('steer')
    expect(steer.find('[data-testid="composer-send"]').text()).toBe('Steer')

    const queue = mount(Composer, { props: { modelValue: 'more', busy: true, commands: [], defaultDelivery: 'queue' } })
    expect((queue.find('[data-testid="composer-delivery"]').element as HTMLSelectElement).value).toBe('queue')
    await queue.find('[data-testid="composer-send"]').trigger('click')
    expect(queue.emitted('send')?.[0]).toEqual(['more', 'queue', [], []])
  })

  it('picks queue, steer or interrupt while a turn runs, and stops on Esc Esc', async () => {
    const wrapper = mount(Composer, { props: { modelValue: 'more', busy: true, commands: [] } })
    await wrapper.find('[data-testid="composer-delivery"]').setValue('steer')
    expect(wrapper.find('[data-testid="composer-send"]').text()).toBe('Steer')
    await wrapper.find('[data-testid="composer-send"]').trigger('click')
    expect(wrapper.emitted('send')?.[0]).toEqual(['more', 'steer', [], []])
    await wrapper.find('textarea').trigger('keydown', { key: 'Escape' })
    await wrapper.find('textarea').trigger('keydown', { key: 'Escape' })
    expect(wrapper.emitted('stop')).toHaveLength(1)
  })

  it('completes / commands that can run here', async () => {
    const wrapper = mount(Composer, { props: { modelValue: '/', busy: false, commands } })
    const names = wrapper.findAll('[data-testid="command-suggestions"] .cmd').map((n) => n.text())
    expect(names).toEqual(['/clear', '/review', '/shipit'])
    await wrapper.find('textarea').trigger('keydown', { key: 'Tab' })
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['/clear '])
  })

  it('offers the commands the page answers itself, and leaves out what it cannot do or only a palette lists', () => {
    const rows = [
      { name: 'theme', source: 'builtin' as const, runsIn: 'client' as const, action: 'change-theme' as const },
      { name: 'exit', source: 'builtin' as const, runsIn: 'client' as const, instead: 'Close this page.' },
      { name: 'docs', source: 'builtin' as const, runsIn: 'client' as const, action: 'open-docs' as const, slash: false },
    ]
    const wrapper = mount(Composer, { props: { modelValue: '/', busy: false, commands: rows } })
    expect(wrapper.findAll('[data-testid="command-suggestions"] .cmd').map((n) => n.text())).toEqual(['/theme'])
  })

  it('offers every command a prefix matches, not just the first eight', async () => {
    const many = Array.from({ length: 12 }, (_, i) => ({
      name: `build${String(i + 1).padStart(2, '0')}`,
      source: 'builtin' as const,
      runsIn: 'server' as const,
    }))
    const wrapper = mount(Composer, { props: { modelValue: '/b', busy: false, commands: many } })
    const names = wrapper.findAll('[data-testid="command-suggestions"] .cmd').map((n) => n.text())
    expect(names).toHaveLength(12)
    expect(names[11]).toBe('/build12')
  })
})

describe('StatusBar', () => {
  // WEB-2: the status bar reads `server.info` for the model select, so it
  // needs the connection store — and every request here stays unanswered,
  // which is exactly the shape the plain-span fallback is for.
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  it('shows the step, context use and mode', () => {
    const state = { ...createState('s1'), status: 'busy' as const, step: 3, maxSteps: 8, contextTokens: 41000, permissionMode: 'plan' as const }
    const wrapper = mount(StatusBar, { props: { state, contextPct: 41, connection: 'connected' } })
    expect(wrapper.text()).toContain('step 3/8')
    expect(wrapper.text()).toContain('~41k tok · 41%')
    expect((wrapper.find('[data-testid="mode-select"]').element as HTMLSelectElement).value).toBe('plan')
  })

  it('asks for a mode change', async () => {
    const wrapper = mount(StatusBar, { props: { state: createState('s1'), contextPct: null, connection: 'connected' } })
    await wrapper.find('[data-testid="mode-select"]').setValue('accept-edits')
    expect(wrapper.emitted('setMode')?.[0]).toEqual(['accept-edits'])
  })
})

describe('Transcript', () => {
  it('renders rows through the virtualiser', () => {
    const items = [
      { kind: 'user' as const, key: 'u', content: 'hello' },
      { kind: 'assistant' as const, key: 'a', content: 'You said:\n\n> hello' },
    ]
    const wrapper = mount(Transcript, { props: { items } })
    const rows = wrapper.findAll('[data-testid="transcript-item"]')
    expect(rows.map((r) => r.attributes('data-kind'))).toEqual(['user', 'assistant'])
    expect(wrapper.find('blockquote').text()).toBe('hello')
  })

  it('keeps only a window of a long transcript in the DOM', () => {
    const items = Array.from({ length: 2000 }, (_, i) => ({ kind: 'user' as const, key: `u${i}`, content: `row ${i}` }))
    const wrapper = mount(Transcript, { props: { items } })
    expect(wrapper.findAll('[data-testid="transcript-item"]').length).toBeLessThan(100)
  })
})

// DOMPurify needs a real DOM (happy-dom's parser mangles its walk), so the
// sanitiser itself is exercised by the e2e suite in Chromium; these pin the
// parser stage, which already refuses raw HTML and script URLs.
describe('markdown', () => {
  it('renders markdown and code blocks', () => {
    const html = markdownToHtml('**bold** and `code`\n\n```php\necho 1;\n```')
    expect(html).toContain('<strong>bold</strong>')
    expect(html).toContain('<span class="code-lang">php</span>')
  })

  it('never lets markup through: raw HTML is text, and javascript: is no link', () => {
    const html = markdownToHtml('<script>alert(1)</script><img src=x onerror=alert(1)> [x](javascript:alert(1))')
    expect(html).not.toContain('<script')
    expect(html).not.toContain('<img')
    expect(html).not.toMatch(/href="javascript:/)
  })

  it('opens links in a new tab without an opener', () => {
    expect(markdownToHtml('[docs](https://example.com)')).toContain('target="_blank" rel="noopener noreferrer"')
  })
})
