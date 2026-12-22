<script setup lang="ts">
import { nextTick, onBeforeUnmount, ref, watch } from 'vue'
import MessageMarkdown from './MessageMarkdown.vue'

/**
 * The reply while it streams, drawn as the Markdown its finished row will be,
 * so nothing reflows when it lands. Tokens arrive far more often than a reader
 * can follow, so it is redrawn at most every PAINT_MS, always ending on the
 * newest text, and only from the block being written on. Such a block can be
 * long (a file in a code fence), so a redraw that takes longer than PAINT_MS
 * is followed by as long a pause: the page keeps half its time for typing and
 * the Stop button. A code block still being written needs no help: the parser
 * runs an unclosed fence to the end of the text.
 *
 * Nothing here is a live region (ISS-108): a polite one fed every delta spams
 * screen readers. The view announces the finished reply once.
 */
const PAINT_MS = 100

const props = defineProps<{ text: string; gap?: boolean; tail?: number }>()
const shown = ref(props.text)
let timer: ReturnType<typeof setTimeout> | null = null
let painting = false
let gone = false
let pause = PAINT_MS
let paintedAt = Date.now()

async function paint(): Promise<void> {
  timer = null
  painting = true
  const began = Date.now()
  shown.value = props.text
  await nextTick()
  painting = false
  // Counted from the end of the redraw: from its start, a slow one would be
  // followed by the next at once.
  paintedAt = Date.now()
  pause = Math.max(PAINT_MS, paintedAt - began)
  schedule()
}

function schedule(): void {
  if (timer !== null || painting || gone || props.text === shown.value) return
  const wait = pause - (Date.now() - paintedAt)
  // A clock set back would otherwise ask for a wait of any length.
  if (wait <= 0 || wait > pause) void paint()
  else timer = setTimeout(() => void paint(), wait)
}

watch(() => props.text, schedule)
onBeforeUnmount(() => {
  gone = true
  if (timer !== null) clearTimeout(timer)
})
</script>

<template>
  <div class="live" data-testid="live-reply">
    <p v-if="gap" class="gap">…</p>
    <MessageMarkdown :text="shown" :tail="tail" live />
  </div>
</template>

<style scoped>
.live {
  padding: 0.35rem 0;
}
.gap {
  margin: 0;
  color: var(--muted);
}
</style>
