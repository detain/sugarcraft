import { describe, expect, it } from 'vitest'
import type { TranscriptItem } from '../../stores/reducer'
import { codeBlocks, replyToCopy } from '../copyReply'

const reply = (content: string, extra: object = {}): TranscriptItem => ({ kind: 'assistant', key: content, content, ...extra }) as TranscriptItem

describe('replyToCopy', () => {
  it('takes the newest reply of the model, not a command\'s answer or an empty row', () => {
    const items = [reply('old'), reply('new'), reply('  '), reply('App: 1.0', { uiOnly: true })]
    expect(replyToCopy(items, '')).toBe('new')
    expect(() => replyToCopy([], '')).toThrow('no reply')
  })

  it('counts code blocks from the end and says how many there are', () => {
    const items = [reply('```\none\n```\ntext\n```js\ntwo\n```')]
    expect(replyToCopy(items, '1')).toBe('two')
    expect(replyToCopy(items, '2')).toBe('one')
    for (const which of ['0', '3', 'x']) expect(() => replyToCopy(items, which)).toThrow('has 2 code blocks')
  })
})

describe('codeBlocks', () => {
  it('keeps a shorter or a labelled fence inside a longer one, and one left open', () => {
    expect(codeBlocks('````md\n```sh\nls\n```\n````')).toEqual(['```sh\nls\n```'])
    expect(codeBlocks('```\na\n```js\nb')).toEqual(['a\n```js\nb'])
  })
})
