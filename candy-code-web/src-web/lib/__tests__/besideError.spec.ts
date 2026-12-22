import { describe, expect, it } from 'vitest'
import { besideError } from '../besideError'

describe('besideError', () => {
  it.each([
    ['nobody knows', 'nobody knows', null],
    ['cut off. nobody knows files are gone', 'nobody knows', 'cut off. files are gone'],
    ['cut off', 'nobody knows', 'cut off'],
    ['cut off', null, 'cut off'],
    ['cut off', '', 'cut off'],
    [null, 'nobody knows', null],
  ])('of %j beside %j leaves %j', (notice, error, left) => expect(besideError(notice, error)).toBe(left))
})
