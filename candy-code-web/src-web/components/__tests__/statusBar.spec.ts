import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { reactive } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { runClientAction } from '../../lib/clientActions'
import StatusBar from '../StatusBar.vue'
import { summary as sessionSummary, Wire } from '../grid/__tests__/harness'
import type { SessionSummary } from '../../protocol/generated'
import { applyEvent, createState } from '../../stores/reducer'
import { usePanelsStore } from '../../stores/agents/panels'

/** The status bar's controls for what the host runs as commands: /compact, /model, /effort, /fast. */

let wire: Wire

beforeEach(() => {
  setActivePinia(createPinia())
})

const infoResult = {
  version: '1.2.3',
  protocol: 1,
  root: '/repo',
  providers: ['anthropic', 'openai'],
  agents: [],
  tools: [],
  commands: ['help'],
  permissionModes: ['default'],
  defaultPermissionMode: 'default',
  effortLevels: ['auto', 'low', 'high'],
}

function mountBar(overrides: Record<string, unknown> = {}) {
  return mount(StatusBar, {
    props: {
      state: createState('s1'),
      summary: sessionSummary('s1', { provider: 'openai', model: 'gpt-5', ...overrides }) as unknown as SessionSummary,
      contextPct: null,
      connection: 'live',
    },
  })
}

async function mountConnected() {
  wire = await Wire.connect()
  const wrapper = mountBar()
  await flushPromises()
  wire.answer('server.info', infoResult)
  await flushPromises()
  return wrapper
}

describe('StatusBar (WEB-2)', { retry: 0 }, () => {
  it('names the model and opens the list of the others', async () => {
    const wrapper = await mountConnected()
    const button = wrapper.find('[data-testid="model-button"]')
    expect(button.text()).toContain('openai · gpt-5')
    await button.trigger('click')
    await flushPromises()
    wire.answer('models.list', { items: [
      { provider: 'anthropic', model: 'opus-4.6', current: false },
      { provider: 'house', model: '', current: false },
      { provider: 'openai', model: 'gpt-5', current: true },
    ] })
    await flushPromises()

    await wrapper.findAll('[data-testid="model-row"]')[0]!.trigger('mousedown')
    expect(wrapper.emitted('runCommand')).toEqual([['/model anthropic opus-4.6']])
    expect(wrapper.find('[data-testid="model-picker"]').exists()).toBe(false)
    expect(button.text(), 'a pick is a request: the summary says what answers').toContain('openai · gpt-5')
  })

  it.each([[1, [['/model house']]], [2, undefined]])('picking row %i sends %j', async (row, sent) => {
    const wrapper = await mountConnected()
    await wrapper.find('[data-testid="model-button"]').trigger('click')
    await flushPromises()
    wire.answer('models.list', { items: [
      { provider: 'anthropic', model: 'opus-4.6', current: false },
      { provider: 'house', model: '', current: false },
      { provider: 'openai', model: 'gpt-5', current: true },
    ] })
    await flushPromises()
    await wrapper.findAll('[data-testid="model-row"]')[row]!.trigger('mousedown')
    expect(wrapper.emitted('runCommand')).toEqual(sent)
  })

  const withDials = (dials: Record<string, unknown>) =>
    ({ summary: sessionSummary('s1', { provider: 'openai', model: 'gpt-5', ...dials }) as unknown as SessionSummary })

  it('turns the effort, and shows the new level only when the session has it', async () => {
    const wrapper = await mountConnected()
    expect(wrapper.find('[data-testid="effort-select"]').exists(), 'a model without the dial shows none').toBe(false)
    await wrapper.setProps(withDials({ effort: 'auto' }))
    const select = wrapper.find('[data-testid="effort-select"]')
    expect(select.findAll('option')).toHaveLength(3)

    await select.setValue('high')
    expect(wrapper.emitted('runCommand')).toEqual([['/effort high']])
    expect((select.element as HTMLSelectElement).value).toBe('auto')
    await wrapper.setProps(withDials({ effort: 'high' }))
    expect((select.element as HTMLSelectElement).value).toBe('high')
  })

  it('switches the fast lane where the model has one', async () => {
    const wrapper = await mountConnected()
    expect(wrapper.find('[data-testid="fast-button"]').exists()).toBe(false)
    await wrapper.setProps(withDials({ fast: false }))
    const button = wrapper.find('[data-testid="fast-button"]')
    expect(button.attributes('aria-pressed')).toBe('false')
    await button.trigger('click')
    await wrapper.setProps(withDials({ fast: true }))
    await button.trigger('click')
    expect(wrapper.emitted('runCommand')).toEqual([['/fast on'], ['/fast off']])
  })

  it('a viewer reads the dials and turns none', async () => {
    wire = await Wire.connect({ principal: { kind: 'viewer', scopes: ['read'] } })
    const wrapper = mountBar({ effort: 'high', fast: true })
    await flushPromises()
    wire.answer('server.info', infoResult)
    await flushPromises()
    for (const control of ['model-button', 'effort-select', 'fast-button']) {
      expect(wrapper.find(`[data-testid="${control}"]`).exists(), control).toBe(false)
    }
    expect(wrapper.find('.item.model').text()).toBe('openai · gpt-5')
    expect(wrapper.find('[data-testid="effort-state"]').text()).toBe('effort: high')
    expect(wrapper.find('[data-testid="fast-state"]').exists()).toBe(true)
  })

  it('tells a reader who asks for a control by name why there is none', async () => {
    wire = await Wire.connect({ principal: { kind: 'viewer', scopes: ['read'] } })
    const wrapper = mountBar({ effort: 'high' })
    await flushPromises()
    for (const action of ['pick-model', 'pick-mode'] as const) {
      await expect(runClientAction(action, { args: '', sessionId: 's1' }), action).rejects.toThrow('Changing this needs write access.')
    }
    wrapper.unmount()
  })

  it('the compact button runs /compact, also mid-turn, where the server queues it', async () => {
    const wrapper = await mountConnected()
    const button = wrapper.find('[data-testid="compact-button"]')
    expect(button.exists()).toBe(true)
    expect(button.attributes('disabled')).toBeUndefined()
    await button.trigger('click')
    expect(wrapper.emitted('runCommand')).toEqual([['/compact']])

    const state = createState('s1')
    state.status = 'busy'
    await wrapper.setProps({ state })
    expect(button.attributes('disabled')).toBeUndefined()
    await button.trigger('click')
    expect(wrapper.emitted('runCommand')).toEqual([['/compact'], ['/compact']])
  })

  it('without the inventory the effort is a read-out', async () => {
    wire = await Wire.connect()
    const wrapper = mountBar({ effort: 'high' })
    await flushPromises()
    const frame = wire.sent('server.info').at(-1)
    if (!frame) throw new Error('no server.info sent')
    wire.socket.fail(-32001, 'forbidden', 'no info for you', frame.id)
    await flushPromises()

    expect(wrapper.find('[data-testid="effort-select"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="effort-state"]').text()).toBe('effort: high')
  })
})

