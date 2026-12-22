import { t } from './i18n'

/** Lines and characters shown of a long text at first: the TUI's prompt shows as many rows of a command. */
export const CUT_LINES = 12
export const CUT_TAIL_LINES = 3
export const CUT_CHARS = 1200
const CUT_TAIL_CHARS = 300

export interface CutText {
  head: string
  /** What stands between, not shown; empty when the text is short enough. */
  hidden: string
  tail: string
}

/** The size of $text in words: what is not shown is always named with it. */
export function sizeOf(text: string): string {
  const lines = text === '' ? 0 : text.split('\n').length - (text.endsWith('\n') ? 1 : 0)
  return t('web.approvals.size', { lines, chars: [...text].length })
}

/**
 * A long text without its middle. The end stays, because that is where the
 * part of a command stands that was meant to be missed.
 */
export function cut(text: string): CutText {
  const whole = { head: text, hidden: '', tail: '' }
  const starts = lineStarts(text)
  if (starts.length <= CUT_LINES && text.length <= CUT_CHARS) return whole

  const headLines = CUT_LINES - CUT_TAIL_LINES
  let from = starts.length > CUT_LINES ? (starts[headLines] as number) : text.length
  let to = starts.length > CUT_LINES ? (starts[starts.length - CUT_TAIL_LINES] as number) : 0
  from = Math.min(from, CUT_CHARS - CUT_TAIL_CHARS)
  to = Math.max(to, text.length - CUT_TAIL_CHARS)
  if (splitsPair(text, from)) from--
  if (splitsPair(text, to)) to--
  if (to <= from) return whole
  return { head: text.slice(0, from), hidden: text.slice(from, to), tail: text.slice(to) }
}

function lineStarts(text: string): number[] {
  const starts = [0]
  for (let at = text.indexOf('\n'); at !== -1 && at + 1 < text.length; at = text.indexOf('\n', at + 1)) starts.push(at + 1)
  return starts
}

/** Whether $at stands between the two halves of one character. */
function splitsPair(text: string, at: number): boolean {
  const code = text.charCodeAt(at)
  return code >= 0xdc00 && code <= 0xdfff
}
