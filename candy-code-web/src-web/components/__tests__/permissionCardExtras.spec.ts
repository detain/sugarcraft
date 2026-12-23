import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import PermissionCard from '../PermissionCard.vue'
import MessageMarkdown from '../MessageMarkdown.vue'
import { markdownToHtml } from '../../lib/markdown'
import type { PendingAsk } from '../../protocol/generated'

function ask(over: Partial<PendingAsk>): PendingAsk {
  return {
    askId: 'a1',
    toolCallId: 'c1',
    tool: 'Bash',
    arguments: { command: 'git push' },
    reason: 'default mode asks',
    options: ['once', 'reject'],
    ...over,
  } as PendingAsk
}

describe('PermissionCard diff preview (WEB-5a-ii)', () => {
  it('renders an Edit ask as a collapsed unified diff with a stat header', () => {
    const wrapper = mount(PermissionCard, {
      props: {
        ask: ask({
          tool: 'Edit',
          arguments: { file_path: 'src/a.ts', old_string: 'alpha\nbeta\ngamma\n', new_string: 'alpha\nBETA\ngamma\n' },
        }),
        canAnswer: true,
      },
    })
    const box = wrapper.find('[data-testid="ask-diff"]')
    expect(box.exists()).toBe(true)
    expect(box.find('summary').text()).toContain('src/a.ts')
    expect(box.find('summary').text()).toContain('+1')
    expect(box.find('.row.add .text').text()).toBe('BETA')
    expect(box.find('.row.del .text').text()).toBe('beta')
    // C-SEC-2 (WEB-5-P1): the raw dump used to be replaced by the preview —
    // exactly the defect (a batched or malformed payload could hide bytes the
    // tool will run). The arguments details now ride beside the diff always.
    const raw = wrapper.find('[data-testid="ask-arguments"]')
    expect(raw.exists()).toBe(true)
    expect(raw.find('pre').text()).toContain('old_string')
  })

  it('renders a Write ask as a new-file preview', () => {
    const wrapper = mount(PermissionCard, {
      props: { ask: ask({ tool: 'Write', arguments: { file_path: 'notes.md', content: '# Title\nbody\n' } }), canAnswer: true },
    })
    expect(wrapper.find('[data-testid="ask-diff"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ask-diff"] summary').text()).toContain('new file')
  })

  it('keeps the raw arguments fallback for non-diff payloads', () => {
    const wrapper = mount(PermissionCard, { props: { ask: ask({}), canAnswer: true } })
    expect(wrapper.find('[data-testid="ask-diff"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ask-arguments"] pre').text()).toContain('git push')
  })
})

describe('PermissionCard AskUser choice buttons (WEB-5a-iii, typed by C-WEB-7.d)', () => {
  const askUser = ask({
    tool: 'AskUser',
    source: 'tool:AskUser',
    arguments: { description: 'pick one', question: 'Favorite color?' },
    options: ['once', 'always', 'reject'],
    // C-WEB-7.d: the choices ride the ask typed — `choices`, produced by the
    // server's PendingAsk::choices() — no longer parsed from arguments.
    choices: ['Blue', 'Green'],
  } as Partial<PendingAsk>)

  it('offers one button per choice and answers with the exact option string', async () => {
    const wrapper = mount(PermissionCard, { props: { ask: askUser, canAnswer: true } })
    const buttons = wrapper.findAll('[data-testid="ask-choice"]')
    expect(buttons).toHaveLength(2)
    expect(buttons[0]?.text()).toBe('1. Blue (recommended)')
    await buttons[1]?.trigger('click')
    const call = wrapper.emitted('answer')?.[0]
    expect(call?.slice(0, 3)).toEqual(['once', false, 'Green'])
  })

  it('renders every typed choice — the old >8 free-text fallback is gone', () => {
    const many = ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i']
    const wrapper = mount(PermissionCard, {
      props: { ask: ask({ ...askUser, choices: many }), canAnswer: true },
    })
    expect(wrapper.findAll('[data-testid="ask-choice"]')).toHaveLength(many.length)
  })

  it('an ask without `choices` shows no choice buttons, even with `arguments.options`', () => {
    const wrapper = mount(PermissionCard, {
      props: { ask: ask({ arguments: { command: 'ls', options: ['Blue'] } }), canAnswer: true },
    })
    expect(wrapper.findAll('[data-testid="ask-choice"]')).toHaveLength(0)
  })

  it('has no bare Allow beside the choices: it answers with one of them, or with what was typed', async () => {
    const wrapper = mount(PermissionCard, { props: { ask: askUser, canAnswer: true } })
    expect(wrapper.find('[data-testid="ask-once"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ask-always"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ask-reject"]').exists()).toBe(true)
    for (const key of ['y', 'a', '3', '0']) await wrapper.trigger('keydown', { key })
    expect(wrapper.emitted('answer')).toBeUndefined()
    await wrapper.find('[data-testid="ask-note"]').setValue('teal')
    expect(wrapper.find('[data-testid="ask-once"]').text()).toBe('Send answer')
    await wrapper.find('[data-testid="ask-once"]').trigger('click')
    expect(wrapper.emitted('answer')?.[0]?.slice(0, 3)).toEqual(['once', false, 'teal'])
  })

  it('picks a choice by its number, on the card and not in the text field', async () => {
    const wrapper = mount(PermissionCard, { props: { ask: askUser, canAnswer: true } })
    await wrapper.find('[data-testid="ask-note"]').trigger('keydown', { key: '1' })
    await wrapper.trigger('keydown', { key: '2', ctrlKey: true })
    await wrapper.trigger('keydown', { key: '2', repeat: true })
    expect(wrapper.emitted('answer')).toBeUndefined()
    await wrapper.trigger('keydown', { key: '2' })
    expect(wrapper.emitted('answer')?.[0]?.slice(0, 3)).toEqual(['once', false, 'Green'])
  })

  it('says how many options have no button, and keeps them in the arguments', () => {
    const options = ['Blue', 'Green', 'c', 'd', 'e', 'f', 'g']
    const wrapper = mount(PermissionCard, { props: { ask: ask({ ...askUser, arguments: { question: '?', options }, choices: options.slice(0, 6) } as Partial<PendingAsk>), canAnswer: true } })
    expect(wrapper.find('[data-testid="ask-more-choices"]').text()).toContain('1 more options')
    expect(wrapper.find('[data-testid="ask-arguments"]').text()).toContain('"g"')
  })
})

