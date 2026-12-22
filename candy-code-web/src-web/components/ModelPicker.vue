<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { t } from '../lib/i18n'
import { useDialog } from '../lib/useDialog'
import type { MethodResult } from '../protocol/generated'
import { useConnectionStore } from '../stores/connection'
import { describe } from '../stores/session'

/**
 * The models the session can be switched to, by provider, as the server names
 * them (`models.list`). The parent v-ifs it, so mounted is open; a pick is the
 * parent's to send.
 */
const props = defineProps<{ sessionId: string }>()
const emit = defineEmits<{ pick: [row: Row]; close: [] }>()

type Row = MethodResult<'models.list'>['items'][number]

const rows = ref<Row[] | null>(null)
const error = ref<string | null>(null)
const query = ref('')
const selected = ref(0)
const input = ref<HTMLInputElement | null>(null)
const panel = ref<HTMLElement | null>(null)
const list = ref<HTMLElement | null>(null)
const dialog = useDialog({ panel, open: () => true, onClose: () => emit('close'), focusOn: () => input.value ?? undefined })

const shown = computed(() => {
  const words = query.value.toLowerCase().split(/\s+/).filter((word) => word !== '')
  return (rows.value ?? []).filter((row) => {
    const text = [row.provider, row.model, ...(row.aliases ?? [])].join(' ').toLowerCase()
    return words.every((word) => text.includes(word))
  })
})

watch(query, () => {
  selected.value = 0
})
watch(selected, (at) => {
  list.value?.querySelector(`[data-at="${at}"]`)?.scrollIntoView?.({ block: 'nearest' })
}, { flush: 'post' })

onMounted(async () => {
  try {
    rows.value = (await useConnectionStore().request('models.list', { sessionId: props.sessionId })).items
    selected.value = Math.max(0, shown.value.findIndex((row) => row.current))
  } catch (failure) {
    error.value = describe(failure)
  }
})

function onInputKey(event: KeyboardEvent): void {
  const n = shown.value.length
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    if (n > 0) selected.value = (selected.value + (event.key === 'ArrowDown' ? 1 : n - 1)) % n
  } else if (event.key === 'Enter') {
    event.preventDefault()
    const row = shown.value[selected.value]
    if (row !== undefined) emit('pick', row)
  }
}
</script>

<template>
  <div class="backdrop" data-testid="model-picker-backdrop" @click.self="emit('close')">
    <div ref="panel" class="dialog" role="dialog" aria-modal="true" :aria-label="t('web.models.title')" data-testid="model-picker" @keydown="dialog.onKeydown">
      <input
        ref="input"
        v-model="query"
        type="text"
        :placeholder="t('web.models.search')"
        :aria-label="t('web.models.search')"
        role="combobox"
        aria-controls="model-picker-list"
        :aria-expanded="true"
        :aria-activedescendant="shown[selected] ? `model-row-${selected}` : undefined"
        data-testid="model-picker-search"
        @keydown="onInputKey"
      >
      <p v-if="error" class="note error" role="alert">{{ error }}</p>
      <p v-else-if="rows === null" class="note" role="status">{{ t('web.models.loading') }}</p>
      <ul v-else id="model-picker-list" ref="list" role="listbox" :aria-label="t('web.models.title')">
        <template v-for="(row, i) in shown" :key="`${row.provider} ${row.model}`">
          <li v-if="row.provider !== shown[i - 1]?.provider" class="provider" role="presentation">{{ row.provider }}</li>
          <li
            :id="`model-row-${i}`"
            role="option"
            class="model"
            :aria-selected="i === selected"
            :class="{ on: i === selected }"
            :data-at="i"
            data-testid="model-row"
            @mousemove="selected = i"
            @mousedown.prevent="emit('pick', row)"
          >
            <span class="name">{{ row.model || t('web.models.own') }}</span>
            <span v-if="row.aliases" class="aside">{{ row.aliases.join(', ') }}</span>
            <span v-if="row.current" class="aside current">{{ t('web.models.current') }}</span>
          </li>
        </template>
        <li v-if="shown.length === 0" class="note" role="presentation" data-testid="model-picker-none">{{ t('web.models.none') }}</li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.backdrop {
  position: fixed;
  inset: 0;
  z-index: var(--z-dialog);
  background: rgb(0 0 0 / 0.35);
  display: flex;
  justify-content: center;
  align-items: flex-start;
  padding: 12vh 1rem 1rem;
}
.dialog {
  width: min(34rem, 100%);
  max-height: min(70vh, calc(100dvh - 2rem));
  display: flex;
  flex-direction: column;
  background: var(--panel);
  color: var(--text);
  border: 1px solid var(--line);
  border-radius: 8px;
  box-shadow: 0 0.8rem 2rem rgb(0 0 0 / 0.4);
  overflow: hidden;
}
input {
  font: inherit;
  padding: 0.6rem 0.8rem;
  color: var(--text);
  background: var(--bg);
  border: 0;
  border-bottom: 1px solid var(--line);
}
input:focus-visible {
  outline: 2px solid var(--accent);
  outline-offset: -2px;
}
ul {
  list-style: none;
  margin: 0;
  padding: 0.3rem;
  overflow-y: auto;
}
.provider {
  padding: 0.45rem 0.5rem 0.15rem;
  color: var(--muted);
  font-size: 0.75rem;
}
.model {
  display: flex;
  gap: 0.6rem;
  align-items: baseline;
  padding: 0.35rem 0.5rem;
  border-radius: 6px;
  cursor: pointer;
}
.model.on {
  background: var(--bg);
  outline: 1px solid var(--accent);
}
.name {
  overflow-wrap: anywhere;
  min-width: 0;
}
.aside {
  color: var(--muted);
  font-size: 0.8125rem;
}
.current {
  margin-left: auto;
  white-space: nowrap;
}
.note {
  margin: 0;
  padding: 0.6rem 0.8rem;
  color: var(--muted);
  white-space: normal;
}
.error {
  color: var(--error);
}
@media (max-height: 480px) {
  .backdrop {
    padding: 1rem;
  }
  .dialog {
    max-height: calc(100dvh - 1rem);
  }
}
</style>