/**
 * C-AGT-4.c: the status bar gains a primary-agent select beside the model
 * control. The roster comes from `agents.list` (the `mode` field C-AGT-4.c adds
 * server-side), the pick rides `command.exec` through the existing
 * runCommand emit — `/agent use <name>` — and, exactly like the model
 * control, a pick is only a REQUEST: the element stays on the summary's
 * entry until (and unless) session.updated moves `summary.agent`.
 */
describe('StatusBar primary-agent select (C-AGT-4.c)', { retry: 0 }, () => {
  const rosterResult = {
    items: [
      { name: 'worker', description: '', model: '', provider: '', permissionMode: 'default', active: true, mode: 'all' },
      { name: 'scout', description: '', model: '', provider: '', permissionMode: 'default', active: false, mode: 'subagent' },
    ],
  }

  async function mountWithRoster(items: Record<string, unknown>[] = rosterResult.items) {
    const wrapper = await mountConnected()
    wire.answer('agents.list', { items })
    await flushPromises()
    return wrapper
  }

  it('feeds the select from agents.list and commands the switch', async () => {
    const wrapper = await mountWithRoster()
    expect(wire.sent('agents.list')).toHaveLength(1)

    const select = wrapper.find('[data-testid="agent-select"]')
    expect(select.exists()).toBe(true)
    // `scout` declares mode: subagent — it never presents as a primary.
    expect(select.findAll('option').map((option) => option.text())).toEqual(['default agent', 'worker'])
    expect((select.element as HTMLSelectElement).value).toBe('')

    await select.setValue('worker')
    expect(wrapper.emitted('runCommand')).toEqual([['/agent use worker']])
  })

  it('a pending pick parks until the summary moves, then repainting follows', async () => {
    const wrapper = await mountWithRoster()
    const select = wrapper.find('[data-testid="agent-select"]')
    await select.setValue('worker')
    expect(wrapper.emitted('runCommand')).toEqual([['/agent use worker']])
    expect((select.element as HTMLSelectElement).value).toBe('')

    await wrapper.setProps({
      summary: sessionSummary('s1', { provider: 'openai', model: 'gpt-5', agent: 'worker' }) as unknown as SessionSummary,
    })
    expect((select.element as HTMLSelectElement).value).toBe('worker')
    // The default-agent placeholder only exists while nothing is chosen.
    expect(select.findAll('option').map((option) => option.text())).toEqual(['worker'])
  })

  it('re-picking the current agent sends nothing', async () => {
    const wrapper = await mountWithRoster()
    await wrapper.setProps({
      summary: sessionSummary('s1', { provider: 'openai', model: 'gpt-5', agent: 'worker' }) as unknown as SessionSummary,
    })
    await wrapper.find('[data-testid="agent-select"]').setValue('worker')
    expect(wrapper.emitted('runCommand')).toBeUndefined()
  })

  it('a current agent missing from the roster stays selectable', async () => {
    const wrapper = await mountConnected()
    await wrapper.setProps({
      summary: sessionSummary('s1', { provider: 'openai', model: 'gpt-5', agent: 'ghost' }) as unknown as SessionSummary,
    })
    wire.answer('agents.list', { items: rosterResult.items })
    await flushPromises()
    const select = wrapper.find('[data-testid="agent-select"]')
    expect(select.findAll('option').map((option) => option.text())).toEqual(['ghost', 'worker'])
    expect((select.element as HTMLSelectElement).value).toBe('ghost')
  })

  it('a row without the mode key defaults to all', async () => {
    const wrapper = await mountConnected()
    // An older server's rows carry no `mode`; leniency keeps them primaries.
    wire.answer('agents.list', { items: [{ name: 'old', description: '', model: '', provider: '', permissionMode: 'default', active: true }] })
    await flushPromises()
    const select = wrapper.find('[data-testid="agent-select"]')
    expect(select.findAll('option').map((option) => option.text())).toEqual(['default agent', 'old'])
  })

  it('an unanswered roster request keeps the select off the bar', async () => {
    const wrapper = await mountConnected()
    expect(wrapper.find('[data-testid="agent-select"]').exists()).toBe(false)
  })
})

