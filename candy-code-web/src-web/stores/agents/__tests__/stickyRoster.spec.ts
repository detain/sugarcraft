import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { keepStarted } from '../tree'

/**
 * ccweb-parity-010 (STEP-10): the server keeps a delegated run's identity
 * fields sticky across beats — `SessionFeed::SUBAGENT_STICKY_FIELDS`,
 * `candy-code/src/Protocol/SessionFeed.php:116` — and the web twin is the
 * field list inside `keepStarted` (`../tree.ts`). Two hand-copied lists
 * drift the day either side adds a field, so this guard pins them: the
 * server roster is copied verbatim below (no codegen exists for PHP consts
 * — re-read the cited line when either side changes), the client list is
 * read from the tree.ts source (same discipline as chromeTokens.spec.ts),
 * and the comparison is ordered, so a reorder or remove-one on either list
 * reddens the pin.
 *
 * Dated equality: 2026-12-20, both lists re-read at the monorepo tip.
 *
 * The one disclosed difference is `name`: the server merge keeps it sticky,
 * the web twin does not need to — `SubAgentActivity::toArray()` carries a
 * non-empty `name` on every beat and `normalizeRun` defaults it to the run
 * id, so an empty name never reaches the client-side merge. The pin asserts
 * equality of the remaining fields, in order.
 */

const HERE = process.cwd() // npm test runs from the package root

/** Verbatim copy of `SessionFeed::SUBAGENT_STICKY_FIELDS` (SessionFeed.php:116, 2026-12-20). */
const SERVER_STICKY_ROSTER = ['task', 'description', 'name', 'parentCallId', 'model']

/** The sticky list as written inside `keepStarted`, read from the source. */
function clientStickyRoster(): string[] {
  const src = readFileSync(join(HERE, 'src-web/stores/agents/tree.ts'), 'utf8')
  const leg = src.slice(src.indexOf('export function keepStarted'))
  const hit = leg.match(/for \(const field of \[([^\]]*)\]\)/)
  if (hit?.[1] === undefined) {
    throw new Error('keepStarted sticky list not found in tree.ts — renamed? the pin must go red, not vacuous')
  }
  return [...hit[1].matchAll(/'([^']*)'/g)].map((field) => field[1] as string)
}

describe('sticky-field roster pin (ccweb-parity-010)', () => {
  it('equals the server roster, modulo the defaulted name field', () => {
    expect(clientStickyRoster()).toEqual(SERVER_STICKY_ROSTER.filter((field) => field !== 'name'))
  })

  it('really keeps every pinned field across a raw beat that leaves it empty', () => {
    for (const field of clientStickyRoster()) {
      const previous: Record<string, unknown> = { id: 'a1', [field]: 'from-start', tail: 'x' }
      const next: Record<string, unknown> = { id: 'a1', [field]: '', tail: 'y' }
      expect((keepStarted(previous, next) as Record<string, unknown>)[field]).toBe('from-start')
    }
  })
})
