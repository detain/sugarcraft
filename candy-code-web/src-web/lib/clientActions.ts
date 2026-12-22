import { onScopeDispose } from 'vue'
import type { MethodResult } from '../protocol/generated'
import { t } from './i18n'

/**
 * What this page does itself for a command, because the answer is a control
 * and not a row of the transcript. Which command means which action is the
 * server's to say (`command.list`); the page only knows how to do each one.
 */
export type ClientAction = NonNullable<MethodResult<'command.list'>['items'][number]['action']>

export interface ClientActionCall {
  /** What followed the command's name, trimmed; empty for the bare command. */
  args: string
  sessionId: string
}

/** Does it; a string answered is a sentence for the reader, and a refusal is thrown. */
export type ClientActionHandler = (call: ClientActionCall) => string | void | Promise<string | void>

const handlers = new Map<ClientAction, ClientActionHandler>()

/** Offer $action for as long as the calling component lives. */
export function provideClientAction(action: ClientAction, handler: ClientActionHandler): void {
  handlers.set(action, handler)
  onScopeDispose(() => {
    // The page that replaces this one may have offered its own already.
    if (handlers.get(action) === handler) handlers.delete(action)
  })
}

/** Whether something on the page can do $action now. */
export function canRunClientAction(action: ClientAction): boolean {
  return handlers.has(action)
}

export async function runClientAction(action: ClientAction, call: ClientActionCall): Promise<string | null> {
  const handler = handlers.get(action)
  if (handler === undefined) throw new Error(t('web.actions.not_here'))
  return (await handler(call)) ?? null
}
