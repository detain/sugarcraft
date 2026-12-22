import { describe, expect, it } from 'vitest'
import { inTextarea, withEndingsOf } from '../lineEndings'

describe('line endings across a textarea', () => {
  it.each([
    ['unix', 'a\nb\n'],
    ['windows', 'a\r\nb\r\n'],
    ['old mac', 'a\rb\r'],
    ['none', 'a'],
    ['empty', ''],
  ])('an unchanged %s text comes back byte for byte', (_, text) => {
    expect(withEndingsOf(text, inTextarea(text))).toBe(text)
  })

  it.each([
    ['one line edited', 'l1\nl2\nl3\r\nl4\r\nl5\r\n', 'l1\nl2\nl3\nl4\nL5\n', 'l1\nl2\nl3\r\nl4\r\nL5\r\n'],
    ['two lines edited far apart', 'l1\nl2\r\nl3\nl4\r\n', 'L1\nl2\nl3\nL4\n', 'L1\nl2\r\nl3\nL4\r\n'],
    ['a line put in', 'a\nb\r\nc\r\nd\n', 'a\nb\nnew\nc\nd\n', 'a\nb\r\nnew\nc\r\nd\n'],
    ['a line taken out', 'a\nb\r\nc\r\nd\n', 'a\nc\nd\n', 'a\nc\r\nd\n'],
    ['a line added at the end', 'a\r\nb\r\nc\n', 'a\nb\nc\nd\n', 'a\r\nb\r\nc\nd\r\n'],
    ['text after a last line without an ending', 'a\r\nb', 'a\nb\nc', 'a\r\nb\r\nc'],
    ['the last ending taken away', 'a\r\nb\r\n', 'a\nb', 'a\r\nb'],
    ['everything taken away', 'a\r\nb\r\n', '', ''],
  ])('the lines that were not touched keep their endings: %s', (_, original, edited, saved) => {
    expect(withEndingsOf(original, edited)).toBe(saved)
  })

  it('a new line takes the ending used most, and the first one when it is a tie', () => {
    expect(withEndingsOf('a\r\nb\r\n', 'x\ny\nz\n')).toBe('x\r\ny\r\nz\r\n')
    expect(withEndingsOf('a\r\nb\n', 'a\nb\nc\nd\n')).toBe('a\r\nb\nc\r\nd\r\n')
    expect(withEndingsOf('a\nb\r\n', 'a\nb\nc\n')).toBe('a\nb\r\nc\n')
    expect(withEndingsOf('', 'x\ny\n')).toBe('x\ny\n')
  })
})
