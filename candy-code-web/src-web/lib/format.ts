/** Small display helpers shared by the cards and the status bar. */

import type { SessionSummary, Usage } from '../protocol/generated'
import { t, type WebStringKey } from './i18n'

/** The one argument that says what a tool call does, for its card header. */
export function keyArgument(args: Record<string, unknown>): string {
  for (const name of ['command', 'file_path', 'path', 'pattern', 'url', 'query', 'description', 'task', 'prompt']) {
    const value = args[name]
    if (typeof value === 'string' && value.trim() !== '') return oneLine(value, 120)
  }
  for (const value of Object.values(args)) {
    if (typeof value === 'string' && value.trim() !== '') return oneLine(value, 120)
  }
  return ''
}

export function oneLine(text: string, max: number): string {
  const flat = text.replace(/\s+/g, ' ').trim()
  return flat.length > max ? `${flat.slice(0, max - 1)}…` : flat
}

/**
 * How a session is named wherever chrome points at it — a tab, a tile, a
 * notification. Display shaping beside `oneLine`, its collaborator (n50):
 * the approvals notifier was only ever the label's other caller.
 */
export function sessionLabel(summary: SessionSummary | undefined, sessionId: string): string {
  if (summary?.name) return summary.name
  if (summary?.preview) return oneLine(summary.preview, 48)
  return sessionId
}

/** What a session is doing, in words; nothing for a closed one. */
export function sessionStatus(status: SessionSummary['status']): string {
  switch (status) {
    case 'busy':
      return t('web.chrome.status.working')
    case 'waiting_permission':
      return t('web.chrome.status.waiting')
    case 'idle':
      return t('web.chrome.status.idle')
    case 'closed':
      return ''
  }
}

const STATES: Readonly<Record<string, WebStringKey>> = {
  absent: 'web.state.absent',
  cancelled: 'web.state.cancelled',
  completed: 'web.state.completed',
  denied: 'web.state.denied',
  done: 'web.state.done',
  draft: 'web.state.draft',
  empty: 'web.state.empty',
  error: 'web.state.error',
  failed: 'web.state.failed',
  finished: 'web.state.finished',
  in_progress: 'web.state.in_progress',
  interrupted: 'web.state.interrupted',
  lost: 'web.state.lost',
  orphaned: 'web.state.orphaned',
  paused: 'web.state.paused',
  pending: 'web.state.pending',
  queued: 'web.state.queued',
  refused: 'web.state.refused',
  resuming: 'web.state.resuming',
  running: 'web.state.running',
  skipped: 'web.state.skipped',
  stalled: 'web.state.stalled',
  stopped: 'web.state.stopped',
  streaming: 'web.state.streaming',
  timed_out: 'web.state.timed_out',
  trusted: 'web.state.trusted',
  unknown: 'web.state.unknown',
  // How a sub-agent and a workflow's stage put the same.
  complete: 'web.state.completed',
  started: 'web.state.running',
}

/** The state of a run, a task or a call, in words; one this page does not know yet as the server names it. */
export function stateName(state: string): string {
  const key = Object.hasOwn(STATES, state) ? STATES[state] : undefined
  return key === undefined ? state.replaceAll('_', ' ') : t(key)
}

export function duration(ms: number | undefined): string {
  if (ms === undefined) return ''
  if (ms < 1000) return `${ms} ms`
  if (ms < 60_000) return `${(ms / 1000).toFixed(1)} s`
  return `${Math.floor(ms / 60_000)} m ${Math.round((ms % 60_000) / 1000)} s`
}

export function money(usd: number | null | undefined): string {
  if (usd === null || usd === undefined) return '$0.00'
  return usd < 0.01 && usd > 0 ? `$${usd.toFixed(4)}` : `$${usd.toFixed(2)}`
}

/**
 * Spend with the TUI's unpriced convention (UsageCommand::amount's `≥$`
 * lower-bound): a model with no price on file bills 0.0 as a bound, not as
 * free, and a chrome that renders that as an exact dollar figure lies.
 */
export function spendLabel(usd: number | null | undefined, unpriced: boolean): string {
  return unpriced ? `≥${money(usd)}` : money(usd)
}

/**
 * The share of a prompt the provider read from its cache, as the TUI's status
 * line has it: `read / prompt`, where prompt is all three buckets, or `read +
 * input` when the provider reports no cache writes at all. A bucket nobody
 * reported is not a zero, so there is no share then.
 */
export function cacheShare(usage: Usage | null | undefined): number | null {
  const read = usage?.cacheReadTokens ?? null
  const input = usage?.inputTokens ?? null
  if (read === null || input === null) return null
  const prompt = read + input + (usage?.cacheCreationTokens ?? 0)
  return prompt <= 0 ? null : Math.round((read / prompt) * 100)
}

export function tokens(count: number | null | undefined): string {
  if (count === null || count === undefined) return '—'
  return count >= 1000 ? `${(count / 1000).toFixed(count >= 10_000 ? 0 : 1)}k` : String(count)
}

/** "2h ago" for a server timestamp (`YYYY-MM-DD HH:MM:SS`, UTC) or an ISO string. */
export function ago(stamp: string | null | undefined, now: number = Date.now()): string {
  if (!stamp) return ''
  const parsed = Date.parse(/Z$|[+-]\d\d:?\d\d$/.test(stamp) ? stamp : `${stamp.replace(' ', 'T')}Z`)
  if (Number.isNaN(parsed)) return ''
  const seconds = Math.max(0, Math.round((now - parsed) / 1000))
  if (seconds < 60) return 'just now'
  if (seconds < 3600) return `${Math.floor(seconds / 60)}m ago`
  if (seconds < 86_400) return `${Math.floor(seconds / 3600)}h ago`
  return `${Math.floor(seconds / 86_400)}d ago`
}
