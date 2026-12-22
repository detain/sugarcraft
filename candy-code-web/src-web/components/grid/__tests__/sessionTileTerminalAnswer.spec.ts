import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import SessionTile from '../SessionTile.vue'
import { ask, Wire } from './harness'
import { useSessionStore } from '../../../stores/session'

/**
 * candy-code-web-033, grid half: the tile's PermissionCard rides the same
 * swallow-and-drop contract as the drawer (the session store absorbs
 * `already_resolved` / `ask_not_found` and removes the ask), so a terminal
 * refusal must dispose the card rather than leave it re-armed against a
 * vanished question. The tile's own defect was the error row: its answer
 * catch never clears it, so a refusal naming a since-disposed ask stood
 * until an unrelated failure overwrote it — `answer()` now clears at the
 * top of every attempt (the drawer's semantics), and the send-failure arm
 * below proves the row was live before the disposition that retires it.
 *
 * The stale-row leg is driven through a composer failure rather than a second
 * click on the card.
 */

beforeEach(() => {
  setActivePinia(createPinia())
  localStorage.clear()
})

describe('SessionTile terminal refusal', () => {
  it('a terminal refusal drops the card, and the attempt clears the stale error row', async () => {
    const wire = await Wire.connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    wire.answer('session.subscribe', {
      reset: true,
      throughSeq: 0,
      pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 0, pendingAsks: [], queue: [], messages: [] },
    })
    await subscribed
    const wrapper = mount(SessionTile, { props: { id: 's1', focused: true }, attachTo: document.body })
    await flushPromises()

    // A live refusal row from an unrelated failure: the composer send is
    // refused. The row shows and stays until the next attempt clears it.
    await wrapper.find('[data-testid="tile-input"]').setValue('do the thing')
    await wrapper.find('[data-testid="grid-tile"] form').trigger('submit')
    wire.socket.fail(-32000, 'transport close', 'the socket went away')
    await flushPromises()
    expect(wrapper.find('[data-testid="tile-error"]').text()).toBe('the socket went away')

    // The ask arrives; the answer is refused terminally — another client won.
    wire.event('s1', 'permission.requested', ask('k1', 's1'))
    await flushPromises()
    expect(wrapper.find('[data-ask-id="k1"]').exists()).toBe(true)

    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-once"]').trigger('click')
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ sessionId: 's1', askId: 'k1', reply: 'once' })
    wire.socket.fail(-32009, 'already_resolved')
    await flushPromises()

    // The card is gone (the session store dropped the ask from its roster —
    // its card source) and the refusal row naming the earlier send clears on
    // this disposition, not on some later failure. The cross-session drawer
    // leaves by its own settled broadcast; the approvals-store drop is the
    // drawer pin's leg, not the tile's.
    expect(wrapper.find('[data-ask-id="k1"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="tile-error"]').exists()).toBe(false)
    expect(wire.sent('permission.respond')).toHaveLength(1)
    wrapper.unmount()
  })

  it('a transient refusal on the tile keeps its error row until the next attempt', async () => {
    // The MA-34 half of the contract, byte-for-identity: a NON-terminal
    // failure still sets the row (the catch re-sets what the attempt-start
    // clear wiped), and the card stays — only the terminal kinds dispose it.
    const wire = await Wire.connect()
    const session = useSessionStore('s1')
    const subscribed = session.subscribe()
    wire.answer('session.subscribe', {
      reset: true,
      throughSeq: 0,
      pendingAsks: [],
      snapshot: { sessionId: 's1', status: 'idle', lastSeq: 0, pendingAsks: [], queue: [], messages: [] },
    })
    await subscribed
    const wrapper = mount(SessionTile, { props: { id: 's1', focused: true }, attachTo: document.body })
    await flushPromises()

    wire.event('s1', 'permission.requested', ask('k1', 's1'))
    await flushPromises()
    await wrapper.find('[data-ask-id="k1"] [data-testid="ask-once"]').trigger('click')
    wire.socket.fail(-32003, 'forbidden', 'this sign-in may not approve')
    await flushPromises()

    expect(wrapper.find('[data-testid="tile-error"]').text()).toBe('this sign-in may not approve')
    expect(wrapper.find('[data-ask-id="k1"]').exists(), 'a transient refusal leaves the question open').toBe(true)
    expect(wrapper.find('[data-ask-id="k1"] [data-testid="ask-once"]').attributes('disabled'), 'and its buttons usable').toBeUndefined()

    wire.event('s1', 'permission.requested', { ...ask('k2', 's1'), options: ['once', 'always', 'reject'], policyScope: { files: ['/p/a'], dirs: ['/p'], globs: [] } })
    await flushPromises()
    await wrapper.find('[data-ask-id="k2"] [data-testid="ask-always-file"]').trigger('click')
    expect(wire.sent('permission.respond').pop()?.params).toMatchObject({ askId: 'k2', reply: 'always', scope: 'file' })
    wrapper.unmount()
  })
})
