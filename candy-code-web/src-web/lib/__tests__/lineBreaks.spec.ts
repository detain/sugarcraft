// @vitest-environment happy-dom
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import TranscriptItem from '../../components/TranscriptItem.vue'
import { markdownToHtml } from '../markdown'

/** A command answers with one fact per line; every line has to stay a line. */
describe('line breaks in replies and notices', () => {
  it('keeps each line of a reply on its own line', () => {
    expect(markdownToHtml('App:\n  Version: 1\n  Theme: dark')).toBe('<p>App:<br>\nVersion: 1<br>\nTheme: dark</p>\n')
  })

  it('still ends a paragraph at a blank line and leaves code alone', () => {
    expect(markdownToHtml('one\n\ntwo')).toBe('<p>one</p>\n<p>two</p>\n')
    expect(markdownToHtml('```\na\nb\n```')).not.toContain('<br>')
  })

  it('shows a notice of several lines as several lines', () => {
    const wrapper = mount(TranscriptItem, {
      props: { item: { kind: 'notice', key: 'n1', level: 'info', content: 'first\n  second' } },
    })
    expect(wrapper.find('.notice').element.textContent).toBe('first\n  second')
    // Happy DOM lays nothing out, so the rule that keeps them apart is read from the source.
    const source = readFileSync(resolve(import.meta.dirname, '../../components/TranscriptItem.vue'), 'utf8')
    expect(/\.notice \{[^}]*white-space: pre-wrap;/.test(source)).toBe(true)
  })
})
