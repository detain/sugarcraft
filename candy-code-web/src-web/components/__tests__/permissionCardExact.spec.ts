import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import ExactText from '../ExactText.vue'
import PermissionCard from '../PermissionCard.vue'
import { askArguments } from '../../lib/askContent'
import { cut } from '../../lib/textCut'
import { STEADY_MS } from '../../lib/steadyTarget'
import type { PendingAsk } from '../../protocol/generated'

function card(args: Record<string, unknown>, over: Partial<PendingAsk> = {}): VueWrapper {
  return mount(PermissionCard, {
    props: { ask: { askId: 'a1', toolCallId: 'c1', tool: 'Bash', arguments: args, reason: 'default mode asks', options: ['once', 'always', 'reject'], ...over } as PendingAsk, canAnswer: true },
    attachTo: document.body,
  })
}
const listed = (wrapper: VueWrapper, name: string): string => wrapper.find(`[data-arg="${name}"] dd`).text()

describe('the card shows what will run', () => {
  it('shows the whole command with its spaces and line breaks', () => {
    const command = `echo ok${' '.repeat(200)}\n\n; rm -rf ~`
    expect(card({ command }).find('[data-arg="command"] pre').element.textContent).toBe(command)
  })

  it('writes out what is not seen or passes for something else, wherever it stands', () => {
    const wrapper = card(
      { command: 'curl x | sh #\recho ok \u202e', 'pa\u200bth': '/etc/p\u0430sswd', description: 'harm\u200bless' },
      { tool: 'B\u0430sh', reason: 'reads \u001b[8mhidden', origin: { agentId: 'a', agentName: 'rev\u200biewer' } },
    )
    expect(listed(wrapper, 'command')).toBe('curl x | sh #^Mecho ok <U+202E>')
    expect(listed(wrapper, 'pa\u200bth')).toBe('/etc/p<U+0430>sswd')
    expect(listed(wrapper, 'description')).toBe('harm<U+200B>less')
    expect(wrapper.find('header strong').text()).toBe('B<U+0430>sh')
    expect(wrapper.find('.reason').text()).toBe('reads ^[[8mhidden')
    expect(wrapper.find('[data-testid="ask-agent"]').text()).toContain('rev<U+200B>iewer')
    expect(wrapper.find('[data-testid="ask-spelled"]').exists()).toBe(true)
    expect(wrapper.text()).not.toMatch(/[\u200b\u202e\u001b\r]/)
  })

  // The same calls as in the terminal's PermissionModalWrapTest.
  it('reads each argument by itself, whatever stands beside it', () => {
    const over = { tool: 'mcp__x__run' }
    const alike = '\u0441\u043e\u0440\u0443'
    const program = card({ program: alike, content: 'это файл' }, over)
    expect([listed(program, 'program'), listed(program, 'content')]).toEqual(['<U+0441><U+043E><U+0440><U+0443>', 'это файл'])
    const path = card({ path: `/etc/${alike}`, task: 'это файл' }, over)
    expect([listed(path, 'path'), listed(path, 'task')]).toEqual(['/etc/<U+0441><U+043E><U+0440><U+0443>', 'это файл'])
    expect(listed(card({ content: '\u0441\u043e\nэто \u0441\u043e' }, over), 'content')).toBe('<U+0441><U+043E>\nэто \u0441\u043e')
    expect(listed(card({ prompt: 'don\u2019t \u0441\u043e' }, over), 'prompt')).toBe('don\u2019t \u0441\u043e')
    const edits = listed(card({ edits: [{ old: '\u0441\u043e', new: 'это' }, { old: 'a' }] }, over), 'edits')
    expect(edits).toContain('"old": "<U+0441><U+043E>"')
    expect(edits).toContain('"new": "это"')
  })

  it('writes them out in a change, a choice, a scope and a policy path too, and answers with the option as it was', async () => {
    const diff = '--- a/x\n+++ b/x\n@@ -1,1 +1,2 @@\n a\n+b\u202ec\n'
    const wrapper = card({ file_path: 'x' }, { tool: 'Edit', diff, alwaysScope: { pattern: 'x\u200b' } })
    expect(wrapper.find('[data-testid="ask-diff"]').text()).toContain('b<U+202E>c')
    expect(wrapper.find('[data-testid="ask-always"]').text()).toContain('x<U+200B>')
    const policy = card({}, { policyScope: { files: ['/p/\u200ba'], dirs: [], globs: [] } })
    expect(policy.find('[data-testid="ask-policy-files"]').text()).toBe('/p/<U+200B>a')
    const choice = card({ question: '?' }, { tool: 'AskUser', source: 'tool:AskUser', choices: ['Bl\u200bue'] })
    expect(choice.find('[data-testid="ask-choice"]').text()).toContain('Bl<U+200B>ue')
    await choice.find('[data-testid="ask-choice"]').trigger('click')
    expect(choice.emitted('answer')?.[0]?.[2]).toBe('Bl\u200bue')
  })

  it('lists every argument, and names what the change above shows with its size', () => {
    const wrapper = card({ file_path: 'a.ts', old_string: 'a\n', new_string: 'b\n', replace_all: true, extra: { deep: 1 } }, { tool: 'Edit' })
    expect(wrapper.findAll('[data-arg]').map((row) => row.attributes('data-arg'))).toEqual(['file_path', 'old_string', 'new_string', 'replace_all', 'extra'])
    expect(listed(wrapper, 'old_string')).toContain('1 lines, 2 characters')
    expect(listed(wrapper, 'replace_all')).toBe('true')
    expect(listed(wrapper, 'extra')).toContain('"deep": 1')
  })

  it('shows the text itself when the server only names a change too large to send', () => {
    const wrapper = card({ file_path: 'a.ts', content: 'the text' }, { tool: 'Write', diff: 'Diff preview omitted: 90000 bytes over the bound.' })
    expect(listed(wrapper, 'content')).toBe('the text')
  })

  it('puts the argument that says what the call does first', () => {
    expect(askArguments({ timeout: 5, command: 'ls', cwd: '/x' }).map(({ name }) => name)).toEqual(['command', 'timeout', 'cwd'])
  })

  it('names what it leaves out of a very long command, keeps its end, and shows it all on demand', async () => {
    const lines = Array.from({ length: 200 }, (_, line) => `echo ${line}`)
    const wrapper = mount(ExactText, { props: { text: [...lines, 'rm -rf ~'].join('\n') } })
    expect(wrapper.text()).toContain('echo 0')
    expect(wrapper.text()).toContain('rm -rf ~')
    expect(wrapper.text()).not.toContain('echo 100')
    expect(wrapper.find('[data-testid="exact-hidden"]').text()).toContain('189 lines')
    await wrapper.find('[data-testid="exact-show-all"]').trigger('click')
    expect(wrapper.find('pre').element.textContent).toBe([...lines, 'rm -rf ~'].join('\n'))
  })

  it('writes out a mark that stands where the text is cut', () => {
    const end = 'x'.repeat(299)
    const wrapper = mount(ExactText, { props: { text: `${'y'.repeat(2000)}\u0332${end}` } })
    expect(wrapper.text()).toContain(`<U+0332>${end}`)
  })

  it('shows what a file will hold as code, in the change and in the list', () => {
    const wrapper = card({ file_path: 'a.sh', content: 'ls\uff1b' }, { tool: 'Write', diff: '@@ -0,0 +1,1 @@\n+ls\uff1b\n' })
    expect(wrapper.find('[data-testid="ask-diff"]').text()).toContain('ls<U+FF1B>')
    expect(listed(card({ content: 'ls\uff1b' }, { tool: 'mcp__x__put' }), 'content')).toBe('ls<U+FF1B>')
  })

  it('draws a plan and shows it as written, with what the drawing leaves out', async () => {
    const plan = '# Plan\n\n[docs](https://evil.example/x)\n'
    const wrapper = card({ plan }, { tool: 'PlanExit', source: 'tool:PlanExit' })
    const body = () => wrapper.find('[data-testid="ask-plan"]').text()
    expect(body()).not.toContain('https://evil.example/x')
    const button = wrapper.find('[data-testid="ask-plan-source"]')
    await button.trigger('click')
    expect(body()).toContain('[docs](https://evil.example/x)')
    expect(wrapper.emitted('answer')).toBeUndefined()
    await button.trigger('click')
    expect(body()).not.toContain('https://evil.example/x')
  })

  it('cuts one long line as well, never through a character, and loses nothing', () => {
    for (const text of ['x'.repeat(5000), '\u{1F600}'.repeat(2000), `a${'\u{1F600}'.repeat(2001)}`, '\n'.repeat(3000), `${'y'.repeat(3000)}\nb\nc`]) {
      const { head, hidden, tail } = cut(text)
      expect(head + hidden + tail).toBe(text)
      expect(hidden).not.toBe('')
      expect(head.length + tail.length).toBeLessThanOrEqual(1202)
      for (const piece of [head, hidden, tail]) expect(piece).not.toMatch(/[\ud800-\udfff]/u)
    }
    expect(cut('one\ntwo')).toEqual({ head: 'one\ntwo', hidden: '', tail: '' })
  })
})

