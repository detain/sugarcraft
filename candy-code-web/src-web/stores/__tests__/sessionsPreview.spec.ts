import { createPinia, setActivePinia } from 'pinia'
import { expect, it } from 'vitest'
import { flush } from '../../__tests__/fakes'
import { Wire } from '../agents/__tests__/harness'
import { useSessionsStore } from '../sessions'

it('previews the last prompt, not a command or what a shell command printed', async () => {
  setActivePinia(createPinia())
  const wire = new Wire()
  await wire.connect(() => useSessionsStore())
  await wire.answer('session.list', { items: [{ id: 's1', name: null, status: 'idle', open: true, updatedAt: '2026-12-01 10:00:00' }], nextCursor: null })

  wire.event('s1', 'message.created', { messageId: 'm1', role: 'user', kind: 'user', content: 'fix the login', checkpoint: true })
  wire.event('s1', 'message.created', { messageId: 'm2', role: 'user', kind: 'user', content: '/status', uiOnly: true })
  wire.event('s1', 'message.created', { messageId: 'm3', role: 'user', kind: 'user', content: '$ ls\nREADME.md' })
  await flush()

  expect(useSessionsStore().byId.s1?.preview).toBe('fix the login')
})
