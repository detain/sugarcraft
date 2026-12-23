import { randomKey } from '../protocol/client'
import type { EventEnvelope, MethodResult } from '../protocol/generated'
import { isIncognito, onIncognito } from './incognito'
import { onKeyErased, readJson, removeJson, writeJson } from './storage'

/** One message this browser sent, from before it goes out until the conversation has it. */
export interface SentMessage {
  /** Its idempotencyKey: what the server is asked for it by. */
  key: string
  sessionId: string
  text: string
  /** What stood in the session's message box when it was sent; null when it was sent from somewhere else. */
  box: string | null
  /** Whether pictures or documents went with it: those are not kept here. */
  files: boolean
  /** When it was sent, by this browser's clock. */
  at: number
  /** Set once the server took it, which emptied the box: its id in the queue, or its key when it is not in there. */
  taken?: string
}

const KEY = 'sends'
const LIMIT = 50
/** As much of a text as a stored draft holds (`DRAFT_MAX_PERSISTED_CHARS`). */
const MAX_CHARS = 16 * 1024
/** The server forgets a key after seven days, and then knows nothing either way. */
const ANSWERABLE_MS = 6 * 24 * 60 * 60 * 1000
/** One of a session nobody opened for this long goes: the session may have been deleted where no page saw it. */
const KEPT_MS = 5 * ANSWERABLE_MS
/** How long another tab may take to say that a message is on its way from there. */
const TABS_ANSWER_MS = 300

/**
 * What this page sent itself. What is stored outlives it: a page that was
 * loaded anew finds there what the one before was still waiting to hear about.
 */
const mine = new Map<string, { message: SentMessage; stored: boolean }>()
/** The pictures and documents that went with them, as the composer holds them. */
const rode = new Map<string, readonly object[]>()
/** The ones whose request is out, and those the code that sent them is asking the server about. */
const open = new Map<string, 'sending' | 'asking'>()

onKeyErased(KEY, () => {
  mine.clear()
  rode.clear()
})

function stored(): Record<string, SentMessage> {
  const value = readJson<unknown>(KEY, {})
  return value !== null && typeof value === 'object' && !Array.isArray(value) ? value as Record<string, SentMessage> : {}
}

/** What was sent to an incognito session goes with the page. */
onIncognito((sessionId) => {
  for (const message of of(sessionId)) {
    unstore(message.key)
    mine.set(message.key, { message, stored: false })
  }
})

/** False when this browser stores nothing; an incognito session's message is not meant to be stored. */
function keep(message: SentMessage): boolean {
  if (isIncognito(message.sessionId)) {
    mine.set(message.key, { message, stored: false })
    return true
  }
  const all = stored()
  all[message.key] = { ...message, text: message.text.slice(0, MAX_CHARS), box: message.box?.slice(0, MAX_CHARS) ?? null }
  for (const [key, { at }] of Object.entries(all)) if (Date.now() - at > KEPT_MS) delete all[key]
  for (const key of Object.keys(all).slice(0, -LIMIT)) delete all[key]
  const written = writeJson(KEY, all)
  mine.set(message.key, { message, stored: written })
  return written
}

/** The one under $key, unless it is settled by now, here or in another tab. */
function find(key: string, all = stored()): SentMessage | undefined {
  const own = mine.get(key)
  const there = all[key]
  if (own?.stored === true && there === undefined) mine.delete(key)
  return own?.stored === false ? own.message : there === undefined ? undefined : own?.message ?? there
}

function unstore(key: string): void {
  const all = stored()
  if (all[key] === undefined) return
  delete all[key]
  if (Object.keys(all).length === 0) removeJson(KEY)
  else writeJson(KEY, all)
}

function of(sessionId: string): SentMessage[] {
  const all = stored()
  return [...new Set([...Object.keys(all), ...mine.keys()])].map((key) => find(key, all)).filter((message) => message?.sessionId === sessionId) as SentMessage[]
}

let tabs: BroadcastChannel | null | undefined

