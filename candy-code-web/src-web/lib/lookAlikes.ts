/**
 * The characters of a text that a reader takes for others: `ѕudo` with a
 * Cyrillic first letter, `rm –rf` with a dash that is no option, a full-width
 * semicolon, a space that does not separate words.
 *
 * Not every foreign letter: a file name in Russian or a comment in Greek is
 * read as what it is. In prose a letter counts only inside a word that mixes
 * it with ASCII letters. In a command, a path or a name (`exact`) a word made
 * of look-alikes alone counts too, and so do the punctuation and spaces.
 */

/** Letters drawn like ASCII ones. Not the whole Unicode list: what common fonts draw the same. */
const LETTERS = new Set(
  // Cyrillic
  'аеорсухѕіјԁԛԝһӏѵкАВЕКМНОРСТУХЅІЈԌԚԜҮ' +
  // Greek
  'οναρικυχγωηΑΒΕΖΗΙΚΜΝΟΡΤΥΧϲϳϹϺ' +
  // Armenian
  'օոսցհզԼՕՍՏ',
)
/** Scripts whose capitals are drawn like Latin ones nearly throughout. */
const LIKE_LATIN = /[\p{Script=Cherokee}\p{Script=Lisu}\p{Script=Coptic}\p{Script=Deseret}\p{Script=Osage}\p{Script=Old_Italic}]/u
/** Latin letters of their own that are drawn like ASCII ones: ı, ɑ, ɡ, small capitals. */
const LATIN = /[\u0131\u0237\u0250-\u02AF\u1D00-\u1D2B\uA730\uA731\uA78C]/

const WORD = /[\p{L}\p{M}\p{N}_]+/gu
const ASCII_LETTER = /[A-Za-z]/

/** Punctuation taken for an ASCII one, apart from the dashes and quotes that have rules of their own. */
const PUNCTUATION = new Set(
  '‐‑‒−⁃﹣' + // hyphen
  '⁄∕⧸╱' + // slash
  '∖⧵⧹﹨' + // backslash
  '∣│ǀǁ❘￨' + // pipe
  '‘‛′‵ʹʼˈˊˋ´ꞌ＇' + // single quote
  '“”„‟″‶ʺ' + // double quote
  '∗⁎٭⋆' + // star
  '˜∼' + // tilde
  '‚' + // comma
  '։׃∶ː˸꞉' + // colon
  '․‧' + // dot
  'ǃⵑ' + // exclamation mark
  '‹›⟨⟩˂˃' + // angle brackets
  '❨❩❲❳❴❵',
)

/** Whether an ASCII character, or a run of them, is what $character stands for. */
function isAsciiInDisguise(character: string): boolean {
  if (/[\p{So}…‼⁉]/u.test(character)) return false
  const plain = character.normalize('NFKC')
  return plain !== character && /^[\x20-\x7E]+$/.test(plain)
}

/** The indexes in $text of the characters to write out. */
export function lookAlikes(text: string, kind: 'exact' | 'prose'): Set<number> {
  const found = new Set<number>()
  for (const word of text.matchAll(WORD)) {
    letters(word[0], word.index, kind, found)
  }
  if (kind === 'prose') return found

  let index = 0
  let before = ''
  for (const character of text) {
    if (character > '\x7E' && !found.has(index)) {
      const after = text.slice(index + character.length, index + character.length + 1)
      if (misleads(character, before, after)) found.add(index)
    }
    index += character.length
    before = character
  }
  return found
}

function letters(word: string, at: number, kind: 'exact' | 'prose', found: Set<number>): void {
  const mixed = ASCII_LETTER.test(word)
  const hits: number[] = []
  let others = false
  let index = at
  for (const character of word) {
    if (LETTERS.has(character) || LIKE_LATIN.test(character) || (kind === 'exact' && LATIN.test(character))) hits.push(index)
    else if (/\p{L}/u.test(character)) others = true
    index += character.length
  }
  if (mixed || (kind === 'exact' && !others)) for (const hit of hits) found.add(hit)
}

function misleads(character: string, before: string, after: string): boolean {
  if (PUNCTUATION.has(character)) return true
  if (/\p{Zs}/u.test(character)) return true
  // An accent put on an ASCII character: `rm̲` is not `rm`.
  // A variation selector and the keycap frame have their own rule.
  if (/[\uFE0E\uFE0F\u20E3]/.test(character)) return false
  if (/\p{M}/u.test(character)) return before > ' ' && before <= '\x7E'
  // A dash between words is punctuation; anywhere else it is read as `-`.
  if (character === '–' || character === '—' || character === '―') {
    return !((before === ' ' && after === ' ') || (character !== '–' && /\p{L}/u.test(before) && /\p{L}/u.test(after)))
  }
  if (character === '’') return !(/\p{L}/u.test(before) && /\p{L}/u.test(after))
  if (character === '…') return before === '/' || after === '/'
  return isAsciiInDisguise(character)
}
