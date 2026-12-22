/**
 * What stays in the field once $sent of it was taken: everything typed since,
 * after the prompt a rewind handed back ($restored), if it did. The field held
 * $sent all the while, so what came after it is told apart by it; a text that
 * was changed in other ways is kept as it stands.
 */
export function unsentText(now: string, sent: string, restored = ''): string {
  const since = now.startsWith(sent) ? now.slice(sent.length) : now
  if (since.trim() === '') return restored
  return restored === '' ? since : `${restored}\n${since}`
}