describe('PermissionCard plan approval (WEB-5a-iv)', () => {
  const planExit = ask({
    tool: 'PlanExit',
    source: 'tool:PlanExit',
    arguments: { description: 'approve?', plan_path: '/tmp/plan.md', summary: 'Two steps', plan: '# Ship it\n\n- step one\n- step two\n' },
    options: ['once', 'always', 'reject'],
  })

  it('renders the plan body through the markdown surface with an approval affordance', async () => {
    const wrapper = mount(PermissionCard, { props: { ask: planExit, canAnswer: true } })
    const plan = wrapper.find('[data-testid="ask-plan"]')
    expect(plan.exists()).toBe(true)
    // UXB-F3: the scrollable plan body is keyboard-scrollable.
    expect(plan.attributes('tabindex')).toBe('0')
    // The body rides the transcript's own markdown component (DOMPurify needs
    // a real DOM — happy-dom's walk is lossy — so the heading markup itself is
    // pinned at the parser stage below, per this suite's markdown convention).
    const md = plan.findComponent(MessageMarkdown)
    expect(md.exists()).toBe(true)
    expect(md.props('text')).toBe('# Ship it\n\n- step one\n- step two\n')
    expect(plan.text()).toContain('Ship it')
    expect(markdownToHtml(planExit.arguments.plan as string)).toContain('<h1>Ship it</h1>')
    expect(wrapper.find('.plan-summary').text()).toBe('Two steps')
    expect(wrapper.find('[data-testid="ask-once"]').text()).toBe('Approve plan')
    await wrapper.find('[data-testid="ask-once"]').trigger('click')
    const call = wrapper.emitted('answer')?.[0]
    expect(call?.slice(0, 3)).toEqual(['once', false, ''])
  })

  it('leaves non-plan asks rendering no plan body', () => {
    const wrapper = mount(PermissionCard, { props: { ask: askUserLike(), canAnswer: true } })
    expect(wrapper.find('[data-testid="ask-plan"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ask-once"]').text()).toBe('Allow once')
  })

  function askUserLike(): PendingAsk {
    return ask({ tool: 'AskUser', source: 'tool:AskUser', arguments: { question: '?' } })
  }
})

