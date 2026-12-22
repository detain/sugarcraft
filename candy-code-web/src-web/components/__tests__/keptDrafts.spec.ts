import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Component } from 'vue'
import { Wire } from '../../stores/agents/__tests__/harness'
import { foldRuns } from '../../stores/agents/tree'
import { useWorkflowsStore } from '../../stores/agents/workflows'
import { useApprovalsStore, type SessionAsk } from '../../stores/approvals'
import { useDraftsStore } from '../../stores/drafts'
import type { SettingRow } from '../../stores/settings/fields'
import AgentView from '../agents/AgentView.vue'
import SessionTile from '../grid/SessionTile.vue'
import BackgroundPanel from '../panels/BackgroundPanel.vue'
import GeneratePanel from '../panels/GeneratePanel.vue'
import MemoryPanel from '../panels/MemoryPanel.vue'
import ProcessesSection from '../panels/ProcessesSection.vue'
import WorkflowPanel from '../panels/WorkflowPanel.vue'
import PermissionCard from '../PermissionCard.vue'
import SettingsField from '../settings/SettingsField.vue'

/**
 * What was typed into any editor of the page is there again after the editor
 * was torn down (the drawer closed, another tab, another view), and belongs to
 * what it was typed for: another session's editor does not show it.
 */

enableAutoUnmount(afterEach)

let wire: Wire

beforeEach(() => {
  setActivePinia(createPinia())
  wire = new Wire()
  localStorage.clear()
})

type Shown = ReturnType<typeof mount>
type Props = Record<string, unknown>

const run = foldRuns([{ id: 'a1', name: 'reviewer', op: 'started', task: 'review', seq: 1 }])['a1']
const ask = (askId: string) => ({ askId, tool: 'Bash', arguments: { command: 'ls' }, options: ['once', 'reject'], source: 'gate' })
const setting = (key: string): SettingRow => ({ key, type: 'json', label: key, group: 'g', applies: 'live' }) as unknown as SettingRow
const field = (key: string): Props => ({ row: setting(key), effective: undefined, editable: true, reason: null, staged: undefined })

async function answerShells(): Promise<void> {
  if (wire.sent('shells.list').length > 0) {
    await wire.answer('shells.list', { items: [{ shellId: 'sh1', label: 'top', state: 'running', interactive: true, ageSeconds: 1, expired: false }] })
  }
}

const EDITORS: { name: string; component: Component; props: Props; other: Props; input: string; text: string; ready?: (shown: Shown) => Promise<void> }[] = [
  { name: 'a new note', component: MemoryPanel, props: { sessionId: 's1' }, other: { sessionId: 's2' }, input: 'memory-draft', text: 'half a note' },
  { name: 'a message to an agent', component: AgentView, props: { sessionId: 's1', run }, other: { sessionId: 's2', run }, input: 'agent-input', text: 'also the tests' },
  { name: 'a background task', component: BackgroundPanel, props: { sessionId: 's1' }, other: { sessionId: 's2' }, input: 'bg-task', text: 'read the docs' },
  { name: 'the variables of a workflow', component: WorkflowPanel, props: { sessionId: 's1' }, other: { sessionId: 's2' }, input: 'workflow-vars', text: 'topic=parsers' },
  { name: 'a picture\'s prompt', component: GeneratePanel, props: { sessionId: 's1' }, other: { sessionId: 's2' }, input: 'generate-prompt', text: 'a red boat' },
  { name: 'what the picture should not have', component: GeneratePanel, props: { sessionId: 's1' }, other: { sessionId: 's2' }, input: 'generate-negative', text: 'people' },
  { name: 'a line for a process', component: ProcessesSection, props: { sessionId: 's1' }, other: { sessionId: 's2' }, input: 'proc-input', text: 'make test', ready: async (shown) => {
    await answerShells()
    await shown.find('[data-testid="proc-head-sh1"]').trigger('click')
  } },
  { name: 'a prompt in a grid tile', component: SessionTile, props: { id: 's1', focused: true }, other: { id: 's2', focused: true }, input: 'tile-input', text: 'go on' },
  { name: 'the note of a question', component: PermissionCard, props: { ask: ask('q1'), canAnswer: true }, other: { ask: ask('q2'), canAnswer: true }, input: 'ask-note', text: 'use the other file' },
  { name: 'a setting that does not parse yet', component: SettingsField, props: field('hooks'), other: field('rules'), input: 'settings-input', text: '{"a":' },
]

