import { SPELLED } from '../protocol/generated'
import { lookAlikes, type TextKind } from './lookAlikes'

/**
 * Text as a permission card shows it: what is on the screen is what will run.
 *
 * A browser draws nothing for a zero-width space, turns the rest of a line
 * around after a right-to-left override and shows `ѕudo` as `sudo`. So a
 * character that is not seen, or is taken for another, is written out — `^[`,
 * `<U+202E>` — by the rule of the terminal's own prompt: the characters it
 * spells come with the protocol (`SPELLED`), and `SPELLED_SAMPLES` hold this
 * file to it. Nothing is ever left out.
 *
 * Characters that are taken for others are spelled too (`lib/lookAlikes.ts`),
 * by the terminal's rule as well:
 * in a command, a path or a name (`exact`) wherever one stands, in prose only
 * where a word mixes scripts, in the text of a file (`code`) in between.
 */
export type { TextKind }

export interface TextPart {
  text: string
  /** Written out in place of the character itself. */
  spelled: boolean
}

const PLAIN = /^[\x20-\x7E\n\t]*$/
const EMOJI = new RegExp(`${SPELLED.emoji}$`, 'u')

function isUnseen(code: number): boolean {
  if (code >= 0xd800 && code <= 0xdfff) return true
  let low = 0
  let high = SPELLED.ranges.length - 1
  while (low <= high) {
    const middle = (low + high) >> 1
    const [first, last] = SPELLED.ranges[middle] as readonly [number, number]
    if (code < first) high = middle - 1
    else if (code > last) low = middle + 1
    else return true
  }
  return false
}

/** How a character is written out: a control as `^X`, any other as `<U+XXXX>`. */
export function spelling(character: string): string {
  const code = character.codePointAt(0) as number
  if (code < 0x20) return `^${String.fromCharCode(code + 0x40)}`
  if (code === 0x7f) return '^?'
  return `<U+${code.toString(16).toUpperCase().padStart(4, '0')}>`
}

/** Whether a variation selector at $index belongs to the emoji or the keycap it stands in. */
function belongs(text: string, index: number): boolean {
  const before = text.slice(Math.max(0, index - 2), index)
  if (EMOJI.test(before)) return true
  return /[#*0-9]$/.test(before) && text.charCodeAt(index + 1) === 0x20e3
}

/**
 * $text in parts, each as it is or written out. Put together they are the
 * whole of it, or of what stands from $start to $end: a piece is judged with
 * what is around it, since a mark counts by the letter it is put on.
 */
export function visibleParts(text: string, kind: TextKind, start = 0, end = text.length): TextPart[] {
  if (start >= end) return []
  if (PLAIN.test(text)) return [{ text: text.slice(start, end), spelled: false }]
  const taken = lookAlikes(text, kind)
  const parts: TextPart[] = []
  let from = start
  for (let index = start; index < end; ) {
    const code = text.codePointAt(index) as number
    const width = code > 0xffff ? 2 : 1
    const selects = (code === 0xfe0e || code === 0xfe0f) && !taken.has(index - 1) && belongs(text, index)
    const hidden = isUnseen(code) && !selects
    if (hidden || taken.has(index)) {
      if (index > from) parts.push({ text: text.slice(from, index), spelled: false })
      parts.push({ text: spelling(text.slice(index, index + width)), spelled: true })
      from = index + width
    }
    index += width
  }
  if (from < end) parts.push({ text: text.slice(from, end), spelled: false })
  return parts
}

export function visibleText(text: string, kind: TextKind): string {
  return visibleParts(text, kind).map((part) => part.text).join('')
}

/** One line for a label: line breaks and tabs are written out as well. */
export function visibleLine(text: string): string {
  return visibleText(text, 'exact').replace(/[\n\t]/g, spelling)
}
