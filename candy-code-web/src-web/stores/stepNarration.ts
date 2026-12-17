/**
 * The web twin of candy-code's `StepNarration` (src/Tui/Transcript): which
 * saved rows the person reads, so a snapshot shows the conversation the
 * terminal paints.
 *
 * An engine turn settles each tool-calling step as a hidden row
 * (`userVisible: false`), the model's record of the step. That row also holds
 * the prose the model wrote before the step's calls, which the person watched
 * stream. Skipping every hidden row dropped those sentences from the
 * transcript; a step's narration is shown instead, prose only (its thought is
 * already on the step's first tool row).
 *
 * Two rows can hold the same words, and only one is shown: a turn the spend
 * cap or the step ceiling stopped ends with a UI-only copy of its last step's
 * prose as the reply (the narration gives way to it), and the context
 * overflow rescue keeps a shortened copy of a narration after the original
 * (the first one is shown).
 */

type Row = Record<string, unknown>

/** The step id of a running turn's live narration row (never an engine step id, `s_<turn>_<n>`). */
export const LIVE_STEP_ID = 'live'

function stepIdOf(row: Row): string | undefined {
  return typeof row.stepId === 'string' && row.stepId !== '' ? row.stepId : undefined
}

function hasResults(row: Row): boolean {
  return Array.isArray(row.toolResults) && row.toolResults.length > 0
}

function pending(row: Row): boolean {
  return typeof row.pendingToolCallId === 'string'
}

function text(row: Row): string {
  return typeof row.content === 'string' ? row.content.trim() : ''
}

/** A settled step's narration: the hidden record of a tool-calling step, carrying prose. */
export function isSettledNarration(row: Row): boolean {
  const step = stepIdOf(row)
  return row.role === 'assistant'
    && row.userVisible === false
    && step !== undefined
    && step !== LIVE_STEP_ID
    && !hasResults(row)
    && !pending(row)
    && row.error !== true
    && text(row) !== ''
}

/** Whether the person reads this row on its own terms: a shown row or a settled narration. */
export function isPainted(row: Row): boolean {
  return row.userVisible !== false || isSettledNarration(row)
}

/** A row an activity run can hold (a tool row, a running call, a thought-only turn): it never ends the look-ahead. */
function isActivity(row: Row): boolean {
  if (hasResults(row) || pending(row)) return true
  return row.role === 'assistant'
    && row.error !== true
    && row.uiOnly !== true
    && text(row) === ''
    && typeof row.reasoning === 'string'
    && row.reasoning.trim() !== ''
}

function echoes(row: Row, narration: Row): boolean {
  const step = stepIdOf(row)
  return row.role === 'assistant'
    && row.uiOnly === true
    && row.userVisible !== false
    && row.error !== true
    && !hasResults(row)
    && !pending(row)
    && (step === undefined || step === stepIdOf(narration))
    && text(row) === text(narration)
}

/**
 * The indexes of `rows` the person reads, in order (see the module docblock).
 * `following` is what the client already holds after `rows` (an older page's
 * newer neighbor, see `leadContext`): it is read only to settle whether the
 * last narration of `rows` is repeated by a reply copy on the other side of
 * the page boundary, and none of its indexes is returned.
 */
export function paintedIndexes(rows: readonly Row[], following: readonly Row[] = []): Set<number> {
  const out = new Set<number>()
  const narrated = new Set<string>()
  let open: number | null = null
  const all = following.length === 0 ? rows : [...rows, ...following]
  all.forEach((row, index) => {
    if (!isPainted(row)) return
    const narration = isSettledNarration(row)
    const step = stepIdOf(row)
    if (narration && step !== undefined && narrated.has(step)) return
    if (open !== null && !isActivity(row)) {
      if (echoes(row, all[open] as Row)) out.delete(open)
      open = null
    }
    if (narration && step !== undefined) {
      narrated.add(step)
      open = index
    }
    out.add(index)
  })
  if (all !== rows) for (let i = rows.length; i < all.length; i++) out.delete(i)
  return out
}

/**
 * The leading rows of `rows` an older page's last narration can be settled
 * against: everything up to and including the first row the person reads
 * that no activity run holds (the row a narration's echo check stops at).
 */
export function leadContext(rows: readonly Row[]): Row[] {
  const lead: Row[] = []
  for (const row of rows) {
    lead.push(row)
    if (isPainted(row) && !isActivity(row)) break
  }
  return lead
}
