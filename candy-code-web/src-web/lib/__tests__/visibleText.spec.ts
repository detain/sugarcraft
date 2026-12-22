import { describe, expect, it } from 'vitest'
import { SPELLED_SAMPLES } from '../../protocol/generated'
import { visibleLine, visibleParts, visibleText } from '../visibleText'

describe('text on a permission card', () => {
  it('spells what the terminal spells', () => {
    expect(SPELLED_SAMPLES.length).toBeGreaterThan(40)
    for (const { codes, ...shown } of SPELLED_SAMPLES) {
      const text = String.fromCodePoint(...codes)
      expect({ exact: visibleText(text, 'exact'), prose: visibleText(text, 'prose'), code: visibleText(text, 'code') }).toEqual(shown)
    }
  })

  it('marks what it wrote out, and keeps all the rest', () => {
    expect(visibleParts('a\u200bb', 'exact')).toEqual([
      { text: 'a', spelled: false },
      { text: '<U+200B>', spelled: true },
      { text: 'b', spelled: false },
    ])
    expect(visibleParts('', 'exact')).toEqual([])
    expect(visibleText('git commit -m "x"\n\tdone', 'exact')).toBe('git commit -m "x"\n\tdone')
    expect(visibleLine('a\nb\tc')).toBe('a^Jb^Ic')
    expect(visibleText('\ud800', 'exact')).toBe('<U+D800>')
  })

  it('spells a letter of another script that passes for an ASCII one', () => {
    expect(visibleText('\u0455udo rm', 'exact')).toBe('<U+0455>udo rm')
    expect(visibleText('\u0455udo rm', 'prose')).toBe('<U+0455>udo rm')
    expect(visibleText('g\u043e\u043egle.com', 'exact')).toBe('g<U+043E><U+043E>gle.com')
    // A word of look-alikes alone: `сор` in a command reads as `cop`.
    expect(visibleText('\u0441\u043e\u0440 a b', 'exact')).toBe('<U+0441><U+043E><U+0440> a b')
    expect(visibleText('\u0441\u043e\u0440', 'prose')).toBe('\u0441\u043e\u0440')
    expect(visibleText('\u13a2nstall', 'exact')).toBe('<U+13A2>nstall')
  })

  it('leaves writing in other languages alone', () => {
    for (const text of ['резервная копия.txt', 'αρχείο', 'ファイル名.md', '设置.json', 'naïve café', 'über/straße', 'don’t', 'one — two', 'wait…', 'API呼出', 'λx', '👍 ok']) {
      expect(visibleText(text, 'exact')).toBe(text)
      expect(visibleText(text, 'prose')).toBe(text)
    }
  })

  it('spells punctuation and spaces that pass for ASCII ones in a command', () => {
    expect(visibleText('rm \u2013rf /', 'exact')).toBe('rm <U+2013>rf /')
    expect(visibleText('echo \u2019; rm x; \u2019', 'exact')).toBe('echo <U+2019>; rm x; <U+2019>')
    expect(visibleText('a\uff1b b', 'exact')).toBe('a<U+FF1B> b')
    expect(visibleText('a\u037e b', 'exact')).toBe('a<U+037E> b')
    expect(visibleText('rm a\u00a0b', 'exact')).toBe('rm a<U+00A0>b')
    expect(visibleText('etc\u2215passwd', 'exact')).toBe('etc<U+2215>passwd')
    expect(visibleText('\ud835\udc2bm', 'exact')).toBe('<U+1D42B>m')
    expect(visibleText('r\u0332m', 'exact')).toBe('r<U+0332>m')
    expect(visibleText('my\u2011file', 'exact')).toBe('my<U+2011>file')
    expect(visibleText('a \u2013rf b\u00a0c', 'prose')).toBe('a \u2013rf b\u00a0c')
  })

  it('reads what a file will hold as code: what runs is spelled, what is said in another language is not', () => {
    expect(visibleText('echo ok\uff1b rm a', 'code')).toBe('echo ok<U+FF1B> rm a')
    expect(visibleText('rm \u2013rf a\u00a0b', 'code')).toBe('rm <U+2013>rf a<U+00A0>b')
    expect(visibleText('\u0455udo rm', 'code')).toBe('<U+0455>udo rm')
    // `сору` alone reads as `copy`; beside other Russian it is a word.
    expect(visibleText('\u0441\u043e\u0440\u0443 a b\n', 'code')).toBe('<U+0441><U+043E><U+0440><U+0443> a b\n')
    for (const text of ['x() // так как это файл\n', '# 使用此文件，然后（再）运行。\n', "print('Привет, как дела')", '// один — два']) {
      expect(visibleText(text, 'code')).toBe(text)
    }
    // Russian on one line vouches for no other.
    expect(visibleText('// файл\n\u0441\u043e\u0440\u0443 a', 'code')).toBe('// файл\n<U+0441><U+043E><U+0440><U+0443> a')
  })

  it('judges a piece of a text by what is around it', () => {
    const text = 'r\u0332m \u0455udo'
    expect(visibleParts(text, 'exact', 1).map((part) => part.text).join('')).toBe('<U+0332>m <U+0455>udo')
    expect(visibleParts(text, 'prose', 4, 5)).toEqual([{ text: '<U+0455>', spelled: true }])
    expect(visibleParts('abc', 'exact', 1, 2)).toEqual([{ text: 'b', spelled: false }])
  })
})
