import { describe, expect, it } from 'vitest'
import type { SessionSnapshot } from '../../protocol/generated'
import { applyOlderPage, applySnapshot, createState, itemsFromRow } from '../reducer'
import { isPainted, isSettledNarration, leadContext, LIVE_STEP_ID, paintedIndexes } from '../stepNarration'

type Row = Record<string, unknown>

const step = (content: string, stepId: string, extra: Row = {}): Row =>
  ({ role: 'assistant', content, stepId, userVisible: false, toolCalls: [{ name: 'Write', id: `${stepId}:call` }], ...extra })
const tool = (id: string, stepId: string): Row =>
  ({ role: 'assistant', content: 'done', stepId, toolResults: [{ name: 'Write', result: 'ok', id }] })

function snapshot(messages: Row[]): SessionSnapshot {
  return { messages, status: 'idle', queue: [], pendingAsks: [] } as unknown as SessionSnapshot
}

function contents(messages: Row[]): string[] {
  const state = createState('s1')
  applySnapshot(state, snapshot(messages))
  return state.items.map((item) => `${item.kind}:${'content' in item ? String(item.content) : ''}`)
}

describe('step narration: the model\'s prose between tool calls', () => {
  it('a settled step\'s prose is painted; harness rows and empty step rows are not', () => {
    expect(isSettledNarration(step('First the config.', 's_a_1'))).toBe(true)
    expect(isPainted(step('First the config.', 's_a_1'))).toBe(true)
    expect(isPainted(step('', 's_a_1'))).toBe(false)
    expect(isPainted({ role: 'user', content: '<turn-context>', userVisible: false })).toBe(false)
    expect(isPainted({ role: 'assistant', content: 'summary', userVisible: false })).toBe(false)
    expect(isPainted(step('boom', 's_a_1', { error: true }))).toBe(false)
    expect(isSettledNarration(step('compacted', 's_a_1', { uiOnly: true }))).toBe(true)
    expect(isSettledNarration({ role: 'assistant', content: 'live', uiOnly: true, stepId: LIVE_STEP_ID })).toBe(false)
  })

  it('a narration shows its prose without the thought its tool row already carries', () => {
    const [item] = itemsFromRow(step('Reading the file.', 's_a_1', { reasoning: 'look first' }), 0)
    expect(item).toMatchObject({ kind: 'assistant', content: 'Reading the file.' })
    expect('reasoning' in item! ? item.reasoning : undefined).toBeUndefined()
  })

  it('a snapshot shows every step\'s prose in order between its tool rows', () => {
    expect(contents([
      { role: 'user', content: 'write the files' },
      step('First I will create the config file.', 's_a_1'),
      tool('w1', 's_a_1'),
      step('Config written. Now the two sources.', 's_a_2'),
      tool('w2', 's_a_2'),
      { role: 'assistant', content: 'All three files are written.', stepId: 's_a_3' },
    ])).toEqual([
      'user:write the files',
      'assistant:First I will create the config file.',
      'tool:ok',
      'assistant:Config written. Now the two sources.',
      'tool:ok',
      'assistant:All three files are written.',
    ])
  })

  it('a stopped turn\'s reply copy shows the last step\'s prose once, with or without its step id', () => {
    for (const copyStep of ['s_a_2', undefined]) {
      const rows = [
        { role: 'user', content: 'go' },
        step('Looking.', 's_a_1'),
        tool('w1', 's_a_1'),
        step('One more write.', 's_a_2'),
        tool('w2', 's_a_2'),
        { role: 'assistant', content: 'One more write.', uiOnly: true, ...(copyStep ? { stepId: copyStep } : {}) },
      ]
      expect(contents(rows).filter((line) => line === 'assistant:One more write.')).toHaveLength(1)
      expect(contents(rows)).toContain('assistant:Looking.')
    }
  })

  it('the overflow rescue\'s shortened copy of a narration is not shown beside the original', () => {
    const rows = [
      step('The full narration.', 's_a_1', { uiOnly: true }),
      step('The full… [cut]', 's_a_1'),
      tool('w1', 's_a_1'),
    ]
    expect([...paintedIndexes(rows)]).toEqual([0, 2])
  })

  it('an older page shows narration the same way', () => {
    const state = createState('s1')
    applySnapshot(state, snapshot([{ role: 'assistant', content: 'newest', id: 'n1' }]))
    applyOlderPage(state, snapshot([
      { role: 'user', content: 'go', id: 'u1' },
      step('Prose before the call.', 's_b_1', { id: 'h1' }),
      { role: 'user', content: '<turn-context>', userVisible: false, id: 'h2' },
      tool('w1', 's_b_1'),
    ]), 0)
    expect(state.items.map((item) => item.kind)).toEqual(['user', 'assistant', 'tool', 'assistant'])
    expect(state.items[1]).toMatchObject({ content: 'Prose before the call.' })
  })

  it('a stopped turn\'s reply copy on the newer side of a page boundary still shows its words once', () => {
    for (const copyStep of ['s_c_2', undefined]) {
      const state = createState('s1')
      applySnapshot(state, snapshot([
        { role: 'assistant', content: 'One more write.', uiOnly: true, id: 'r1', ...(copyStep ? { stepId: copyStep } : {}) },
        { role: 'system', content: 'Stopped at the step ceiling.', uiOnly: true, id: 'n1' },
      ]))
      applyOlderPage(state, snapshot([
        { role: 'user', content: 'go', id: 'u1' },
        step('Looking.', 's_c_1', { id: 'h1' }),
        tool('w1', 's_c_1'),
        step('One more write.', 's_c_2', { id: 'h2' }),
        tool('w2', 's_c_2'),
      ]), 0)
      const texts = state.items.map((item) => 'content' in item ? String(item.content) : '')
      expect(texts.filter((text) => text === 'One more write.')).toHaveLength(1)
      expect(texts).toContain('Looking.')
    }
  })

  it('the boundary context reaches across pages and stops at the first row that ends a run', () => {
    const copy = { role: 'assistant', content: 'Last words.', uiOnly: true }
    expect([...paintedIndexes([step('Last words.', 's_d_1'), tool('w1', 's_d_1')], [copy])]).toEqual([1])
    expect([...paintedIndexes([step('Other words.', 's_d_1'), tool('w1', 's_d_1')], [copy])]).toEqual([0, 1])
    const hidden = { role: 'user', content: '<turn-context>', userVisible: false }
    expect(leadContext([tool('w2', 's_d_2'), hidden, copy, { role: 'user', content: 'next' }])).toEqual([tool('w2', 's_d_2'), hidden, copy])
  })

  it('an older page settled against an older page still finds the copy two pages up', () => {
    const state = createState('s1')
    applySnapshot(state, snapshot([{ role: 'assistant', content: 'Final step.', uiOnly: true, id: 'r1' }]))
    applyOlderPage(state, snapshot([tool('w2', 's_e_2'), tool('w3', 's_e_2')]), 0)
    applyOlderPage(state, snapshot([{ role: 'user', content: 'go', id: 'u1' }, step('Final step.', 's_e_2', { id: 'h1' })]), 2)
    const texts = state.items.map((item) => 'content' in item ? String(item.content) : '')
    expect(texts.filter((text) => text === 'Final step.')).toHaveLength(1)
  })
})
