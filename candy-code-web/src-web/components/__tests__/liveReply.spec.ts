/**
 * The streaming reply is drawn as Markdown, but not once per token: each
 * redraw parses the whole text again.
 */
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import LiveReply from '../LiveReply.vue'
import MessageMarkdown from '../MessageMarkdown.vue'

beforeEach(() => { vi.useFakeTimers() })
afterEach(() => { vi.useRealTimers() })

describe('LiveReply', () => {
  it('draws the first text at once, then a burst of tokens as one redraw that ends on the newest', async () => {
    const wrapper = mount(LiveReply, { props: { text: '**One**' } })
    expect(wrapper.find('strong').text()).toBe('One')

    const drawn = new Set<string>()
    let text = '**One**'
    for (let n = 0; n < 50; n++) {
      text += ` w${n}`
      await wrapper.setProps({ text })
      drawn.add(wrapper.findComponent(MessageMarkdown).props('text'))
    }
    expect([...drawn], 'nothing is parsed again within the interval').toEqual(['**One**'])
    vi.advanceTimersByTime(100)
    await nextTick()
    expect(wrapper.text()).toBe(text.replaceAll('*', ''))

    // After a pause the next token shows without waiting.
    vi.advanceTimersByTime(5000)
    await wrapper.setProps({ text: `${text} last` })
    expect(wrapper.text()).toContain('last')
  })

  it('shows a code block still being written as code, not as its fence', () => {
    const wrapper = mount(LiveReply, { props: { text: 'Look:\n\n```php\n$a = 1;\n# not a heading' } })
    expect(wrapper.find('pre code').text()).toContain('# not a heading')
    expect(wrapper.find('h1').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('```')
  })

  it('leaves no timer behind when the reply lands', async () => {
    const wrapper = mount(LiveReply, { props: { text: 'a', gap: true } })
    expect(wrapper.find('.gap').exists()).toBe(true)
    await wrapper.setProps({ text: 'ab' })
    expect(vi.getTimerCount()).toBe(1)
    wrapper.unmount()
    expect(vi.getTimerCount()).toBe(0)
  })
})