describe('text typed into an editor', () => {
  it.each(EDITORS)('$name', async ({ component, props, other, input, text, ready }) => {
    vi.stubGlobal('confirm', () => true)
    await wire.connect(() => { useWorkflowsStore().available = true; useWorkflowsStore().names = ['w'] }, { features: { methods: [], events: [], media: { image: true, video: false } } })
    const show = async (what: Props): Promise<Shown> => {
      const shown = mount(component, { props: what })
      await flushPromises()
      await ready?.(shown)
      await flushPromises()
      return shown
    }
    const field = (shown: Shown) => shown.find<HTMLInputElement>(`[data-testid="${input}"]`)

    const first = await show(props)
    await field(first).setValue(text)
    expect(useDraftsStore().unsaved).toBe(true)
    first.unmount()

    const another = await show(other)
    expect(field(another).element.value).toBe('')
    another.unmount()

    const again = await show(props)
    expect(field(again).element.value).toBe(text)
  })
})

describe('notes being edited', () => {
  const NOTES = [{ id: 'n1', scope: 'project', content: 'one' }, { id: 'n2', scope: 'project', content: 'two' }]
  const list = async () => {
    await wire.answer('memory.list', { items: NOTES })
    await flushPromises()
  }

  it('keeps each one through another panel and another session, and sends what was typed for it', async () => {
    await wire.connect()
    const first = mount(MemoryPanel, { props: { sessionId: 's1' } })
    await list()
    for (const button of first.findAll('[data-testid="memory-edit"]')) await button.trigger('click')
    expect(useDraftsStore().unsaved, 'nothing was changed yet').toBe(false)
    const texts = first.findAll('[data-testid="memory-edit-text"]')
    await texts[0]?.setValue('one, changed')
    await texts[1]?.setValue('')
    expect(useDraftsStore().unsaved).toBe(true)

    await first.setProps({ sessionId: 's2' })
    await list()
    expect(first.find('[data-testid="memory-edit-text"]').exists(), 'the other project\'s note of that name').toBe(false)
    first.unmount()

    const again = mount(MemoryPanel, { props: { sessionId: 's1' } })
    await list()
    const kept = again.findAll<HTMLTextAreaElement>('[data-testid="memory-edit-text"]')
    expect(kept.map((area) => area.element.value)).toEqual(['one, changed', ''])
    await again.findAll('[data-testid="memory-edit-save"]')[0]?.trigger('click')
    expect(wire.sent('memory.edit').at(-1)?.params).toMatchObject({ sessionId: 's1', id: 'n1', content: 'one, changed' })
    // More is typed before the answer comes: that is not what was saved.
    await kept[0]?.setValue('one, changed twice')
    await wire.answer('memory.edit', { id: 'n1' })
    await list()
    expect(again.findAll<HTMLTextAreaElement>('[data-testid="memory-edit-text"]')[0]?.element.value).toBe('one, changed twice')

    for (const button of again.findAll('[data-testid="memory-edit-cancel"]')) await button.trigger('click')
    expect(useDraftsStore().unsaved).toBe(false)
  })
})