describe('StatusBar spend bound (WEB-5 parity)', () => {
  function mountState(unpriced: boolean, spentUsd: number) {
    const state = createState('s1')
    state.spentUsd = spentUsd
    state.unpriced = unpriced
    return mount(StatusBar, {
      props: {
        state,
        summary: sessionSummary('s1') as unknown as SessionSummary,
        contextPct: null,
        connection: 'live',
      },
    })
  }

  it('renders an exact figure for a priced session', () => {
    const wrapper = mountState(false, 1.5)
    const spend = wrapper.find('[data-testid="spend"]')
    expect(spend.text()).toBe('$1.50')
    expect(spend.attributes('data-unpriced')).toBe('false')
    expect(spend.attributes('title')).toBe('Spent this session')
  })

  it('marks the lower bound when the snapshot says the model is unpriced', () => {
    const wrapper = mountState(true, 0)
    const spend = wrapper.find('[data-testid="spend"]')
    expect(spend.text()).toBe('≥$0.00')
    expect(spend.attributes('data-unpriced')).toBe('true')
    expect(spend.attributes('title')).toContain('lower bound')
  })

  // C-SES-2.c: the badge no longer waits for the next snapshot. A usage
  // frame in the middle of the FIRST turn of a never-snapshotted state —
  // the exact shape a fresh `serve` session streams — is enough.
  it('reads ≥ on a live turn the moment a usage frame names an unpriced model', async () => {
    const state = reactive(createState('s1'))
    state.turnId = 't1'
    const wrapper = mount(StatusBar, {
      props: {
        state,
        summary: sessionSummary('s1') as unknown as SessionSummary,
        contextPct: null,
        connection: 'live',
      },
    })
    expect(wrapper.find('[data-testid="spend"]').text()).toBe('$0.00')

    applyEvent(state, {
      sessionId: 's1', seq: 1, type: 'usage.updated', ts: 1, durable: true, turnId: 't1',
      data: { step: 1, turnUsage: { totalTokens: 10, costUsd: 0, unpricedModel: 'mystery-9' } },
    })
    await wrapper.vm.$nextTick()

    const spend = wrapper.find('[data-testid="spend"]')
    expect(spend.text(), 'the live turn is a lower bound from its first call').toBe('≥$0.00')
    expect(spend.attributes('data-unpriced')).toBe('true')

    applyEvent(state, {
      sessionId: 's1', seq: 2, type: 'usage.updated', ts: 2, durable: true, turnId: 't1',
      data: { step: 2, turnUsage: { totalTokens: 20, costUsd: 0.25, unpricedModel: null } },
    })
    await wrapper.vm.$nextTick()

    expect(wrapper.find('[data-testid="spend"]').text(), 'the bound grows, the badge stays').toBe('≥$0.25')
  })
})

