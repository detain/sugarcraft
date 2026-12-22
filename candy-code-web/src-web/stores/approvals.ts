import { defineStore } from 'pinia'
import { computed, ref, watch } from 'vue'
import type { Events, PendingAsk } from '../protocol/generated'
import { ProtocolError } from '../protocol/jsonrpc'
import { respondNotice } from '../lib/respondNotice'
import { useConnectionStore } from './connection'
import { useDraftsStore } from './drafts'

export type SessionAsk = PendingAsk & { sessionId: string }
export type Reply = 'once' | 'always' | 'reject'

/** One session's open questions, for the drawer. */
export interface SessionAsks {
  sessionId: string
  asks: SessionAsk[]
}

/**
 * Every open permission question across the server's open sessions — the
 * approvals drawer, the badge counts in the sidebar and tabs, and the tab
 * title (Appendix O §7.4 "attention model").
 *
 * The server tells every client of a question the moment it is put, in any
 * session, followed or not (`permission.asked`), and of its answer or
 * cancellation (`permission.settled`); a followed session's own
 * `permission.requested` / `resolved` say the same and are idempotent with
 * them by `askId`. `permission.pending` seeds the set on every handshake and
 * re-reads it on every `server.tick` — a backstop for anything a dropped
 * socket missed, no longer how a question first shows.
 *
 * Ageing out is the one exit that fires no event: the server decides expiry
 * at consume time — no timer (E646) — so an idle question that ages out of
 * its 30-minute window keeps counting in the badge until the very next
 * `server.tick` read retires it, because `permission.pending` never presents
 * an aged row. That is the whole lag, and it self-heals on that tick. Answer
 * the stale card instead and the server settles it as an expired rejection
 * itself, so the `permission.settled` broadcast removes it the same tick; a
 * `respond()` that races the stamp and lands `ask_expired` is refused, but
 * that same broadcast is already on the wire for it.
 */
export const useApprovalsStore = defineStore('approvals', () => {
  const connection = useConnectionStore()
  const byAsk = ref<Record<string, SessionAsk>>({})
  const order = ref<string[]>([])
  const listeners = new Set<(ask: SessionAsk) => void>()

  /** Oldest first: the question that has waited longest leads. */
  const all = computed(() => order.value.map((id) => byAsk.value[id]).filter((ask): ask is SessionAsk => ask !== undefined))
  const total = computed(() => all.value.length)
  const bySession = computed<SessionAsks[]>(() => {
    const groups = new Map<string, SessionAsk[]>()
    for (const ask of all.value) {
      const group = groups.get(ask.sessionId)
      if (group) group.push(ask)
      else groups.set(ask.sessionId, [ask])
    }
    return [...groups].map(([sessionId, asks]) => ({ sessionId, asks }))
  })

  function forSession(sessionId: string): SessionAsk[] {
    return all.value.filter((ask) => ask.sessionId === sessionId)
  }

  function countFor(sessionId: string): number {
    return forSession(sessionId).length
  }

  function add(ask: SessionAsk): void {
    const isNew = byAsk.value[ask.askId] === undefined
    byAsk.value = { ...byAsk.value, [ask.askId]: ask }
    if (isNew) {
      order.value = [...order.value, ask.askId]
      for (const listener of listeners) listener(ask)
    }
  }

  // What was typed under a question goes with the question.
  watch(byAsk, (now, before) => {
    for (const askId of Object.keys(before)) if (now[askId] === undefined) useDraftsStore().drop(`ask:${askId}`)
  })

  function remove(askId: string): void {
    if (byAsk.value[askId] === undefined) return
    const next = { ...byAsk.value }
    delete next[askId]
    byAsk.value = next
    order.value = order.value.filter((id) => id !== askId)
  }

  async function refresh(): Promise<void> {
    const before = byAsk.value
    try {
      const result = await connection.request('permission.pending', {})
      const next: Record<string, SessionAsk> = {}
      for (const item of result.items as SessionAsk[]) {
        if (typeof item.sessionId === 'string') next[item.askId] = item
      }
      // CW-DBA-12: a permission.asked that landed while this read was in
      // flight (its own row notified on arrival) must not blink out under
      // the older answer — the before-keys law, same as the sessions
      // index: rows that appeared during the request survive, pre-existing
      // rows the server omits are retired.
      const current = byAsk.value
      const merged = { ...next }
      for (const [askId, row] of Object.entries(current)) {
        if (next[askId] === undefined && before[askId] === undefined) merged[askId] = row
      }
      const fresh = Object.values(merged).filter((ask) => current[ask.askId] === undefined)
      byAsk.value = merged
      order.value = [...order.value.filter((id) => merged[id] !== undefined), ...fresh.map((ask) => ask.askId)]
      for (const ask of fresh) for (const listener of listeners) listener(ask)
    } catch {
      // keep what is known; the next tick retries
    }
  }

  /**
   * Answer $ask from anywhere (the drawer). An `already_resolved` or
   * `ask_not_found` refusal means another client won or the turn ended: the
   * question is gone either way, so it leaves the drawer. Resolves with the
   * server's persistence verdict for the answer — the sentence naming where
   * the always-allow patterns were saved, or why they were not — so the
   * surface that asked can announce it; null when there was nothing to say.
   */
  async function respond(ask: SessionAsk, reply: Reply, options: { cascade?: boolean; note?: string; remember?: 'session' | 'project' | 'user' } = {}): Promise<string | null> {
    try {
      // A question relayed from a background run names its asking; the
      // server refuses an answer that does not echo it.
      const token = ask.askToken !== undefined ? { askToken: ask.askToken } : {}
      const result = await connection.request('permission.respond', { sessionId: ask.sessionId, askId: ask.askId, reply, ...(reply === 'reject' ? { byUser: true } : {}), ...token, ...options })
      remove(ask.askId)
      return respondNotice(result)
    } catch (failure) {
      if (failure instanceof ProtocolError && (failure.kind === 'already_resolved' || failure.kind === 'ask_not_found')) {
        remove(ask.askId)
        return null
      }
      throw failure
    }
  }

  /** Called once per newly seen question (desktop notifications hang off this). */
  function onNew(listener: (ask: SessionAsk) => void): () => void {
    listeners.add(listener)
    return () => listeners.delete(listener)
  }

  connection.onHello(() => {
    void refresh()
  })

  connection.onEvent((envelope) => {
    switch (envelope.type) {
      case 'server.tick':
        void refresh()
        break
      case 'permission.asked': {
        const data = envelope.data as unknown as Events['permission.asked']
        // WEB-3b: a project-trust prompt shares this channel but is not a
        // question for the turn — the Context panel owns it (context.trust).
        // A permission ask never carries `kind`, so its presence is the marker.
        if ('kind' in data) break
        if (typeof data.sessionId === 'string') add(data)
        break
      }
      case 'permission.settled':
        remove((envelope.data as unknown as Events['permission.settled']).askId)
        break
      case 'permission.requested':
        if (envelope.sessionId !== null) add({ ...(envelope.data as unknown as Events['permission.requested']), sessionId: envelope.sessionId })
        break
      case 'permission.resolved':
        remove((envelope.data as unknown as Events['permission.resolved']).askId)
        break
      case 'turn.completed':
        // Questions still open when a turn ends are resolved `cancelled` by the server.
        if (envelope.sessionId !== null) for (const ask of forSession(envelope.sessionId)) remove(ask.askId)
        break
    }
  })

  return { byAsk, all, total, bySession, forSession, countFor, refresh, respond, remove, onNew }
})