describe('an edit of a note that is gone', () => {
  const NOTES = [{ id: 'n1', scope: 'project', content: 'one' }, { id: 'n2', scope: 'project', content: 'two' }]
  const homeless = (panel: Shown) => panel.findAll('[data-testid="memory-homeless"]')

  async function edited(): Promise<Shown> {
    await wire.connect()
    const panel = mount(MemoryPanel, { props: { sessionId: 's1' } })
    await wire.answer('memory.list', { items: NOTES })
    for (const button of panel.findAll('[data-testid="memory-edit"]')) await button.trigger('click')
    await panel.findAll('[data-testid="memory-edit-text"]')[0]?.setValue('one, changed')
    return panel
  }

  it('is shown once its save says so, and can go on as a new note', async () => {
    const panel = await edited()
    await panel.find('[data-testid="memory-draft"]').setValue('begun before')
    await panel.findAll('[data-testid="memory-edit-save"]')[0]?.trigger('click')
    await wire.fail('memory.edit', -32004, 'note_not_found', 'no note n1')
    await wire.answer('memory.list', { items: [] })
    // The other note was opened and not changed: nothing of it would be lost.
    expect(homeless(panel)).toHaveLength(1)
    expect(homeless(panel)[0]?.text()).toContain('one, changed')
    expect(panel.find('[role="alert"]').text()).toContain('no note n1')

    await panel.find('[data-testid="memory-homeless-keep"]').trigger('click')
    expect(homeless(panel)).toHaveLength(0)
    expect(panel.find<HTMLTextAreaElement>('[data-testid="memory-draft"]').element.value).toBe('begun before\n\none, changed')
  })

  it('is shown when the panel opens again, and nothing asks about it once it is discarded', async () => {
    (await edited()).unmount()
    const panel = mount(MemoryPanel, { props: { sessionId: 's1' } })
    await flushPromises()
    expect(homeless(panel), 'not before the list says it is gone').toHaveLength(0)
    await wire.answer('memory.list', { items: [NOTES[1]] })
    expect(homeless(panel)).toHaveLength(1)
    await panel.find('[data-testid="memory-homeless-discard"]').trigger('click')
    expect(homeless(panel)).toHaveLength(0)
    expect(useDraftsStore().unsaved).toBe(false)
  })

  it('is not taken for gone by a search or another scope, which list other notes', async () => {
    const panel = await edited()
    await panel.find('[data-testid="memory-search"]').setValue('two')
    await panel.find('[role="search"]').trigger('submit')
    await wire.answer('memory.search', { items: [NOTES[1]] })
    expect(homeless(panel)).toHaveLength(0)
    await panel.find('[data-testid="memory-scope-user"]').trigger('click')
    await wire.answer('memory.list', { items: [] })
    expect(homeless(panel)).toHaveLength(0)
  })
})

describe('drafts that are done with', () => {
  it('a question that was answered takes its note along', async () => {
    await wire.connect()
    const approvals = useApprovalsStore()
    approvals.byAsk['q1'] = { ...ask('q1'), sessionId: 's1' } as unknown as SessionAsk
    approvals.byAsk = { ...approvals.byAsk }
    await flushPromises()
    useDraftsStore().put('ask:q1', 'use the other file')
    approvals.remove('q1')
    await flushPromises()
    expect(useDraftsStore().texts).toEqual({})
  })

  it('a prompt that was sent stays in its field and is unsaved again once it is changed', async () => {
    await wire.connect(() => {}, { features: { methods: [], events: [], media: { image: true, video: false } } })
    const shown = mount(GeneratePanel, { props: { sessionId: 's1' } })
    await shown.find('[data-testid="generate-prompt"]').setValue('a red boat')
    await shown.find('form').trigger('submit')
    await wire.answer('generate.submit', { jobId: 'j1' })
    await flushPromises()
    expect(shown.find<HTMLTextAreaElement>('[data-testid="generate-prompt"]').element.value).toBe('a red boat')
    expect(useDraftsStore().unsaved).toBe(false)
    await shown.find('[data-testid="generate-prompt"]').setValue('a red boat at sea')
    expect(useDraftsStore().unsaved).toBe(true)
  })
})
