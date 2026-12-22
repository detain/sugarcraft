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

  it('new lines take the ending the file uses most', () => {
    expect(withEndingsOf('a\r\nb\r\nc\n', 'a\nb\nc\nd\n')).toBe('a\r\nb\r\nc\r\nd\r\n')
    expect(withEndingsOf('a\nb\nc\r\n', 'x\ny')).toBe('x\ny')
    expect(withEndingsOf('', 'x\ny\n')).toBe('x\ny\n')
  })
})
