/**
 * The streaming reply is drawn as Markdown, but not once per token, and
 * without touching what is already finished in it.
 */
import { mount } from '@vue/test-utils'
import { nextTick } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import LiveReply from '../LiveReply.vue'
import { md } from '../../lib/markdown'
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

  it('keeps the elements of finished blocks, and redraws only the end', async () => {
    let text = 'Look:\n\n```js\nconst a = 1\n```\n\nThis is **done**.\n\nNow'
    const wrapper = mount(LiveReply, { props: { text } })
    const pre = wrapper.find('pre').element
    const done = wrapper.find('strong').element
    pre.scrollLeft = 40
    for (const more of [' this', ' goes on.', '\n\n- one\n', '- two\n\n', 'End']) {
      text += more
      await wrapper.setProps({ text })
      vi.advanceTimersByTime(100)
      await nextTick()
    }
    expect(wrapper.text()).toContain('End')
    expect(wrapper.find('pre').element).toBe(pre)
    expect(pre.scrollLeft).toBe(40)
    expect(wrapper.find('strong').element).toBe(done)
    expect(wrapper.findAll('[data-testid="copy-code-block"]')).toHaveLength(1)
  })

  it('waits as long after a slow redraw as the redraw took', async () => {
    const wrapper = mount(LiveReply, { props: { text: 'a' } })
    vi.advanceTimersByTime(1000)
    // The clock moves while the text is parsed.
    const parse = vi.spyOn(md, 'parse').mockImplementationOnce((source, env) => {
      vi.setSystemTime(Date.now() + 700)
      return md.parse(source, env)
    })
    await wrapper.setProps({ text: 'a b' })
    await nextTick()
    expect(wrapper.text()).toBe('a b')
    await wrapper.setProps({ text: 'a b c' })
    vi.advanceTimersByTime(650)
    await nextTick()
    expect(wrapper.text()).toBe('a b')
    vi.advanceTimersByTime(60)
    await nextTick()
    expect(wrapper.text()).toBe('a b c')
    parse.mockRestore()
  })

  it('draws the last blocks only when asked for a tail, and never half of one', () => {
    const fence = `\`\`\`\n${'line\n'.repeat(40)}\`\`\``
    const wrapper = mount(LiveReply, { props: { text: `First.\n\nSecond.\n\n${fence}\n\nLast.`, tail: 20 } })
    expect(wrapper.find('pre code').text().split('\n')).toHaveLength(40)
    expect(wrapper.text()).toContain('Last.')
    expect(wrapper.text()).not.toContain('Second.')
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