/**
 * P-CTX.g: the context meter is a button now — it opens the Context panel —
 * and the bar carries a cache read-out computed from the live turn usage.
 */
describe('StatusBar PR chip (C-AGT-6.e)', () => {
  const pr = { number: 123, state: 'OPEN', url: 'https://github.example/o/r/pull/123', checks: 'pass' }

  it('links the number and carries the CI dot once the cache has an answer', () => {
    const wrapper = mountBar({ pr })
    const chip = wrapper.find('[data-testid="pr-chip"]')
    expect(chip.exists()).toBe(true)
    expect(chip.attributes('href')).toBe(pr.url)
    expect(chip.attributes('target')).toBe('_blank')
    expect(chip.attributes('rel')).toBe('noopener noreferrer')
    expect(chip.text()).toContain('#123')
    expect(chip.find('[data-testid="pr-dot"]').classes()).toContain('is-pass')
    expect(chip.attributes('title')).toContain('CI: pass')
  })

  it('colors the dot for a failed or still-running rollup', () => {
    for (const [checks, expected] of [['fail', 'is-fail'], ['pending', 'is-pending']] as const) {
      const wrapper = mountBar({ pr: { ...pr, checks } })
      expect(wrapper.find('[data-testid="pr-dot"]').classes()).toContain(expected)
    }
  })

  it('exposes the PR state and CI rollup as accessible text beside the hidden dot (UX-13)', () => {
    const wrapper = mountBar({ pr })
    const chip = wrapper.find('[data-testid="pr-chip"]')
    expect(chip.find('[data-testid="pr-dot"]').attributes('aria-hidden')).toBe('true')
    expect(chip.find('.sr-only').text()).toBe('OPEN · pass')
    // The plain-text (non-linkable scheme) variant exposes it too.
    const plain = mountBar({ pr: { ...pr, url: 'javascript:alert(1)' } })
    expect(plain.find('[data-testid="pr-chip"]').element.tagName).toBe('SPAN')
    expect(plain.find('[data-testid="pr-chip"] .sr-only').text()).toBe('OPEN · pass')
  })

  it('stays out of the bar while the watch has no cached answer', () => {
    expect(mountBar().find('[data-testid="pr-chip"]').exists()).toBe(false)
    expect(mountBar({ pr: null }).find('[data-testid="pr-chip"]').exists()).toBe(false)
  })
})

/**
 * CW-SEC-03 (handoff per rv1103/g4d): the chip links only absolute http(s)
 * targets. Any other scheme the server might echo keeps the identical chip
 * as text — no anchor, no href, no click-through to javascript: or data:.
 */
describe('StatusBar PR chip scheme gate (CW-SEC-03)', () => {
  const base = { number: 7, state: 'OPEN', checks: 'pass' }

  it('renders the anchor for an absolute http url', () => {
    const wrapper = mountBar({ pr: { ...base, url: 'http://example.test/o/r/pull/7' } })
    const chip = wrapper.find('[data-testid="pr-chip"]')
    expect(chip.exists()).toBe(true)
    expect(chip.element.tagName).toBe('A')
    expect(chip.attributes('href')).toBe('http://example.test/o/r/pull/7')
  })

  it.each([
    ['javascript:alert(1)', 'javascript:alert(1)'],
    ['data url', 'data:text/html,<script>alert(1)</script>'],
    ['ftp url', 'ftp://example.test/pull/7'],
    ['scheme-relative', '//example.test/pull/7'],
    ['bare relative', 'pull/7'],
    ['empty string', ''],
  ])('keeps the %s chip as plain text', (_label, url) => {
    const wrapper = mountBar({ pr: { ...base, url } })
    const chip = wrapper.find('[data-testid="pr-chip"]')
    expect(chip.exists(), 'the answer still shows').toBe(true)
    expect(chip.element.tagName).toBe('SPAN')
    expect(chip.attributes('href')).toBeUndefined()
    expect(chip.text()).toContain('#7')
    expect(chip.find('[data-testid="pr-dot"]').exists()).toBe(true)
  })

  it('accepts the HTTPS upper-case spelling', () => {
    const wrapper = mountBar({ pr: { ...base, url: 'HTTPS://EXAMPLE.TEST/pull/7' } })
    expect(wrapper.find('[data-testid="pr-chip"]').element.tagName).toBe('A')
  })
})

