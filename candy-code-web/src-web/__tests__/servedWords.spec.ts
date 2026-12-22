import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import PermissionCard from '../components/PermissionCard.vue'
import QueueStrip from '../components/QueueStrip.vue'
import ToolCard from '../components/ToolCard.vue'
import SessionTile from '../components/grid/SessionTile.vue'
import { sessionStatus } from '../lib/format'
import { resetWebStrings, setWebStrings } from '../lib/i18n'
import { WEB_STRINGS_EN } from '../lib/strings.en.generated'
import type { PendingAsk, ProtocolEvent } from '../protocol/generated'
import { Wire } from '../components/grid/__tests__/harness'
import { PANELS, panelLabel } from '../stores/agents/panels'
import { applyEvent, createState, overflowNoticeCopy, stopText, type ToolItem } from '../stores/reducer'
import { useSessionStore } from '../stores/session'

/**
 * Words the page composes itself, short ones included, follow the language
 * the server serves. Every string is served as `<key>` with its
 * parameters behind it, so an English literal left in the code shows.
 */
beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
  setWebStrings(Object.fromEntries(Object.entries(WEB_STRINGS_EN).map(([key, text]) => [
    key,
    `<${key}>${(text.match(/\{[A-Za-z_]+\}/g) ?? []).join(',')}`,
  ])))
})
afterEach(resetWebStrings)

function notice(event: { type: string; data: Record<string, unknown> }): string {
  const state = createState('s1')
  applyEvent(state, { sessionId: 's1', seq: 1, ts: 1, durable: true, turnId: 't1', ...event } as unknown as ProtocolEvent)
  return state.items.map((item) => (item.kind === 'notice' ? String(item.content) : '')).join('')
}

describe('words the page composes', () => {
  it('says why a turn stopped', () => {
    expect(['cancelled', 'max_steps', 'length', 'spend_cap', 'loop_guard', 'error', 'odd'].map((reason) => stopText(reason))).toEqual([
      '<web.transcript.stop_cancelled>',
      '<web.transcript.stop_max_steps>',
      '<web.transcript.stop_length>',
      '<web.transcript.stop_spend_cap>',
      '<web.transcript.stop_loop_guard>',
      '<web.transcript.stop_error>',
      '<web.transcript.stop_other>odd',
    ])
    expect(stopText('error', 'no route')).toBe('<web.transcript.stop_error_reason>no route')
  })

  it('says that the history was compacted, the cap reached and events lost', () => {
    expect(notice({ type: 'compaction.completed', data: { kind: 'auto', before: 900, after: 100 } })).toBe('<web.transcript.compacted>auto,900,100')
    expect(notice({ type: 'spend_cap.breached', data: { spent: 1.5, cap: 1 } })).toBe('<web.transcript.spend_cap>$1.50,$1.00')
    expect(overflowNoticeCopy(7, false)).toBe('<web.transcript.overflow>7')
    expect(overflowNoticeCopy(0, true)).toBe('<web.transcript.host_lost>')
  })

  it('names every panel and every state of a session', () => {
    expect(PANELS.map(panelLabel)).toEqual(PANELS.map((panel) => `<web.chrome.panels.name_${panel}>`))
    expect((['busy', 'waiting_permission', 'idle', 'closed'] as const).map(sessionStatus)).toEqual([
      '<web.chrome.status.working>', '<web.chrome.status.waiting>', '<web.chrome.status.idle>', '',
    ])
  })

  it('names who refused a tool call, and the diff of the server', () => {
    const denied = (kind: string): string => mount(ToolCard, {
      props: { item: { kind: 'tool', id: 'c1', name: 'Bash', arguments: {}, status: 'denied', denial: { kind, reason: 'x' } } as unknown as ToolItem },
    }).html()
    expect(denied('Refused')).toContain('web.transcript.denial_permission')
    expect(denied('Unanswered')).toContain('web.transcript.denial_unanswered')
    expect(denied('Hook')).toContain('web.transcript.denial_hook')

    const ask = { askId: 'a', toolCallId: 'c', tool: 'Edit', arguments: { file_path: 'a.ts' }, options: ['once'], diff: '--- a/a.ts\n+++ b/a.ts\n@@ -1 +1 @@\n-x\n+y\n' }
    const card = mount(PermissionCard, { props: { ask: ask as unknown as PendingAsk, canAnswer: true } })
    expect(card.find('[data-testid="ask-diff"] summary').text()).toContain('<web.approvals.server_diff>a.ts')
  })

  it('says how much of a queued message is not shown', () => {
    const strip = mount(QueueStrip, { props: { queue: [{ queueId: 'q', text: 'x'.repeat(200), position: 1 }] } })
    expect(strip.find('[data-testid="queue-more"]').text()).toBe('<web.composer.queue_more>40')
  })

  it('says on a tile what its session does', async () => {
    await Wire.connect()
    const session = useSessionStore('s1')
    const tile = mount(SessionTile, { props: { id: 's1', focused: true } })
    const words = async (): Promise<string> => {
      await flushPromises()
      return tile.find('[data-testid="tile-spend"]').text()
    }
    expect(await words()).toBe('<web.chrome.status.idle> · $0.00')
    session.state.queue = [{ queueId: 'q', text: 'later', position: 1 }]
    expect(await words()).toBe('<web.composer.queue_count>1 · $0.00')
    session.state.status = 'busy'
    session.state.step = 2
    session.state.maxSteps = 8
    expect(await words()).toBe('<web.chrome.status.step>2,8 · $0.00')
    session.state.status = 'waiting_permission'
    expect(await words()).toBe('<web.chrome.status.waiting> · $0.00')
    tile.unmount()
  })
})
