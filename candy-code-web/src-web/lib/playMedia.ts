import { ref } from 'vue'
import type { MediaRef } from '../protocol/generated'
import type { ToolItem, TranscriptItem } from '../stores/reducer'

/** The artifact asked to play: its tool card opens, and its media card loads and starts. */
export const playing = ref<string | null>(null)

function names(media: MediaRef): string[] {
  const file = (media.path.split(/[\\/]/).pop() ?? '').toLowerCase()
  return [media.artifactId.toLowerCase(), file, file.replace(/\.[^.]+$/, '')]
}

/**
 * The video `/play $name` means: by its id or file name, with or without the
 * ending, and the newest one when several match or none is named.
 */
export function findPlayable(items: readonly TranscriptItem[], name: string): { item: ToolItem; media: MediaRef } | null {
  const wanted = (name.replace(/^["']|["']$/g, '').split(/[\\/]/).pop() ?? '').toLowerCase()
  for (let i = items.length - 1; i >= 0; i--) {
    const item = items[i]
    if (item?.kind !== 'tool') continue
    for (const media of [...(item.media ?? [])].reverse()) {
      if (media.kind !== 'video' && !media.mime.startsWith('video/') && media.mime !== 'image/gif') continue
      if (wanted === '' || names(media).includes(wanted)) return { item, media }
    }
  }
  return null
}
