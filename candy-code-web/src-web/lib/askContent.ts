import type { PendingAsk } from '../protocol/generated'
import { visibleParts } from './visibleText'

/** One argument of the call a question is about, as the card lists it. */
export interface AskArgument {
  name: string
  text: string
  /** Read as text rather than run: a question, a description. */
  prose: boolean
}

/** The argument that says what the call does goes first; the rest keep their order. */
const LEADS = ['command', 'question', 'file_path', 'path', 'pattern', 'url', 'query', 'task', 'prompt']
const PROSE = new Set(['question', 'description', 'summary', 'task', 'prompt', 'content', 'old_string', 'new_string'])

function asText(value: unknown): string {
  return typeof value === 'string' ? value : (JSON.stringify(value, null, 2) ?? String(value))
}

/** Every argument of the call. None is left out: a card that lists some of them asks for a consent to others. */
export function askArguments(args: Record<string, unknown>): AskArgument[] {
  const names = Object.keys(args)
  const lead = LEADS.find((name) => typeof args[name] === 'string' && args[name] !== '')
  const order = lead === undefined ? names : [lead, ...names.filter((name) => name !== lead)]
  return order.map((name) => ({ name, text: asText(args[name]), prose: PROSE.has(name) }))
}

/** Whether anything the card shows of $ask had to be written out, so that it can say what that means. */
export function hasSpelled(ask: PendingAsk): boolean {
  const scope = ask.policyScope
  const exact = [ask.tool, ask.origin?.agentName ?? '', ...(scope ? [...scope.files, ...scope.dirs] : []), ...Object.values(ask.alwaysScope ?? {}).map(String)]
  const prose = [ask.reason ?? '', ask.alwaysAsks ?? '', ask.diff ?? '', ...(ask.choices ?? [])]
  for (const { name, text, prose: isProse } of askArguments(ask.arguments)) {
    exact.push(name)
    ;(isProse ? prose : exact).push(text)
  }
  return exact.some((text) => visibleParts(text, 'exact').some((part) => part.spelled)) || prose.some((text) => visibleParts(text, 'prose').some((part) => part.spelled))
}

/**
 * What a card is keyed by. A background run that asks again keeps the
 * question's id with a new `askToken`: that is a new card, so that a click
 * or a first press meant for the earlier asking does not answer this one.
 */
export function askKey(ask: PendingAsk): string {
  return `${ask.askId}:${ask.askToken ?? ''}`
}