describe('PermissionCard Always (save) verdict (C-SEC-6.c)', () => {
  it('offers the save button only when there is a rule to save, names it, and emits the save flag', async () => {
    const wide = ask({ options: ['once', 'always', 'reject'], alwaysScope: { tool: 'Bash', pattern: 'Bash(git push *)', saves: 'Bash(git push *)' } })
    const wrapper = mount(PermissionCard, { props: { ask: wide, canAnswer: true } })
    const save = wrapper.find('[data-testid="ask-always-save"]')
    expect(save.exists()).toBe(true)
    expect(save.text()).toBe('Always (save)')
    // MA-34: the first press only arms — a durable config write is two deliberate
    // clicks away, with the inline confirmation naming what it persists.
    await save.trigger('click')
    expect(wrapper.emitted('answer')).toBeUndefined()
    const confirm = wrapper.find('[data-testid="ask-save-confirm"]')
    expect(confirm.exists()).toBe(true)
    expect(confirm.attributes('role')).toBe('status')
    expect(confirm.text()).toContain('Bash(git push *)')
    await save.trigger('click')
    const call = wrapper.emitted('answer')?.[0]
    expect(call?.slice(0, 3)).toEqual(['always', false, ''])
    expect(call).toHaveLength(5)
    expect(call?.[4]).toBe(true)
    // The armed state is spent: the card answered, and a fresh card starts disarmed.
    expect(wrapper.find('[data-testid="ask-save-confirm"]').exists()).toBe(false)
  })

  it('shows no save button when the server offers no always', () => {
    const wrapper = mount(PermissionCard, { props: { ask: ask({}), canAnswer: true } })
    expect(wrapper.find('[data-testid="ask-always-save"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ask-always"]').exists()).toBe(false)
  })

  it('has no save button for a grant no rule can say, which the label of Always says in words', () => {
    for (const [tool, pattern] of [['Bash', 'this exact command'], ['mcp__db__drop', 'every mcp__db__drop call, with any arguments']] as const) {
      const wrapper = mount(PermissionCard, { props: { ask: ask({ tool, options: ['once', 'always', 'reject'], alwaysScope: { tool, pattern } }), canAnswer: true } })
      expect(wrapper.find('[data-testid="ask-always-save"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="ask-always"]').text()).toBe(`Always (${pattern}, this session)`)
    }
  })

  it('does not drop a scope that is the name of the tool', () => {
    const wrapper = mount(PermissionCard, { props: { ask: ask({ tool: 'Task', options: ['once', 'always', 'reject'], alwaysScope: { tool: 'Task', pattern: 'Task' } }), canAnswer: true } })
    expect(wrapper.find('[data-testid="ask-always"]').text()).toBe('Always (Task, this session)')
  })

  it('plain Always keeps the save flag false', async () => {
    const wide = ask({ options: ['once', 'always', 'reject'] })
    const wrapper = mount(PermissionCard, { props: { ask: wide, canAnswer: true } })
    await wrapper.find('[data-testid="ask-always"]').trigger('click')
    expect(wrapper.emitted('answer')?.[0]?.[4]).toBe(false)
  })
})

describe('PermissionCard on a policy file', () => {
  const policy = ask({
    options: ['once', 'always', 'reject'],
    source: 'hook:protect-files',
    policyScope: { files: ['/p/AGENTS.md', '/p/CLAUDE.md'], dirs: ['/p/.candy-code'], globs: [] },
  })
  const card = (over: Partial<PendingAsk> = {}) => mount(PermissionCard, { props: { ask: { ...policy, ...over }, canAnswer: true } })

  it('names every path, and has no Always that hides what it covers', () => {
    const wrapper = card()
    expect(wrapper.findAll('[data-testid="ask-policy-files"] li').map((row) => row.text())).toEqual(['/p/AGENTS.md', '/p/CLAUDE.md'])
    expect(wrapper.find('[data-testid="ask-policy-dirs"]').text()).toBe('/p/.candy-code')
    expect(wrapper.find('[data-testid="ask-always"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ask-always-save"]').exists()).toBe(false)
  })

  it('sends the file on one press', async () => {
    for (const press of ['click', 'key'] as const) {
      const wrapper = card()
      if (press === 'click') await wrapper.find('[data-testid="ask-always-file"]').trigger('click')
      else await wrapper.trigger('keydown', { key: 'a' })
      const call = wrapper.emitted('answer')?.[0]
      expect([call?.[0], call?.[4], call?.[5]]).toEqual(['always', false, 'file'])
    }
  })

  it('sends the directory on the second press only', async () => {
    const wrapper = card()
    const button = wrapper.find('[data-testid="ask-always-dir"]')
    await button.trigger('click')
    expect(wrapper.emitted('answer')).toBeUndefined()
    expect(wrapper.find('[data-testid="ask-dir-confirm"]').attributes('role')).toBe('status')
    await button.trigger('click')
    expect(wrapper.emitted('answer')?.[0]?.[5]).toBe('dir')

    const keys = card()
    await keys.trigger('keydown', { key: 'd' })
    await keys.trigger('keydown', { key: 'd', repeat: true })
    expect(keys.emitted('answer')).toBeUndefined()
    await keys.trigger('keydown', { key: 'x' })
    expect(keys.find('[data-testid="ask-dir-confirm"]').exists()).toBe(false)
    await keys.trigger('keydown', { key: 'd' })
    await keys.trigger('keydown', { key: 'd' })
    expect(keys.emitted('answer')?.[0]?.[5]).toBe('dir')
  })

  it('offers only what there is a path for', () => {
    expect(card({ policyScope: { files: ['/p/a'], dirs: [], globs: [] } }).find('[data-testid="ask-always-dir"]').exists()).toBe(false)
    expect(card({ policyScope: { files: [], dirs: ['/p'], globs: [] } }).find('[data-testid="ask-always-file"]').exists()).toBe(false)
    expect(card({ options: ['once', 'reject'] }).find('[data-testid="ask-policy"]').exists()).toBe(false)
  })
})

