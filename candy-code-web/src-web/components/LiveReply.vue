<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import MessageMarkdown from './MessageMarkdown.vue'

/**
 * The reply while it streams, drawn as the Markdown its finished row will be,
 * so nothing reflows when it lands. A token arrives far more often than a
 * reader can follow and each redraw parses the whole text again, so it is
 * redrawn at most every PAINT_MS, always ending on the newest text. A code
 * block still being written needs no help: the parser runs an unclosed fence
 * to the end of the text.
 *
 * Nothing here is a live region (ISS-108): a polite one fed every delta spams
 * screen readers. The view announces the finished reply once.
 */
const PAINT_MS = 100

const props = defineProps<{ text: string; gap?: boolean }>()
const shown = ref(props.text)
let timer: ReturnType<typeof setTimeout> | null = null
let paintedAt = Date.now()

function paint(): void {
  timer = null
  paintedAt = Date.now()
  shown.value = props.text
}

watch(() => props.text, () => {
  if (timer !== null) return
  const wait = PAINT_MS - (Date.now() - paintedAt)
  // A clock set back would otherwise ask for a wait of any length.
  if (wait <= 0 || wait > PAINT_MS) paint()
  else timer = setTimeout(paint, wait)
})
onBeforeUnmount(() => {
  if (timer !== null) clearTimeout(timer)
})
</script>

<template>
  <div class="live" data-testid="live-reply">
    <p v-if="gap" class="gap">…</p>
    <MessageMarkdown :text="shown" />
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
