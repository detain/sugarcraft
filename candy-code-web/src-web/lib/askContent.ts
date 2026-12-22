import type { PendingAsk } from '../protocol/generated'
import { visibleParts, type TextKind } from './visibleText'

/** One argument of the call a question is about, as the card lists it. */
export interface AskArgument {
  name: string
  text: string
  /** How it is read: a question or a description as `prose`, what a file will hold as `code`, the rest `exact`. */
  kind: TextKind
}

/** The argument that says what the call does goes first; the rest keep their order. */
const LEADS = ['command', 'question', 'file_path', 'path', 'pattern', 'url', 'query', 'task', 'prompt']
const PROSE = new Set(['question', 'description', 'summary', 'task', 'prompt'])
const CODE = new Set(['content', 'old_string', 'new_string', 'edits', 'patch', 'new_source'])

function asText(value: unknown): string {
  return typeof value === 'string' ? value : (JSON.stringify(value, null, 2) ?? String(value))
}

/** Every argument of the call. None is left out: a card that lists some of them asks for a consent to others. */
export function askArguments(args: Record<string, unknown>): AskArgument[] {
  const names = Object.keys(args)
  const lead = LEADS.find((name) => typeof args[name] === 'string' && args[name] !== '')
  const order = lead === undefined ? names : [lead, ...names.filter((name) => name !== lead)]
  return order.map((name) => ({ name, text: asText(args[name]), kind: PROSE.has(name) ? 'prose' : CODE.has(name) ? 'code' : 'exact' }))
}

/** Whether anything the card shows of $ask had to be written out, so that it can say what that means. */
export function hasSpelled(ask: PendingAsk): boolean {
  const scope = ask.policyScope
  const exact = [ask.tool, ask.origin?.agentName ?? '', ...(scope ? [...scope.files, ...scope.dirs] : []), ...Object.values(ask.alwaysScope ?? {}).map(String)]
  const prose = [ask.reason ?? '', ask.alwaysAsks ?? '', ...(ask.choices ?? [])]
  const spells = (kind: TextKind) => (text: string) => visibleParts(text, kind).some((part) => part.spelled)
  return exact.some(spells('exact')) || prose.some(spells('prose')) || spells('code')(ask.diff ?? '')
    || askArguments(ask.arguments).some(({ name, text, kind }) => spells('exact')(name) || spells(kind)(text))
}

/**
 * What a card is keyed by. A background run that asks again keeps the
 * question's id with a new `askToken`: that is a new card, so that a click
 * or a first press meant for the earlier asking does not answer this one.
 */
export function askKey(ask: PendingAsk): string {
  return `${ask.askId}:${ask.askToken ?? ''}`
}
