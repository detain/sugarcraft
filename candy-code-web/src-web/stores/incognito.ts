/**
 * The incognito sessions this page has seen. What is typed into one is kept in
 * this page alone: the prompt history, the drafts and the sent messages ask
 * here before they write to the browser's storage.
 */
const known = new Set<string>()
const listeners = new Set<(sessionId: string) => void>()

export function isIncognito(sessionId: string): boolean {
  return known.has(sessionId)
}

/** What a page stored before it knew is the listeners' to take back. */
export function markIncognito(sessionId: string): void {
  if (known.has(sessionId)) return
  known.add(sessionId)
  for (const listener of listeners) listener(sessionId)
}

export function onIncognito(listener: (sessionId: string) => void): void {
  listeners.add(listener)
}
