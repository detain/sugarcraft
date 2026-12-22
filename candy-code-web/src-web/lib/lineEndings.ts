/**
 * A textarea holds `\n` whatever it was given, so text shown in one has to be
 * compared, and saved, with that in mind: an edit of one word would otherwise
 * rewrite every line of a file that ends its lines in `\r\n`.
 */

/** $text as a textarea gives it back. */
export function inTextarea(text: string): string {
  return text.replace(/\r\n?/g, '\n')
}

/** $edited with the line endings $original uses, or uses most. */
export function withEndingsOf(original: string, edited: string): string {
  const crlf = original.split('\r\n').length - 1
  const cr = original.split('\r').length - 1 - crlf
  const lf = original.split('\n').length - 1 - crlf
  const most = Math.max(crlf, cr, lf)
  if (most === lf) return edited
  return edited.replace(/\n/g, most === crlf ? '\r\n' : '\r')
}