/** The line to this browser's other tabs; null where there is none. */
function otherTabs(): BroadcastChannel | null {
  if (tabs !== undefined) return tabs
  try {
    tabs = new BroadcastChannel('candy-code-web/sends')
    tabs.addEventListener('message', ({ data }: MessageEvent<{ ask?: string; keys?: string[] }>) => {
      if (typeof data?.ask !== 'string' || !Array.isArray(data.keys)) return
      const keys = data.keys.filter((key) => open.get(key) === 'sending')
      if (keys.length > 0) tabs?.postMessage({ answer: data.ask, keys })
    })
  } catch {
    tabs = null
  }
  return tabs
}

export const sentMessages = {
  /**
   * About to go out: stored first, so that a page that goes away meanwhile is
   * not the only one that knew. False when this browser stores nothing.
   */
  begin(message: Omit<SentMessage, 'at' | 'taken' | 'files'>, files: readonly object[] = []): boolean {
    otherTabs()
    open.set(message.key, 'sending')
    if (files.length > 0) rode.set(message.key, files)
    return keep({ ...message, files: files.length > 0, at: Date.now() })
  },

  /** The pictures and documents this page sent under $key. */
  filesOf(key: string): readonly object[] {
    return rode.get(key) ?? []
  },

  /** No answer came, so its sender asks for it. */
  asking(key: string): void {
    open.set(key, 'asking')
  },

  /** Its sender is done with it; one nobody could be asked about stays. */
  released(key: string): void {
    open.delete(key)
  },

  /** The server has it, and it waits for its turn in the server's memory alone: a server that goes away takes it along. */
  taken(key: string, queueId = key): void {
    const message = find(key)
    if (message !== undefined) keep({ ...message, taken: queueId })
  },

  /** What became of it is known. */
  drop(key: string): void {
    mine.delete(key)
    rode.delete(key)
    unstore(key)
  },

  /** $sessionId is gone, and what was sent to it with it. */
  forget(sessionId: string): void {
    for (const { key } of of(sessionId)) this.drop(key)
  },

  admitted(key: string, result: MethodResult<'session.send'>): void {
    if (result.admitted === 'pending' || result.queueId !== undefined) this.taken(key, result.queueId)
    else this.drop(key)
  },

  /** One taken out of the queue by hand is wanted no more; one that went out is in the transcript when its turn starts. */
  hear(sessionId: string, envelope: EventEnvelope): void {
    if (envelope.type === 'turn.dequeued') {
      for (const message of of(sessionId)) {
        if (message.taken !== String(envelope.data.queueId)) continue
        if (envelope.data.reason === 'sent') this.taken(message.key)
        else this.drop(message.key)
      }
    } else if (envelope.type === 'turn.started') {
      for (const message of of(sessionId)) if (message.taken === message.key) this.drop(message.key)
    }
  },

  /** Those of $sessionId nobody in this page is asking the server about, oldest first. */
  left(sessionId: string): SentMessage[] {
    return of(sessionId).filter(({ key }) => !open.has(key)).sort((a, b) => a.at - b.at)
  },

  stands(key: string): boolean {
    return find(key) !== undefined
  },

  /** Whether the server can still say if it has $message. */
  answerable(message: SentMessage): boolean {
    return Date.now() - message.at < ANSWERABLE_MS
  },

  /** Which of $messages another tab is sending right now: the server may get those yet. */
  async underWayElsewhere(messages: SentMessage[]): Promise<Set<string>> {
    const keys = messages.map(({ key }) => key).filter((key) => !mine.has(key))
    const channel = keys.length > 0 ? otherTabs() : null
    if (channel === null) return new Set()
    const ask = randomKey()
    const claimed = new Set<string>()
    const listen = ({ data }: MessageEvent<{ answer?: string; keys?: string[] }>): void => {
      if (data?.answer === ask) for (const key of data.keys ?? []) claimed.add(key)
    }
    channel.addEventListener('message', listen)
    channel.postMessage({ ask, keys })
    await new Promise((resolve) => setTimeout(resolve, TABS_ANSWER_MS))
    channel.removeEventListener('message', listen)
    return claimed
  },
}
