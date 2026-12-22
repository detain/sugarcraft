/**
 * A textarea holds `\n` whatever it was given, so text shown in one has to be
 * compared, and saved, with that in mind: an edit of one word would otherwise
 * rewrite every line of a file that ends its lines in `\r\n`.
 */

/** $text as a textarea gives it back. */
export function inTextarea(text: string): string {
  return text.replace(/\r\n?/g, '\n')
}

/**
 * $edited with the line endings of $original: a line that was not touched keeps
 * its own, also in a file that mixes them. A line that is new takes the ending
 * the file uses most, or its first one when two are used equally often.
 */
export function withEndingsOf(original: string, edited: string): string {
  const endings = original.match(/\r\n|\r|\n/g) ?? []
  if (!endings.some((ending) => ending !== '\n')) return edited
  const before = original.split(/\r\n|\r|\n/)
  const after = edited.split('\n')
  const shorter = Math.min(before.length, after.length)
  let head = 0
  while (head < shorter && before[head] === after[head]) head++
  let tail = 0
  while (tail < shorter - head && before[before.length - 1 - tail] === after[after.length - 1 - tail]) tail++

  const shift = before.length - after.length
  const usual = mostUsed(endings)
  return after
    .map((line, i) => {
      if (i === after.length - 1) return line
      // Lines edited where they stand are still the same lines.
      const kept = shift === 0 || i < head ? i : i >= after.length - tail ? i + shift : -1
      return line + (endings[kept] ?? usual)
    })
    .join('')
}

function mostUsed(endings: string[]): string {
  const count = (ending: string) => endings.filter((one) => one === ending).length
  // Sorting keeps the order of equals, so the first one used wins a tie.
  return [...new Set(endings)].sort((a, b) => count(b) - count(a))[0] ?? '\n'
}
