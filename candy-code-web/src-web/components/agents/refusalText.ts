import { t } from '../../lib/i18n'
import type { MessageRefusal } from '../../protocol/generated'

const REASONS: Record<MessageRefusal, () => string> = {
  workflow: () => t('web.agents.refused_workflow'),
  command: () => t('web.agents.refused_command'),
  starting: () => t('web.agents.refused_starting'),
  finished: () => t('web.agents.refused_finished'),
  session_over: () => t('web.agents.refused_session_over'),
  fork_over: () => t('web.agents.refused_fork_over'),
  no_mailbox: () => t('web.agents.refused_no_mailbox'),
}

/** Why nobody would read a message, in words. */
export function refusalText(refusal: MessageRefusal): string {
  return REASONS[refusal]()
}
