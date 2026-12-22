import type { EventEnvelope } from '../../protocol/generated'

/**
 * What a `bg.started` or `bg.completed` event is about: the session that
 * started the background run (null for one no conversation did) and whether it
 * is a workflow. Null for every other event.
 */
export function backgroundRunOf(envelope: EventEnvelope): { parent: string | null; workflow: boolean } | null {
  if (envelope.type !== 'bg.started' && envelope.type !== 'bg.completed') return null
  const tags = envelope.data.tags ?? []
  return {
    parent: tags.find((tag) => tag.startsWith('parent:'))?.slice('parent:'.length) ?? null,
    workflow: tags.includes('workflow'),
  }
}
