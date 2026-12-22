import { t } from '../../lib/i18n'
import type { RunProgress } from '../../stores/agents/workflowSteps'

/** Where a run stands, in words: its stage, how far that is, and what the stage's agents do. */
export function progressText(now: RunProgress | null): string {
  if (now === null) return ''
  return [
    t('web.panels.wf_stage', { stage: now.stage, n: now.index, total: now.total }),
    ...(now.optionalFailed > 0 ? [t('web.panels.wf_optional_failed', { n: now.optionalFailed })] : []),
    ...(now.running > 0 ? [t('web.panels.wf_steps_running', { n: now.running })] : []),
    ...(now.done > 0 ? [t('web.panels.wf_steps_done', { n: now.done })] : []),
    ...(now.failed > 0 ? [t('web.panels.wf_steps_failed', { n: now.failed })] : []),
  ].join(' · ')
}
