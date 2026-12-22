/**
 * A reply drawn block by block while it is written has to look, at every
 * position it can be cut at, exactly like the same text drawn in one go.
 */
import { describe, expect, it } from 'vitest'
import { LiveMarkdown } from '../liveMarkdown'
import { markdownToHtml } from '../markdown'

const raw = (): LiveMarkdown => new LiveMarkdown((html) => html)
const joined = (live: LiveMarkdown, text: string): string => live.update(text).map((block) => block.html).join('')

/** The first cut of $text that is drawn differently, if there is one. */
function firstDifference(text: string, step = 1): { cut: string; live: string; whole: string } | null {
  const live = raw()
  for (let end = 0; end <= text.length; end += step) {
    const cut = text.slice(0, end)
    const drawn = joined(live, cut)
    if (drawn !== markdownToHtml(cut)) return { cut, live: drawn, whole: markdownToHtml(cut) }
  }
  return null
}

const TEXTS: Record<string, string> = {
  'lists': 'Steps:\n\n1. one\n2. two\n\n   still two\n\n3. three\n   - inner\n\n     more\n- other list\n* a third\n\n\n1. new\n\n2. loose now\n\nEnd.\n',
  'a table that a paragraph runs into': 'Before\n| a | b |\n|---|:-:|\n| 1 | 2 |\n| 3 |\nnot a row? it is\n\nAfter | this\n--|--x\n',
  'nested fences': 'Look:\n\n````md\n```php\n$a = 1;\n```\n\n# not a heading\n````\n\n- item\n  ```js\n  let a\n\n  let b\n  ```\n- next\n\n~~~\nunclosed\n\n> in it',
  'references defined later': 'See [the docs][d], [d] and ![pic][p].\n\nMore, with [no such].\n\n> [p]: /pic.png "A pic"\n\n[d]: https://example.com/docs\n  "Two\n  lines"\n\nAnd [D] again.\n\n[d]: /second\n',
  'a title that swallows blocks': 'P\n\n[foo]: /u\n\'x\n#\'\n\nSee [foo].\n\nQ\n\n[bar]: /v\n"y\n-"\n\n[bar]\n',
  'HTML-like text': 'Use <b>bold</b>\n\n<div class="x">\n\n<script>alert(1)</script>\n\n<!-- a\n\nb -->\n\n&lt;ok&gt; <https://example.com> a<b\n',
  'headings and rules': 'Title\n===\n\npara\n---\n\npara\n#hashtag\n# real\n***\n    code\n\n    more code\n> quote\nlazy\n\n> second\n- - x\n',
  'line endings': 'a\r\nb\r\n\r\n1. x\r\n\r\n2. y\r\rend\r\n',
}

describe('LiveMarkdown', () => {
  it.each(Object.entries(TEXTS))('draws %s as in one go, cut anywhere', (_what, text) => {
    expect(firstDifference(text)).toBeNull()
  })

  it('draws random mixtures as in one go', () => {
    const parts = ['a', 'b c', '1', '2', '.', ')', ' ', '  ', '    ', '\n', '\n', '\n\n', '- ', '* ', '1. ', '> ', '#', '# ', '```', '~~~', '`', '|a|b|\n', '|--|--|\n', '[foo]', '[foo]: ', '/url', '\'t', '\'', '"', '[bar]: <x>', '<b>', '<!--', '**', '---', '===', '\t', '\\', '![foo]', '\r\n', 'http://x.yz ']
    let seed = 7
    const next = (below: number): number => {
      seed = (seed * 1103515245 + 12345) % 2147483648
      return Math.floor(seed / 65536) % below
    }
    for (let run = 0; run < 400; run++) {
      let text = ''
      for (let count = 5 + next(25); count > 0; count--) text += parts[next(parts.length)]
      expect(firstDifference(text, 1 + next(3))).toBeNull()
    }
  })

  it('costs as much as the text is long, not as often as it is redrawn', () => {
    const paragraph = 'Some words with `code` and a [link](https://example.com) in them.\n\n'
    const live = raw()
    const text = paragraph.repeat(400)
    for (let end = 20; end < text.length; end += 20) live.update(text.slice(0, end))
    live.update(text)
    // Each block about ten times while it is one of the open ones; 800 times the half of it in one go.
    expect(live.parsed).toBeLessThan(text.length * 12)
    expect(live.update(text)).toHaveLength(400)
  })

  it('draws only the blocks again that use a reference defined later', () => {
    const live = raw()
    const text = `${'Nothing to see.\n\n'.repeat(50)}See [here].\n\n${'Nothing to see.\n\n'.repeat(50)}`
    live.update(text)
    const before = live.update(text)
    const spent = live.parsed
    const after = live.update(`${text}[here]: /there\n`)
    expect(after.filter((block, index) => block !== before[index] && index < 99).map((block) => block.id)).toEqual([50])
    expect(after[50]?.html).toContain('href="/there"')
    expect(live.parsed - spent).toBeLessThan(100)
  })

  it('starts over with another text', () => {
    const live = raw()
    live.update('One\n\nTwo\n\nThree\n\nFour')
    expect(joined(live, 'Uno\n\nTwo')).toBe(markdownToHtml('Uno\n\nTwo'))
    expect(joined(live, '')).toBe('')
  })

  it('cleans what it draws', () => {
    expect(new LiveMarkdown().update('Go [on](javascript:alert(1)) [x](/y)').map((block) => block.html).join('')).not.toContain('href="javascript')
  })
})