describe('PermissionCard explains itself', () => {
  it('names the run that asked, why there is no Always, and until when an answer counts', () => {
    const askedAt = Math.floor(Date.now() / 1000)
    const wrapper = mount(PermissionCard, {
      props: { ask: ask({ origin: { agentId: 'a7', agentName: 'reviewer' }, alwaysAsks: 'asked by hook deploy', askedAt, expiresAt: askedAt + 1800 }), canAnswer: true },
    })
    expect(wrapper.find('[data-testid="ask-agent"]').text()).toBe('asked by reviewer')
    expect(wrapper.find('[data-testid="ask-no-always"]').text()).toContain('asked by hook deploy')
    const until = new Date((askedAt + 1800) * 1000)
    expect(wrapper.find('[data-testid="ask-expires"]').text()).toContain(until.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }))
    const bare = mount(PermissionCard, { props: { ask: ask({}), canAnswer: true } })
    for (const id of ['ask-agent', 'ask-no-always', 'ask-expires', 'ask-relayed', 'ask-spelled']) expect(bare.find(`[data-testid="${id}"]`).exists()).toBe(false)
  })

  it('offers what the question offers when a background run asks it, and no cascade', async () => {
    const alwaysScope = { pattern: 'Bash(make *)', saves: 'Bash(make *)', edit: 'make *' }
    const wrapper = mount(PermissionCard, { props: { ask: ask({ askToken: 't1', options: ['once', 'always', 'reject'], alwaysScope }), canAnswer: true } })
    expect(wrapper.find('[data-testid="ask-relayed"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="ask-reject-stop"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ask-always-save"]').exists()).toBe(true)
    await wrapper.trigger('keydown', { key: 'a' })
    expect(wrapper.emitted('answer')?.[0]).toBeDefined()

    const once = mount(PermissionCard, { props: { ask: ask({ askToken: 't1', options: ['once', 'reject'] }), canAnswer: true } })
    expect(once.find('[data-testid="ask-always-save"]').exists()).toBe(false)
  })

  it('says so where only the background run remembers an always', async () => {
    const card = (extra: Partial<PendingAsk>) => mount(PermissionCard, { props: { ask: ask({ askToken: 't1', options: ['once', 'always', 'reject'], ...extra }), canAnswer: true } })
    const label = (wrapper: ReturnType<typeof card>, id: string) => wrapper.find(`[data-testid="${id}"]`).text()
    const alwaysScope = { pattern: 'Bash(make *)' }
    expect(label(card({ alwaysScope }), 'ask-always')).toBe('Always (Bash(make *), this session)')
    expect(label(card({ alwaysScope, runOnly: true }), 'ask-always')).toBe('Always (Bash(make *), this run)')
    expect(label(card({ runOnly: true }), 'ask-always')).toBe('Always (this run)')
    const files = card({ runOnly: true, policyScope: { files: ['/p/.env'], dirs: ['/p/.git'] } })
    expect(label(files, 'ask-always-file')).toBe('Always this file (this run)')
    expect(label(files, 'ask-always-dir')).toBe('Always this directory (this run)')
    await files.find('[data-testid="ask-always-dir"]').trigger('click')
    expect(files.text()).toContain('for this run. It is not saved.')
  })

  it('tells who is not shown a question that one is open, and takes no answer from there, whatever the sign-in may do', async () => {
    for (const canAnswer of [false, true]) {
      const wrapper = mount(PermissionCard, { props: { ask: ask({ arguments: {}, options: ['once', 'always', 'reject'], reason: undefined, withheld: true }), canAnswer } })
      expect(wrapper.find('[data-testid="ask-withheld"]').exists()).toBe(true)
      expect(wrapper.findAll('button')).toHaveLength(0)
      expect(wrapper.find('[data-testid="ask-arguments"]').exists()).toBe(false)
      for (const key of ['y', 'a', 'n']) await wrapper.trigger('keydown', { key })
      expect(wrapper.emitted('answer')).toBeUndefined()
    }
  })
})
