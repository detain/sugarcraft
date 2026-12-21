import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import StatusBar from '../../components/StatusBar.vue'
import { FakeSocket, FakeTimers, flush, helloResult } from '../../__tests__/fakes'
import { Backoff } from '../../protocol/reconnect'
import { createState } from '../reducer'
import { useConnectionStore } from '../connection'
import { useSessionStore } from '../session'

/**
 * ccweb-parity-014: the `permission_mode_refused` refusal kind lives on the
 * server (SessionMethods::admittedMode throws it when the launch config —
 * the --allow-bypass gate — does not admit the mode). Before this step the
 * web had zero readers for it: the pick died in the generic error banner and
 * the select advertised a mode the session never entered. The store now
 * branches the kind: state.permissionMode stays untouched, a launch-time
 * notice is authored, and the StatusBar select re-pins to the previous mode.
 *
 * Mutation proofs:
 *  - delete the kind branch (generic fallthrough) and the refusal below
 *    rejects the caller with modeNotice null — both pins redden;
 *  - swallow every failure and the generic-kind pin below reddens;
 *  - drop the select re-pin in pickMode and the DOM pin reddens.
 */

let sockets: FakeSocket[]
let timers: FakeTimers

function socket(): FakeSocket {
  const last = sockets[sockets.length - 1]
  if (!last) throw new Error('no socket')
  return last
}

function sent(method: string): Record<string, unknown>[] {
  return socket().sent.filter((frame) => frame.method === method)
}

async function connect(): Promise<void> {
  const connection = useConnectionStore()
  connection.configure(
    {
      connectUrl: async () => 'ws://x/ws?ticket=t',
      socket: (url, protocols) => {
        const created = new FakeSocket(url, protocols)
        sockets.push(created)
        return created
      },
      timers,
      backoff: new Backoff({ random: () => 0.5 }),
    },
    (fn) => fn(),
  )
  connection.start()
  await flush()
  socket().open()
  socket().answer(helloResult(), 'hello')
}

/** Answer the newest `session.setMode` with the server's refusal shape. */
function refuseSetMode(code: number, kind: string, extra: Record<string, unknown> = {}): void {
  const frame = sent('session.setMode').pop()
  if (!frame) throw new Error('no session.setMode sent')
  socket().fail(code, kind, `${kind} from the test server`, frame.id, extra)
}

beforeEach(async () => {
  setActivePinia(createPinia())
  sockets = []
  timers = new FakeTimers()
  await connect()
})

describe('session.setMode refusal branch (ccweb-parity-014)', () => {
  it('a permission_mode_refused refusal leaves the mode as it was and raises the notice', async () => {
    const session = useSessionStore('s1')
    session.state.permissionMode = 'default'
    const inflight = session.setMode('bypass-permissions')
    refuseSetMode(-32020, 'permission_mode_refused', { permissionMode: 'bypass-permissions' })
    await expect(inflight).resolves.toBeUndefined()
    expect(session.state.permissionMode, 'the refused mode never lands on state').toBe('default')
    expect(session.modeNotice, 'the notice is authored').toContain('bypass-permissions')
    expect(session.modeNotice).toContain('--allow-bypass')
  })

  it('a generic setMode failure still falls through to the caller and raises no notice', async () => {
    const session = useSessionStore('s2')
    session.state.permissionMode = 'plan'
    const inflight = session.setMode('dont-ask')
    refuseSetMode(-32603, 'internal_error')
    await expect(inflight).rejects.toThrow()
    expect(session.state.permissionMode).toBe('plan')
    expect(session.modeNotice, 'only the launch-time kind becomes a notice').toBe(null)
  })

  it('an accepted pick moves the mode and clears a standing notice', async () => {
    const session = useSessionStore('s3')
    session.state.permissionMode = 'default'
    const refused = session.setMode('bypass-permissions')
    refuseSetMode(-32020, 'permission_mode_refused')
    await refused
    expect(session.modeNotice).not.toBeNull()

    const accepted = session.setMode('accept-edits')
    const frame = sent('session.setMode').pop()
    socket().answer({ permissionMode: 'accept-edits' }, frame?.id)
    await accepted
    expect(session.state.permissionMode).toBe('accept-edits')
    expect(session.modeNotice, 'the success closes the refusal').toBe(null)
  })
})

describe('StatusBar mode select on refusal (ccweb-parity-014)', () => {
  it('re-pins the select to the state mode the pick did not move', () => {
    const wrapper = mount(StatusBar, { props: { state: createState('s1'), contextPct: null, connection: 'connected' } })
    const select = wrapper.find('[data-testid="mode-select"]')
    return select.setValue('bypass-permissions').then(async () => {
      expect(wrapper.emitted('setMode')?.[0]).toEqual(['bypass-permissions'])
      // The C-WEB-1.b pending-pick law: the bound :value never moved, so the
      // handler pulls the DOM back — the element may not advertise a mode
      // the session does not run.
      expect((select.element as HTMLSelectElement).value).toBe('default')
      // And with no state move (the refusal shape) it stays there.
      await flushPromises()
      expect((select.element as HTMLSelectElement).value).toBe('default')
    })
  })

  it('renders the standing refusal notice beside the select', () => {
    const wrapper = mount(StatusBar, {
      props: {
        state: createState('s1'),
        contextPct: null,
        connection: 'connected',
        modeNotice: 'bypass-permissions answers every permission question without asking; this server was not started with --allow-bypass, so the mode stays refused.',
      },
    })
    const notice = wrapper.find('[data-testid="mode-refused-notice"]')
    expect(notice.exists()).toBe(true)
    expect(notice.text()).toContain('--allow-bypass')
    expect(notice.attributes('role')).toBe('alert')
  })

  it('carries no notice span while none stands', () => {
    const wrapper = mount(StatusBar, { props: { state: createState('s1'), contextPct: null, connection: 'connected' } })
    expect(wrapper.find('[data-testid="mode-refused-notice"]').exists()).toBe(false)
  })
})