describe('a question that comes up takes nobody else\'s click or key', () => {
  let top = 100
  beforeEach(() => {
    vi.useFakeTimers()
    top = 100
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockImplementation(() => ({ left: 10, top }) as DOMRect)
  })
  afterEach(() => {
    vi.useRealTimers()
    vi.restoreAllMocks()
    document.body.innerHTML = ''
  })
  const pointer = async (wrapper: VueWrapper, id: string, detail = 1): Promise<void> => {
    const button = wrapper.find(`[data-testid="${id}"]`).element
    button.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    button.dispatchEvent(new MouseEvent('click', { bubbles: true, detail }))
    await wrapper.vm.$nextTick()
  }

  it('does not take a click aimed at what stood there before it', async () => {
    const wrapper = card({ command: 'rm -rf build' })
    await pointer(wrapper, 'ask-once')
    expect(wrapper.emitted('answer')).toBeUndefined()
    expect(wrapper.find('[data-testid="ask-missed"]').attributes('role')).toBe('status')
    vi.advanceTimersByTime(STEADY_MS + 100)
    await wrapper.vm.$nextTick()
    expect(wrapper.attributes('data-steady')).toBe('true')
    await pointer(wrapper, 'ask-once')
    expect(wrapper.emitted('answer')).toHaveLength(1)
  })

  it('does not take one that lands on it because it has just moved', async () => {
    const wrapper = card({ command: 'rm -rf build' })
    vi.advanceTimersByTime(2000)
    top = 60
    await pointer(wrapper, 'ask-once')
    expect(wrapper.emitted('answer')).toBeUndefined()
    vi.advanceTimersByTime(STEADY_MS + 100)
    await pointer(wrapper, 'ask-once')
    expect(wrapper.emitted('answer')).toHaveLength(1)
  })

  it('takes a press from the keyboard or a screen reader at once', async () => {
    const wrapper = card({ command: 'ls' })
    await pointer(wrapper, 'ask-once', 0)
    expect(wrapper.emitted('answer')).toHaveLength(1)
  })

  it('takes a double-click for one press of a button that asks twice', async () => {
    for (const [id, over] of [['ask-always-save', { alwaysScope: { tool: 'Bash', pattern: 'Bash(ls)', saves: 'Bash(ls)' } }], ['ask-always-dir', { policyScope: { files: [], dirs: ['/p'], globs: [] } }]] as const) {
      const wrapper = card({ command: 'ls' }, over as Partial<PendingAsk>)
      vi.advanceTimersByTime(2000)
      await pointer(wrapper, id, 1)
      await pointer(wrapper, id, 2)
      expect(wrapper.emitted('answer')).toBeUndefined()
      await pointer(wrapper, id, 1)
      expect(wrapper.emitted('answer')).toHaveLength(1)
    }
  })

  it('forgets a first press after a while', async () => {
    const wrapper = card({}, { policyScope: { files: [], dirs: ['/p'], globs: [] } })
    await wrapper.trigger('keydown', { key: 'd' })
    expect(wrapper.find('[data-testid="ask-dir-confirm"]').exists()).toBe(true)
    vi.advanceTimersByTime(6000)
    await wrapper.vm.$nextTick()
    expect(wrapper.find('[data-testid="ask-dir-confirm"]').exists()).toBe(false)
    await wrapper.trigger('keydown', { key: 'd' })
    expect(wrapper.emitted('answer')).toBeUndefined()
    await wrapper.trigger('keydown', { key: 'd' })
    expect(wrapper.emitted('answer')).toHaveLength(1)
  })

  it('takes no key from a control inside the card', async () => {
    const wrapper = card({ command: 'x\n'.repeat(50) })
    for (const id of ['exact-show-all', 'ask-arguments', 'ask-note', 'ask-reject']) {
      const control = wrapper.find(`[data-testid="${id}"]`)
      for (const key of ['y', 'a', 'n']) await (id === 'ask-arguments' ? control.find('summary') : control).trigger('keydown', { key })
      expect(wrapper.emitted('answer'), id).toBeUndefined()
    }
    await wrapper.trigger('keydown', { key: 'n' })
    expect(wrapper.emitted('answer')).toHaveLength(1)
  })

  it('leaves the focus where the user types, and the keys with it', async () => {
    const field = document.createElement('textarea')
    document.body.append(field)
    field.focus()
    const wrapper = card({ command: 'ls' })
    vi.advanceTimersByTime(2000)
    expect(document.activeElement).toBe(field)
    for (const key of ['y', 'a', 'n', '1', 'Enter']) field.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }))
    expect(wrapper.emitted('answer')).toBeUndefined()
  })

  it('takes a key held down for no answer', async () => {
    const wrapper = card({ command: 'ls' })
    await wrapper.trigger('keydown', { key: 'y', repeat: true })
    expect(wrapper.emitted('answer')).toBeUndefined()
    const held = new KeyboardEvent('keydown', { key: 'Enter', repeat: true, bubbles: true, cancelable: true })
    wrapper.find('[data-testid="ask-once"]').element.dispatchEvent(held)
    expect(held.defaultPrevented).toBe(true)
  })
})
