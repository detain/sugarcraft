import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { BackgroundSession, Events } from '../../protocol/generated'
import { useConnectionStore } from '../connection'
import { describe, type Delivery } from '../session'

export interface BackgroundOutput {
  text: string
  offset: number
  total: number
  loading: boolean
  error: string | null
}

/** Bytes of a background session's output the panel keeps (the tail). */
const OUTPUT_KEEP = 262_144

export const SETTLED = ['completed', 'failed', 'stopped', 'timed_out'] as const

export function isSettled(session: BackgroundSession): boolean {
  return (SETTLED as readonly string[]).includes(session.status)
}

/**
 * The background (`/bg`) sessions of the project on screen: `bg.list` on every
 * handshake and whenever the session shown changes, then the server-scope
 * `bg.started` / `bg.status` / `bg.completed` events. Those come from every
 * project the server hosts and do not say which, so an event changes a row
 * this list has, and one about a session it has not makes it ask again. Output
 * is read on demand (`bg.output`, from an offset); a settled session's answer
 * can be sent into a session (`bg.inject`).
 */
export const useBackgroundStore = defineStore('background', () => {
  const connection = useConnectionStore()
  const byId = ref<Record<string, BackgroundSession>>({})
  const outputs = ref<Record<string, BackgroundOutput>>({})
  const error = ref<string | null>(null)
  /** The session on screen, whose project is meant; null is the server's own. */
  const sessionId = ref<string | null>(null)
  // The newest list asked for; a slow answer for the project left behind is dropped.
  let asked = 0
  /** Whether finished runs of the session shown give their result to its agent; null until known. */
  const autoDeliver = ref<boolean | null>(null)
  let asking = false
  let again = false

  const items = computed(() => Object.values(byId.value).sort((a, b) => b.createdAt.localeCompare(a.createdAt) || a.bgId.localeCompare(b.bgId)))
  const running = computed(() => items.value.filter((session) => !isSettled(session)).length)

  function put(session: BackgroundSession): void {
    byId.value = { ...byId.value, [session.bgId]: { ...byId.value[session.bgId], ...session } }
  }

  function named(): { sessionId?: string } {
    return sessionId.value === null ? {} : { sessionId: sessionId.value }
  }

  /** Show the background work of $id's project; what another project's list held goes at once. */
  async function show(id: string | null): Promise<void> {
    if (id === sessionId.value) return
    sessionId.value = id
    byId.value = {}
    outputs.value = {}
    autoDeliver.value = null
    error.value = null
    if (connection.hello !== null) await load()
  }

  async function load(): Promise<void> {
    const mine = ++asked
    asking = true
    again = false
    try {
      const result = await connection.request('bg.list', named())
      if (mine !== asked) return
      const next: Record<string, BackgroundSession> = {}
      for (const session of result.items) next[session.bgId] = session
      byId.value = next
      error.value = null
    } catch (failure) {
      if (mine === asked) error.value = describe(failure)
    } finally {
      if (mine === asked) {
        asking = false
        if (again) void load()
      }
    }
  }

  /** Ask again because of an event; many at once are one question more. */
  function reload(): void {
    if (asking) again = true
    else void load()
  }

  function output(bgId: string): BackgroundOutput {
    return outputs.value[bgId] ?? { text: '', offset: 0, total: 0, loading: false, error: null }
  }

  /** Read what $bgId has written past what this panel holds. */
  async function loadOutput(bgId: string): Promise<void> {
    const current = output(bgId)
    if (current.loading) return
    const mine = sessionId.value
    outputs.value = { ...outputs.value, [bgId]: { ...current, loading: true } }
    let next: BackgroundOutput = { ...current, loading: false, error: null }
    try {
      for (let page = 0; page < 8; page++) {
        const result = await connection.request('bg.output', { ...named(), bgId, offset: next.offset })
        const text = next.text + result.text
        next = { ...next, text: text.length > OUTPUT_KEEP ? text.slice(text.length - OUTPUT_KEEP) : text, offset: result.offset + new TextEncoder().encode(result.text).length, total: result.total }
        if (result.text === '' || next.offset >= result.total) break
      }
    } catch (failure) {
      next = { ...next, error: describe(failure) }
    }
    if (mine === sessionId.value) outputs.value = { ...outputs.value, [bgId]: next }
  }

  async function spawn(task: string, agent?: string): Promise<BackgroundSession> {
    const mine = sessionId.value
    const session = await connection.request('bg.spawn', { ...named(), task, ...(agent ? { agent } : {}) })
    if (mine === sessionId.value) put(session)
    return session
  }

  async function stop(bgId: string): Promise<void> {
    await connection.request('bg.stop', { ...named(), bgId })
  }

  async function inject(bgId: string, sessionId: string, delivery: Delivery = 'queue'): Promise<void> {
    await connection.request('bg.inject', { bgId, sessionId, delivery })
  }

  /** Read whether $id's agent gets results on its own, or set it. A refusal is thrown. */
  async function deliverOnItsOwn(id: string, enabled?: boolean): Promise<void> {
    const answer = await connection.request('bg.autoDeliver', enabled === undefined ? { sessionId: id } : { sessionId: id, enabled })
    if (answer.sessionId === sessionId.value) autoDeliver.value = answer.enabled
  }

  /** Whether the session shown started $session. */
  function isOwn(session: BackgroundSession): boolean {
    return sessionId.value !== null && (session.tags?.includes(`parent:${sessionId.value}`) ?? false)
  }

  connection.onHello(() => {
    void load()
  })

  connection.onEvent((envelope) => {
    if (!['bg.started', 'bg.status', 'bg.completed'].includes(envelope.type)) return
    const data = envelope.data as unknown as Events['bg.started'] | Events['bg.status']
    const current = byId.value[data.bgId]
    if (current === undefined) reload()
    else put({ ...current, ...(data as Partial<BackgroundSession>) })
  })

  return { byId, items, running, outputs, error, sessionId, show, load, output, loadOutput, spawn, stop, inject, autoDeliver, deliverOnItsOwn, isOwn }
})
