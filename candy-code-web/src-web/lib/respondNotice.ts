import { ProtocolError } from '../protocol/jsonrpc'
import { t } from './i18n'
import { visibleLine } from './visibleText'

/**
 * The persistence verdict of a permission answer (M-22: CW-COVER-B F1).
 *
 * `permission.respond` resolves with `saved`: the server's sentence naming
 * where the always-allow pattern was written — or why it was not. The
 * answer surfaces used to await-discard it, so a failed config write
 * looked exactly like a stored grant: the card vanished and nothing said
 * the rules never landed. The trust twin in ContextPanel has always
 * rendered its write outcome; this is the same truth on the approval
 * path, carried by the three surfaces (drawer, tile, view) through one
 * shared helper so no surface can drift back to silence.
 *
 * The sentence arrives already translated by the server (chat.permission.
 * persisted / chat.permission.not_persisted, naming the config path or
 * the write error). It is server-produced text, not chrome strings: it
 * rides the wire verbatim and is rendered verbatim, exactly like the raw
 * `failure.message` ContextPanel displays — nothing here parses it,
 * because the two shapes share one string type and only the server knows
 * which one it sent.
 */

/**
 * The notice a surface should paint after an answer attempt: the server's
 * verdict verbatim, or else what the session allows from now on because of
 * the answer, which need not be what was asked for. Null when neither is
 * there: nothing is remembered after an `once` or a refusal.
 */
export function respondNotice(result: { saved?: string | null; granted?: string | null } | undefined | null): string | null {
  const saved = result?.saved
  if (typeof saved === 'string' && saved !== '') return saved
  const granted = result?.granted
  return typeof granted === 'string' && granted !== '' ? t('web.approvals.granted', { scope: visibleLine(granted) }) : null
}

/**
 * What to say when somebody else's answer came first, or the question is
 * gone: two windows and a terminal may answer one question, one answer counts,
 * and whoever pressed "Allow" has to learn that the call was refused. Null for
 * any other failure, after which the question is still open.
 */
export function answeredElsewhere(failure: unknown): string | null {
  if (!(failure instanceof ProtocolError)) return null
  if (failure.kind === 'ask_not_found') return t('web.approvals.answered_gone')
  if (failure.kind !== 'already_resolved') return null
  const resolved = failure.data['resolved'] as { reply?: unknown; cancelled?: unknown } | undefined
  if (resolved?.cancelled === true) return t('web.approvals.answered_gone')
  switch (resolved?.reply) {
    case 'once':
      return t('web.approvals.answered_once')
    case 'always':
      return t('web.approvals.answered_always')
    case 'reject':
      return t('web.approvals.answered_reject')
    default:
      return t('web.approvals.answered_gone')
  }
}