describe('StatusBar context meter and cache (P-CTX.g)', () => {
  function mountWith(state: ReturnType<typeof createState>, contextPct: number | null) {
    return mount(StatusBar, {
      props: {
        state,
        summary: sessionSummary('s1') as unknown as SessionSummary,
        contextPct,
        connection: 'live',
      },
    })
  }

  it('opens the Context panel from the meter button', async () => {
    const panels = usePanelsStore()
    const wrapper = mountWith(createState('s1'), 41)
    const meter = wrapper.find('[data-testid="context-meter"]')
    expect(meter.element.tagName).toBe('BUTTON')
    expect(meter.text()).toContain('41%')
    await meter.trigger('click')
    expect(panels.active).toBe('context')
    expect(panels.open).toBe(true)
  })

  it('keeps the meter without a percentage when the window is unmeasured', () => {
    const wrapper = mountWith(createState('s1'), null)
    const meter = wrapper.find('[data-testid="context-meter"]')
    expect(meter.element.tagName).toBe('BUTTON')
    expect(meter.text()).toContain('tok')
  })

  it('says when the window is a guess', () => {
    const state = createState('s1')
    expect(mountWith(state, 41).find('[data-testid="window-assumed"]').exists()).toBe(false)
    state.contextWindowAssumed = true
    expect(mountWith(state, 41).find('[data-testid="window-assumed"]').text()).toBe('assumed window')
    expect(mountWith(state, null).find('[data-testid="window-assumed"]').exists(), 'no percentage, nothing to qualify').toBe(false)
  })

  it('shows what the session may spend beside what it spent', () => {
    const state = createState('s1')
    state.spentUsd = 1.5
    state.spendCapUsd = 5
    expect(mountWith(state, null).find('[data-testid="spend"]').text()).toBe('$1.50 of $5.00')
  })

  describe('cache read-out', () => {
    function mountUsage(usage: Record<string, unknown> | null) {
      const state = createState('s1')
      if (usage) state.turnUsage = usage as never
      return mountWith(state, null)
    }

    it('shows nothing before any usage was measured', () => {
      const wrapper = mountUsage(null)
      expect(wrapper.find('[data-testid="status-cache"]').exists()).toBe(false)
    })

    // The totalTokens leg deliberately carries an output bucket on top of the
    // prompt identity (700 output on every fixture): an implementation that
    // divided by totalTokens instead of the prompt buckets would answer 53% /
    // 51% / 67% and fall over these pins. (Review NIT, P-CTX.g weld.)
    it('reads the OpenAI shape as read / (read + input)', () => {
      const wrapper = mountUsage({ totalTokens: 1700, outputTokens: 700, inputTokens: 100, cacheReadTokens: 900, cacheCreationTokens: null })
      expect(wrapper.find('[data-testid="status-cache"]').text()).toBe('cache 90%')
    })

    it('uses the three-bucket identity when creation is reported', () => {
      const wrapper = mountUsage({ totalTokens: 1750, outputTokens: 700, inputTokens: 100, cacheReadTokens: 900, cacheCreationTokens: 50 })
      expect(wrapper.find('[data-testid="status-cache"]').text()).toBe('cache 86%')
    })

    it('never turns an unreported bucket into a zero', () => {
      const wrapper = mountUsage({ totalTokens: 1000, inputTokens: null, cacheReadTokens: 900, cacheCreationTokens: null })
      expect(wrapper.find('[data-testid="status-cache"]').exists()).toBe(false)
    })

    // The two edges the TUI pins: a zero prompt identity hides the read-out,
    // and a measured zero renders as 'cache 0%' rather than vanishing.
    it('hides the read-out when the prompt identity is zero', () => {
      const wrapper = mountUsage({ totalTokens: 0, inputTokens: 0, cacheReadTokens: 0, cacheCreationTokens: null })
      expect(wrapper.find('[data-testid="status-cache"]').exists()).toBe(false)
    })

    it('renders a measured zero cache hit as 0%', () => {
      const wrapper = mountUsage({ totalTokens: 100, inputTokens: 100, cacheReadTokens: 0, cacheCreationTokens: null })
      expect(wrapper.find('[data-testid="status-cache"]').text()).toBe('cache 0%')
    })

    it('keeps the last share after the turn and tells its age', async () => {
      vi.useFakeTimers({ now: Date.UTC(2026, 0, 1, 12) })
      try {
        const state = reactive(createState('s1'))
        state.cache = { share: 90, at: Date.UTC(2026, 0, 1, 11, 57) }
        const wrapper = mountWith(state, null)
        const cache = wrapper.find('[data-testid="status-cache"]')
        expect(cache.text()).toBe('cache 90% · 3m ago')
        await vi.advanceTimersByTimeAsync(120_000)
        expect(cache.text()).toBe('cache 90% · 5m ago')
        wrapper.unmount()
        expect(vi.getTimerCount()).toBe(0)
      } finally {
        vi.useRealTimers()
      }
    })

    it('tracks the live turn through usage frames', async () => {
      const state = reactive(createState('s1'))
      state.turnId = 't1'
      const wrapper = mountWith(state, null)
      expect(wrapper.find('[data-testid="status-cache"]').exists()).toBe(false)

      applyEvent(state, {
        sessionId: 's1', seq: 1, type: 'usage.updated', ts: 1, durable: true, turnId: 't1',
        data: { step: 1, turnUsage: { totalTokens: 2700, outputTokens: 700, inputTokens: 200, cacheReadTokens: 1800, cacheCreationTokens: null, costUsd: 0.1, unpricedModel: null } },
      })
      await wrapper.vm.$nextTick()
      expect(wrapper.find('[data-testid="status-cache"]').text()).toBe('cache 90%')
    })
  })
})

