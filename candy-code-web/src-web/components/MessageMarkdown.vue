<script setup lang="ts">
import { computed } from 'vue'
import { LiveMarkdown, type LiveBlock } from '../lib/liveMarkdown'
import { renderMarkdown } from '../lib/markdown'
import MarkdownHtml from './MarkdownHtml.vue'

/**
 * Markdown text. With `live` it is still growing: its finished blocks stay in
 * the page as they are, with what the reader selected or scrolled in them.
 * `tail` then draws the last blocks only, as many as hold that many characters.
 */
const props = defineProps<{ text: string; live?: boolean; tail?: number }>()

const html = computed(() => props.live ? '' : renderMarkdown(props.text))
const renderer = new LiveMarkdown()
const blocks = computed(() => props.live ? last(renderer.update(props.text), props.tail) : [])

function last(all: LiveBlock[], chars: number | undefined): LiveBlock[] {
  if (chars === undefined) return all
  let from = all.length
  for (let held = 0; from > 0 && held < chars; from--) held += all[from - 1]?.chars ?? 0
  return all.slice(from)
}
</script>

<template>
  <div v-if="live" class="markdown">
    <MarkdownHtml v-for="block in blocks" :key="block.id" class="block" :html="block.html" />
  </div>
  <MarkdownHtml v-else class="markdown" :html="html" />
</template>

<style scoped>
.markdown {
  line-height: 1.55;
  overflow-wrap: anywhere;
}
.markdown :deep(p) {
  margin: 0 0 0.6rem;
}
.markdown :deep(p:last-child) {
  margin-bottom: 0;
}
/* A live reply's blocks are laid out as if they had no element of their own. */
.block {
  display: contents;
}
.block:not(:last-child) > :deep(p:last-child) {
  margin-bottom: 0.6rem;
}
.markdown :deep(blockquote) {
  margin: 0 0 0.6rem;
  padding: 0.1rem 0 0.1rem 0.75rem;
  border-left: 3px solid var(--line);
  color: var(--muted);
}
.markdown :deep(code) {
  font-family: var(--mono);
  font-size: 0.875em;
  background: var(--panel);
  padding: 0.1rem 0.3rem;
  border-radius: 4px;
}
.markdown :deep(.code-block) {
  position: relative;
  /* CW-UX-23: a flex column, so the injected copy button flows UNDER the
     scrollable pre instead of floating over its code. */
  display: flex;
  flex-direction: column;
  margin: 0 0 0.6rem;
}
.markdown :deep(.code-lang) {
  position: absolute;
  top: 0.25rem;
  right: 0.5rem;
  font-size: 0.75rem;
  color: var(--muted);
}
.markdown :deep(.code-copy) {
  /* CW-UX-23: static flow member of the block, pinned to its end edge —
     formerly absolute over the pre, where it occluded the last code lines. */
  position: static;
  align-self: flex-end;
  margin: 0.3rem 0 0;
  padding: 0.05rem 0.45rem;
  font-size: 0.75rem;
  color: var(--muted);
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: 4px;
}
.markdown :deep(pre) {
  margin: 0;
  padding: 0.75rem;
  overflow-x: auto;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: 6px;
}
.markdown :deep(pre code) {
  background: none;
  padding: 0;
}
.markdown :deep(.hl-comment) {
  color: var(--muted);
  font-style: italic;
}
.markdown :deep(.hl-string) {
  color: var(--ok);
}
.markdown :deep(.hl-number),
.markdown :deep(.hl-literal) {
  color: var(--warn);
}
.markdown :deep(.hl-keyword),
.markdown :deep(.hl-tag) {
  color: var(--accent);
}
.markdown :deep(.hl-variable),
.markdown :deep(.hl-attr),
.markdown :deep(.hl-key) {
  color: var(--error);
}
.markdown :deep(.hl-meta) {
  color: var(--muted);
}
.markdown :deep(.hl-add) {
  background: var(--diff-add);
}
.markdown :deep(.hl-del) {
  background: var(--diff-del);
}
.markdown :deep(a) {
  color: var(--accent);
}
.markdown :deep(table) {
  border-collapse: collapse;
  margin: 0 0 0.6rem;
}
.markdown :deep(th),
.markdown :deep(td) {
  border: 1px solid var(--line);
  padding: 0.25rem 0.5rem;
}
</style>
