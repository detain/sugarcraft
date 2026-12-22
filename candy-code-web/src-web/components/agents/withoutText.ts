import { t } from '../../lib/i18n'

/** `1 optional stage failed`: what a run went on without, in words; empty when nothing did. */
export function withoutText(optionalFailed: number | undefined): string {
  if (!optionalFailed) return ''
  return optionalFailed === 1 ? t('web.agents.without_one', { n: 1 }) : t('web.agents.without_other', { n: optionalFailed })
}
