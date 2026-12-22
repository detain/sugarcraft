import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ask, Wire } from '../grid/__tests__/harness'
import { useApprovalsStore } from '../../stores/approvals'
import { useDraftsStore } from '../../stores/drafts'
import { useLayoutStore } from '../../stores/layout'
import type { PendingAsk } from '../../protocol/generated'
import ApprovalsDrawer from '../approvals/ApprovalsDrawer.vue'
import PermissionCard from '../PermissionCard.vue'

/** Writing a narrower scope for an `always`, on the card and through to the server's word on it. */

enableAutoUnmount(afterEach)
beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
})

const OFFER = { tool: 'Bash', pattern: 'Bash(git push *)', saves: 'Bash(git push *)', edit: 'git push *' }
const question = (over: Record<string, unknown> = {}) => ({ ...ask('q1', 's1'), arguments: { command: 'git push origin main' }, alwaysScope: OFFER, ...over }) as unknown as PendingAsk
const card = (over: Record<string, unknown> = {}, canAnswer = true) => mount(PermissionCard, { attachTo: document.body, props: { ask: question(over), canAnswer } })
const FIELD = '[data-testid="ask-scope-text"]'
const test = (name: string) => `[data-testid="${name}"]`

describe('a narrower always', () => {
  it('is offered only where the server says that it reads one', () => {
    const old = { ...OFFER, edit: undefined }
    expect(card().find(test('ask-always-edit')).exists()).toBe(true)
    expect(card({ alwaysScope: old }).find(test('ask-always-edit')).exists()).toBe(false)
    expect(card({ askToken: 't1', bgId: 'b1' }).find(test('ask-always-edit')).exists(), 'a background run takes one answer').toBe(false)
    expect(card({}, false).find(test('ask-always-edit')).attributes('disabled')).toBeDefined()
  })

  it('starts from the offer, with e, and is sent with Enter', async () => {
    const wrapper = card()
    await wrapper.trigger('keydown', { key: 'e' })
    await flushPromises()
    const field = wrapper.find<HTMLInputElement>(FIELD)
    expect(field.element.value).toBe('git push *')
    expect(document.activeElement).toBe(field.element)
    await field.setValue('git push origin main')
    await field.trigger('keydown', { key: 'Enter' })
    expect(wrapper.emitted('answer')).toHaveLength(1)
    expect(wrapper.emitted('answer')?.[0]?.filter((_, i) => i !== 3)).toEqual(['always', false, '', false, undefined, 'git push origin main'])
  })

  it('that is empty is no scope and is not sent: the server would grant the whole offer', async () => {
    const wrapper = card()
    await wrapper.find(test('ask-always-edit')).trigger('click')
    await wrapper.find(FIELD).setValue('  ')
    await wrapper.find(FIELD).trigger('keydown', { key: 'Enter' })
    expect(wrapper.find(test('ask-scope-allow')).attributes('disabled')).toBeDefined()
    expect(wrapper.emitted('answer')).toBeUndefined()
  })

  it('is saved on a second press that names it, and a changed text asks anew', async () => {
    const wrapper = card()
    await wrapper.find(test('ask-always-edit')).trigger('click')
    await wrapper.find(FIELD).setValue('git push origin main')
    await wrapper.find(test('ask-scope-save')).trigger('click')
    expect(wrapper.find(test('ask-scope-confirm')).text()).toContain('git push origin main')
    await wrapper.find(FIELD).setValue('git push origin *')
    expect(wrapper.find(test('ask-scope-confirm')).exists()).toBe(false)
    await wrapper.find(test('ask-scope-save')).trigger('click')
    expect(wrapper.emitted('answer')).toBeUndefined()
    await wrapper.find(test('ask-scope-save')).trigger('click')
    expect(wrapper.emitted('answer')?.[0]?.filter((_, i) => i !== 3)).toEqual(['always', false, '', true, undefined, 'git push origin *'])
  })

  it('is left with Escape, which goes no further, and leaves nothing unsaved behind', async () => {
    const outside = vi.fn()
    document.body.addEventListener('keydown', outside)
    const wrapper = card()
    await wrapper.find(test('ask-always-edit')).trigger('click')
    await wrapper.find(FIELD).setValue('git push origin main')
    expect(useDraftsStore().unsaved).toBe(true)
    await wrapper.find(FIELD).trigger('keydown', { key: 'Escape' })
    document.body.removeEventListener('keydown', outside)
    expect(outside).not.toHaveBeenCalled()
    expect(wrapper.find(FIELD).exists()).toBe(false)
    expect(useDraftsStore().unsaved).toBe(false)
    expect(document.activeElement).toBe(wrapper.find(test('ask-always-edit')).element)
  })

  it('that is refused says why beside its field and leaves the question open; what is granted is said as the server says it', async () => {
    const wire = await Wire.connect()
    wire.serverEvent('permission.asked', question() as unknown as Record<string, unknown>)
    await flushPromises()
    useLayoutStore().approvalsOpen = true
    const drawer = mount(ApprovalsDrawer, { attachTo: document.body, global: { stubs: { teleport: true } } })
    await flushPromises()
    await drawer.find(test('ask-always-edit')).trigger('click')
    await drawer.find(FIELD).setValue('git *')
    await drawer.find(FIELD).trigger('keydown', { key: 'Enter' })
    const frame = wire.sent('permission.respond').pop()
    expect(frame?.params).toMatchObject({ askId: 'q1', reply: 'always', pattern: 'git *' })
    wire.socket.fail(-32602, 'scope_refused', 'That allows more than was offered', frame?.id)
    await flushPromises()
    expect(drawer.find(test('ask-scope-refused')).text()).toBe('That allows more than was offered')
    expect(drawer.findAll('[role="alert"]')).toHaveLength(1)
    expect(drawer.find<HTMLInputElement>(FIELD).element.value).toBe('git *')
    expect(useApprovalsStore().total).toBe(1)

    await drawer.find(FIELD).setValue('git push origin main')
    expect(drawer.find(test('ask-scope-refused')).exists()).toBe(false)
    await drawer.find(FIELD).trigger('keydown', { key: 'Enter' })
    wire.answer('permission.respond', { applied: true, askId: 'q1', reply: 'always', cascaded: [], saved: null, granted: 'Bash(git push origin main)' })
    await flushPromises()
    expect(drawer.text()).toContain('Allowed Bash(git push origin main) for this session.')
    expect(useDraftsStore().unsaved).toBe(false)
  })
})
