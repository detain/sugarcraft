import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { Wire } from '../grid/__tests__/harness'
import ModelPicker from '../ModelPicker.vue'

const items = [
  { provider: 'anthropic', model: 'opus', current: false, aliases: ['big'] },
  { provider: 'anthropic', model: 'haiku', current: false },
  { provider: 'openai', model: 'gpt-5', current: true },
]
let wire: Wire

beforeEach(async () => {
  setActivePinia(createPinia())
  wire = await Wire.connect()
})

async function open(answer: unknown = { items }) {
  const wrapper = mount(ModelPicker, { props: { sessionId: 's1' }, attachTo: document.body })
  await flushPromises()
  expect(wire.sent('models.list').at(-1)?.params).toEqual({ sessionId: 's1' })
  if (answer !== null) wire.answer('models.list', answer)
  await flushPromises()
  return wrapper
}

describe('ModelPicker', () => {
  it('lists the models by provider and starts on the one in use', async () => {
    const wrapper = await open()
    expect(wrapper.findAll('.provider').map((row) => row.text())).toEqual(['anthropic', 'openai'])
    expect(wrapper.find('[aria-selected="true"]').text()).toContain('gpt-5')
    expect((document.activeElement as HTMLElement).dataset.testid).toBe('model-picker-search')
    wrapper.unmount()
  })

  it('narrows by provider, id or your own name for it, and Enter picks', async () => {
    const wrapper = await open()
    const search = wrapper.find('[data-testid="model-picker-search"]')
    await search.setValue('big')
    expect(wrapper.findAll('[data-testid="model-row"]')).toHaveLength(1)
    await search.setValue('anthropic')
    await search.trigger('keydown', { key: 'ArrowDown' })
    await search.trigger('keydown', { key: 'Enter' })
    expect(wrapper.emitted('pick')).toEqual([[items[1]]])
    wrapper.unmount()
  })

  it('says how to name a model that is not listed', async () => {
    const wrapper = await open()
    await wrapper.find('[data-testid="model-picker-search"]').setValue('nothing-like-it')
    expect(wrapper.find('[data-testid="model-picker-none"]').text()).toContain('/model <provider> <model>')
    wrapper.unmount()
  })

  it('shows why the list did not come', async () => {
    const wrapper = await open(null)
    wire.socket.fail(-32000, 'internal', 'no list today', wire.sent('models.list').at(-1)!.id)
    await flushPromises()
    expect(wrapper.find('[role="alert"]').text()).toContain('no list today')
    await wrapper.find('[data-testid="model-picker"]').trigger('keydown', { key: 'Escape' })
    expect(wrapper.emitted('close')).toHaveLength(1)
    wrapper.unmount()
  })
})