/**
 * STEP-31: the turn-state surface announces — as its own sr-only sibling,
 * never by making the visible span live. The sibling-shape source pin is
 * the mutation guard: set aria-live on the visible span instead and it
 * reds. The region is exactly one, its `aria-live="polite"` is static
 * markup (the 045 re-qualification defect — flipping live at content time
 * — must not be re-imported), and it carries only the curated transition
 * labels: the busy leg of the visible read-out re-renders every second
 * with the elapsed timer and stays off the live region by design.
 */
describe('StatusBar turn-state announcement (STEP-31)', () => {
  const src = readFileSync(resolve(process.cwd(), 'src-web/components/StatusBar.vue'), 'utf8')

  it('carries exactly one status live region, as a sibling of the silent visible span', () => {
    expect((src.match(/role="status"/g) ?? []).length).toBe(1)
    expect((src.match(/aria-live/g) ?? []).length).toBe(1)
    // Static attribute, never a bound :aria-live flipped at content time.
    expect(src).toContain('aria-live="polite"')
    expect(src).not.toContain(':aria-live')
    // Sibling shape: the visible state span keeps its byte-unchanged DOM —
    // no role, no aria-live — and the announcement is its own sr-only <p>.
    expect(src).toContain('<span class="item state" :class="state.status">{{ statusText }}</span>')
    expect(src).toContain('<p class="sr-only" role="status" aria-live="polite" data-testid="state-announcement">{{ announcedState }}</p>')
  })

  function mountWithStatus(status: 'idle' | 'busy' | 'waiting_permission') {
    const state = createState('s1')
    state.status = status
    return mount(StatusBar, {
      props: {
        state,
        summary: sessionSummary('s1') as unknown as SessionSummary,
        contextPct: null,
        connection: 'live',
      },
    })
  }

  it('announces only the curated labels: working and waiting, never idle', () => {
    expect(mountWithStatus('idle').find('[data-testid="state-announcement"]').text()).toBe('')
    expect(mountWithStatus('busy').find('[data-testid="state-announcement"]').text()).toBe('working')
    expect(mountWithStatus('waiting_permission').find('[data-testid="state-announcement"]').text()).toBe('waiting for you')
  })

  it('the region re-renders when the turn moves to waiting-for-permission', async () => {
    const state = reactive(createState('s1'))
    const wrapper = mount(StatusBar, {
      props: {
        state,
        summary: sessionSummary('s1') as unknown as SessionSummary,
        contextPct: null,
        connection: 'live',
      },
    })
    const region = wrapper.find('[data-testid="state-announcement"]')
    expect(region.text()).toBe('')

    state.status = 'busy'
    await wrapper.vm.$nextTick()
    expect(region.text()).toBe('working')

    state.status = 'waiting_permission'
    await wrapper.vm.$nextTick()
    expect(region.text(), 'the action-required transition changes the announced text').toBe('waiting for you')
  })
})
