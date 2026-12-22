import { describe, expect, it } from 'vitest'
import { unsentText } from '../unsentText'

describe('what stays in a field once its message was taken', () => {
  it.each([
    ['nothing was typed since', 'hello', 'hello', '', ''],
    ['more was typed after it', 'hello\nand this', 'hello', '', '\nand this'],
    ['only blanks were typed after it', 'hello \n', 'hello', '', ''],
    ['it was replaced meanwhile', 'something else', 'hello', '', 'something else'],
    ['it was deleted meanwhile', '', 'hello', '', ''],
    ['a rewind handed a prompt back', '/undo', '/undo', 'the old prompt', 'the old prompt'],
    ['a rewind handed one back while more was typed', '/undonext', '/undo', 'the old prompt', 'the old prompt\nnext'],
  ])('%s', (_when, now, sent, restored, left) => {
    expect(unsentText(now, sent, restored)).toBe(left)
  })
})
