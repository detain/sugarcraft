<script setup lang="ts">
import { computed, ref } from 'vue'
import { ago } from '../lib/format'
import { t } from '../lib/i18n'
import type { RecentDirectory } from '../stores/newSession'

/**
 * The directory picker's "Recent directories": where sessions ran lately, from
 * the server's session database (`workspace.recent`), so it is the same in
 * every browser. Choosing one shows it in the listing below and starts nothing;
 * the picker's own button does that. One tab stop; ↑/↓ move inside it.
 */
const props = defineProps<{ items: RecentDirectory[]; current: string | null }>()
const emit = defineEmits<{ go: [path: string] }>()

const focused = ref(0)
const rows = ref<HTMLButtonElement[]>([])
const stop = computed(() => Math.min(focused.value, props.items.length - 1))

/** What is wrong with $item's directory; null when it is there. One that did not answer (`exists` null) can be tried again. */
function trouble(item: RecentDirectory): string | null {
  if (item.exists === null) return t('web.composer.picker_slow')
  return item.exists ? null : t('web.composer.picker_missing')
}

function choose(item: RecentDirectory): void {
  if (item.exists !== false) emit('go', item.root)
}

function onKey(event: KeyboardEvent): void {
  const step = event.key === 'ArrowDown' ? 1 : event.key === 'ArrowUp' ? -1 : 0
  if (step === 0) return
  event.preventDefault()
  focused.value = Math.max(0, Math.min(props.items.length - 1, stop.value + step))
  rows.value[focused.value]?.focus()
}
</script>

<template>
  <section class="recents" aria-labelledby="picker-recent-title" data-testid="picker-recents">
    <h3 id="picker-recent-title">{{ t('web.composer.picker_recent') }}</h3>
    <ul @keydown="onKey">
      <li v-for="(item, i) in items" :key="item.root">
        <button
          ref="rows"
          type="button"
          :tabindex="i === stop ? 0 : -1"
          :aria-disabled="item.exists === false ? 'true' : undefined"
          :aria-current="item.root === current ? 'location' : undefined"
          :title="trouble(item) === null ? item.root : `${item.root}: ${trouble(item)}`"
          data-testid="picker-recent"
          :data-root="item.root"
          @focus="focused = i"
          @click="choose(item)"
        >
          <span class="name">{{ item.name }}</span>
          <span class="full">{{ trouble(item) ?? item.root }}</span>
          <span class="when">{{ ago(item.lastUsedAt) }}</span>
        </button>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.recents {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  min-height: 0;
  max-height: 30%;
}
h3 {
  margin: 0;
  font-size: 0.8125rem;
  color: var(--muted);
}
ul {
  list-style: none;
  margin: 0;
  padding: 0;
  overflow-y: auto;
}
button {
  display: flex;
  align-items: baseline;
  gap: 0.5rem;
  width: 100%;
  padding: 0.3rem 0.5rem;
  border: 0;
  border-radius: 6px;
  background: none;
  color: var(--text);
  text-align: left;
  min-width: 0;
}
button:hover,
button[aria-current] {
  background: var(--bg);
}
button[aria-disabled] {
  color: var(--muted);
  cursor: default;
}
.name {
  font-family: var(--mono);
  white-space: nowrap;
}
button[aria-disabled] .name {
  text-decoration: line-through;
}
.full {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--muted);
  font-size: 0.8125rem;
}
.when {
  color: var(--muted);
  font-size: 0.75rem;
  white-space: nowrap;
}
@media (pointer: coarse) {
  button {
    min-height: 44px;
    align-items: center;
  }
}
/* UX-12: narrow — the listing below needs the room. */
@media (max-width: 600px) {
  .recents {
    max-height: none;
  }
  li:nth-child(n + 5) {
    display: none;
  }
}
</style>
