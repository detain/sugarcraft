import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { afterEach, describe, expect, it } from 'vitest'
import { stateName } from '../format'
import { resetWebStrings, setWebStrings } from '../i18n'
import { WEB_STRINGS_EN } from '../strings.en.generated'

/** Every state of a run or a task that the protocol can name: the `status` lists that have a running one. */
function wireStates(): string[] {
  const schema: unknown = JSON.parse(readFileSync(resolve(import.meta.dirname, '../../../../candy-code/docs/protocol/candy-code.v1.schema.json'), 'utf8'))
  const found = new Set<string>()
  const walk = (node: unknown): void => {
    if (typeof node !== 'object' || node === null) return
    const list = (node as { properties?: { status?: { enum?: string[] } } }).properties?.status?.enum ?? []
    if (list.includes('running') || list.includes('in_progress')) list.forEach((state) => found.add(state))
    Object.values(node).forEach(walk)
  }
  walk(schema)
  return [...found]
}

afterEach(() => resetWebStrings())

describe('the state of a run', () => {
  it('has a word in the language of the page for every one the protocol names', () => {
    setWebStrings(Object.fromEntries(Object.keys(WEB_STRINGS_EN).filter((key) => key.startsWith('web.state.')).map((key) => [key, `«${key}»`])))
    const states = [...wireStates(), 'complete', 'started', 'interrupted', 'finished', 'lost', 'denied', 'error', 'done', 'trusted', 'refused', 'absent']
    expect(states).toContain('timed_out')
    expect(states.filter((state) => !stateName(state).startsWith('«web.state.'))).toEqual([])
  })

  it('that this page does not know is shown as the server names it', () => {
    expect(stateName('half_open')).toBe('half open')
    expect(stateName('constructor')).toBe('constructor')
  })
})
