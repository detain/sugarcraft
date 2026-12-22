<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { ago, oneLine } from '../lib/format'
import { t } from '../lib/i18n'
import { useDialog } from '../lib/useDialog'
import type { MethodResult } from '../protocol/generated'
import { useLayoutStore } from '../stores/layout'
import { describe, restoredPrompt, useSessionStore, type RewindScope } from '../stores/session'

/**
 * Where to rewind to, and what: the conversation, the project's files, or
 * both. The parent v-ifs it, so mounted is open. It opens on the prompt whose
 * row was clicked, or on the newest one, and offers only the prompts the
 * server still has a checkpoint for.
 */
const props = defineProps<{ sessionId: string; messageId?: string; replacesDraft: boolean }>()
const emit = defineEmits<{ close: [] }>()

const SCOPES: { scope: RewindScope; label: string }[] = [
  { scope: 'chat', label: 'web.rewind.scope_chat' },
  { scope: 'files', label: 'web.rewind.scope_files' },
  { scope: 'both', label: 'web.rewind.scope_both' },
]

const session = useSessionStore(props.sessionId)
const items = ref<MethodResult<'checkpoints.list'>['items'] | null>(null)
const picked = ref('')
const scope = ref<RewindScope>('chat')
const error = ref<string | null>(null)
const running = ref(false)

const chosen = computed(() => items.value?.find((item) => item.messageId === picked.value))
/** A checkpoint without files offers only the conversation. */
const effective = computed<RewindScope>(() => (chosen.value?.files === true ? scope.value : 'chat'))

/**
 * How many files a restore would touch now, for the prompt it was asked about.
 * No number means the server would refuse; unanswered, the warning stands alone.
 */
const changes = ref<MethodResult<'checkpoints.changes'> | null>(null)
watch(() => (effective.value === 'chat' ? '' : picked.value), async (messageId) => {
  changes.value = null
  if (messageId === '') return
  const answer = await session.checkpointChanges(messageId).catch(() => null)
  if (picked.value === messageId) changes.value = answer
})

const panel = ref<HTMLElement | null>(null)
const dialog = useDialog({ panel, open: () => true, onClose: () => emit('close') })

onMounted(async () => {
  try {
    const answer = await session.checkpoints()
    const wanted = props.messageId
    items.value = answer
    if (wanted !== undefined && !answer.some((item) => item.messageId === wanted)) error.value = t('web.views.session.rewind_gone')
    else picked.value = wanted ?? answer[0]?.messageId ?? ''
    // The list came after the dialog took focus, which then sits on Cancel.
    await nextTick()
    panel.value?.querySelector<HTMLInputElement>('input:checked')?.focus()
  } catch (failure) {
    error.value = describe(failure)
  }
})

async function rewind(): Promise<void> {
  if (running.value || chosen.value === undefined) return
  running.value = true
  error.value = null
  try {
    // Into this session's draft, whichever one the page shows by now. A
    // files-only rewind takes no prompt out, so the draft stays.
    const prompt = restoredPrompt(await session.rewindTo(chosen.value.messageId, effective.value))
    if (prompt !== '') useLayoutStore().setDraft(props.sessionId, prompt)
    emit('close')
  } catch (failure) {
    error.value = describe(failure)
    running.value = false
  }
}
</script>

<template>
  <div class="backdrop" data-testid="rewind-backdrop" @click.self="emit('close')">
    <div ref="panel" class="dialog" role="dialog" aria-modal="true" aria-labelledby="rewind-title" tabindex="-1" data-testid="rewind-dialog" @keydown="dialog.onKeydown">
      <h2 id="rewind-title">{{ t('web.rewind.title') }}</h2>
      <p v-if="error" class="error" role="alert" data-testid="rewind-error">{{ error }}</p>
      <p v-if="items === null && error === null" class="muted" role="status">{{ t('web.rewind.loading') }}</p>
      <p v-else-if="items?.length === 0" class="muted" data-testid="rewind-none">{{ t('web.rewind.none') }}</p>
      <template v-else-if="items !== null">
        <fieldset class="points">
          <legend>{{ t('web.rewind.intro') }}</legend>
          <label v-for="item in items" :key="item.messageId" :title="item.prompt" data-testid="rewind-point">
            <input v-model="picked" type="radio" name="rewind-point" :value="item.messageId">
            <span class="prompt">{{ oneLine(item.prompt, 160) }}</span>
            <span class="when">{{ ago(item.createdAt) }}</span>
          </label>
        </fieldset>
        <fieldset class="scopes">
          <legend>{{ t('web.rewind.scope') }}</legend>
          <label v-for="choice in SCOPES" :key="choice.scope">
            <input
              type="radio"
              name="rewind-scope"
              :value="choice.scope"
              :checked="effective === choice.scope"
              :disabled="choice.scope !== 'chat' && chosen?.files !== true"
              :data-testid="`rewind-scope-${choice.scope}`"
              @change="scope = choice.scope"
            >
            {{ t(choice.label) }}
          </label>
        </fieldset>
        <p v-if="chosen !== undefined && !chosen.files" class="muted" data-testid="rewind-no-files">{{ t('web.rewind.no_files') }}</p>
        <p v-if="effective !== 'chat'" class="warning" role="status" data-testid="rewind-files-warning">
          <template v-if="changes?.overwritten === null">{{ t('web.rewind.files_refused') }}</template>
          <template v-else>{{ t('web.rewind.files_warning') }}</template>
          <template v-if="changes && changes.overwritten !== null && changes.deleted !== null"> {{ t('web.rewind.files_count', { written: changes.overwritten, deleted: changes.deleted }) }}</template>
        </p>
        <p v-if="replacesDraft && effective !== 'files'" class="muted" data-testid="rewind-draft">{{ t('web.views.session.rewind_confirm_draft') }}</p>
      </template>
      <div class="actions">
        <button type="button" data-testid="rewind-cancel" @click="emit('close')">{{ t('web.rewind.cancel') }}</button>
        <button type="button" class="primary" data-testid="rewind-confirm" :disabled="running || chosen === undefined" @click="rewind">{{ t('web.rewind.confirm') }}</button>
      </div>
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
  width: min(36rem, 100%);
  max-height: min(76vh, calc(100dvh - 2rem));
  display: flex;
  flex-direction: column;
  gap: 0.6rem;
  padding: 0.9rem 1rem;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: 8px;
  box-shadow: 0 0.8rem 2rem rgb(0 0 0 / 0.4);
}
h2 {
  margin: 0;
  font-size: 1rem;
}
fieldset {
  border: 0;
  margin: 0;
  padding: 0;
  min-width: 0;
}
legend {
  padding: 0 0 0.3rem;
  color: var(--muted);
  font-size: 0.8125rem;
}
.points {
  overflow-y: auto;
  min-height: 4rem;
}
label {
  display: flex;
  gap: 0.5rem;
  align-items: baseline;
  padding: 0.2rem 0;
  min-width: 0;
}
.prompt {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.when,
.muted {
  color: var(--muted);
  font-size: 0.8125rem;
}
.when {
  flex: none;
}
.muted,
.error {
  margin: 0;
}
.error {
  color: var(--error);
}
.warning {
  margin: 0;
  color: var(--warn);
  font-size: 0.8125rem;
}
.actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}
</style>
