<script setup lang="ts">
import { onMounted, onUpdated, ref } from 'vue'
import { highlightIn } from '../lib/highlight'
import { t } from '../lib/i18n'

/** A piece of rendered Markdown, colored and with a copy button per code block. */
// Sanitised (DOMPurify, lib/markdown.ts) before it reaches v-html.
defineProps<{ html: string }>()
const root = ref<HTMLElement | null>(null)

// The coloring module rides the eager chunk (DiffView pulls it in at load),
// so this is a synchronous walk that no-ops when nothing matches. The old
// dynamic import() was vite-flagged INEFFECTIVE_DYNAMIC_IMPORT: it never
// moved the module into its own chunk (B-78).
function color(): void {
  const element = root.value
  if (element === null) return
  highlightIn(element)
}

/**
 * C-TUI-3.b: one copy button per fenced block. The buttons cannot ride the
 * sanitised HTML — DOMPurify's FORBID_TAGS drops `button` (the injection
 * surface is exactly the point of that list) — so this pass appends real DOM
 * nodes after each v-html render, skipping blocks that already carry one.
 * The clipboard needs a secure context (the notifications precedent,
 * `stores/settings.ts`), so outside one no buttons appear at all. The text
 * is read from the code element at click time: a tokenised block's
 * textContent is unchanged by the coloring pass, and an edit that lands
 * between paint and click copies what is on screen.
 *
 * The walk keys on each `pre`, not on the `.code-block` wrapper: sanitising
 * a fragment whose first element is the wrapper drops the wrapper but keeps
 * its children under some DOM implementations (happy-dom under vitest,
 * reproducibly), so a wrapper-keyed pass would silently decorate nothing in
 * those tests. In a browser the wrapper survives and `closest()` returns it,
 * so the button lands on the block box — which (CW-UX-23) lays it out as a
 * flex column member BELOW the horizontally scrollable `pre`, never floated
 * over its code.
 */
function decorate(): void {
  const element = root.value
  if (element === null) return
  if (typeof window !== 'undefined' && window.isSecureContext === false) return
  for (const pre of Array.from(element.querySelectorAll<HTMLElement>('pre'))) {
    const code = pre.querySelector('code')
    if (code === null) continue
    const block = pre.closest<HTMLElement>('.code-block') ?? pre
    if (block.querySelector('.code-copy') !== null) continue
    const button = document.createElement('button')
    button.type = 'button'
    button.className = 'code-copy'
    button.setAttribute('data-testid', 'copy-code-block')
    button.textContent = t('web.transcript.copy_idle')
    button.title = t('web.transcript.copy_code_title')
    button.addEventListener('click', () => {
      const text = (code.textContent ?? '').replace(/\n$/, '')
      if (typeof navigator === 'undefined' || !navigator.clipboard) {
        button.textContent = t('web.transcript.copy_failed')
        return
      }
      navigator.clipboard.writeText(text).then(
        () => { button.textContent = t('web.transcript.copy_copied') },
        () => { button.textContent = t('web.transcript.copy_failed') },
      )
    })
    block.appendChild(button)
  }
}

function paint(): void {
  color()
  decorate()
}

onMounted(paint)
onUpdated(paint)
</script>

<template>
  <!-- eslint-disable-next-line vue/no-v-html -->
  <div ref="root" v-html="html" />
</template>
