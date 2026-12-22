import { t } from '../lib/i18n'
import type { MethodName } from './generated'
import { ProtocolError } from './jsonrpc'

/** Where a change that may or may not have been made shows; the longest matching prefix counts, and otherwise it is the conversation. */
const SHOWN_IN: Record<string, string> = {
  'agents.': 'web.chrome.panels.name_agents',
  'bg.': 'web.chrome.panels.name_background',
  'context.': 'web.chrome.panels.name_context',
  'generate.': 'web.chrome.panels.name_generate',
  'memory.': 'web.chrome.panels.name_memory',
  'permission.forget': 'web.chrome.panels.name_rules',
  'push.': 'web.settings.title',
  'schedules.': 'web.panels.bg_schedules',
  'server.': 'web.settings.title',
  'session.': 'web.chrome.sidebar.heading',
  'session.cancel': 'web.rewind.scope_chat',
  'session.dequeue': 'web.rewind.scope_chat',
  'session.send': 'web.rewind.scope_chat',
  'session.setMode': 'web.rewind.scope_chat',
  'settings.': 'web.settings.title',
  'shells.': 'web.panels.proc_title',
  'token.': 'web.settings.title',
  'workflow.': 'web.chrome.panels.name_workflows',
  'workspace.': 'web.chrome.sidebar.heading',
}

export function shownIn(method: MethodName): string {
  const prefix = Object.keys(SHOWN_IN).filter((candidate) => method.startsWith(candidate)).sort((a, b) => b.length - a.length)[0]
  return t(prefix === undefined ? 'web.rewind.scope_chat' : SHOWN_IN[prefix] ?? 'web.rewind.scope_chat')
}

/**
 * Raised locally for a change that was sent and never answered, by a server
 * that would not recognize it if it were sent again: another process now, or
 * one asked too late. Whether it was made is not known, so nobody repeats it
 * unasked, and the text says where to look.
 */
export function outcomeUnknown(method: MethodName): ProtocolError {
  return new ProtocolError(0, t('web.chrome.connection.unknown', { where: shownIn(method) }), 'outcome_unknown', { method })
}

/**
 * Whether $failure leaves open if the request was carried out: no answer came,
 * or the process that had it went away or did not answer the gateway in time.
 */
export function leavesOpen(failure: unknown): failure is ProtocolError {
  return failure instanceof ProtocolError && ['outcome_unknown', 'workspace_failed', 'host_timeout'].includes(failure.kind)
}
