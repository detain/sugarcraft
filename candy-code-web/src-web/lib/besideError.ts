/** $notice without what $error says already: the two stand below each other, and a sentence is on the page once. */
export function besideError(notice: string | null, error: string | null): string | null {
  if (notice === null || !error || !notice.includes(error)) return notice
  return notice.split(error).map((part) => part.trim()).filter(Boolean).join(' ') || null
}
