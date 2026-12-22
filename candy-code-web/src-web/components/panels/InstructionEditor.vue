<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { inTextarea, withEndingsOf } from '../../lib/lineEndings'
import { useDialog } from '../../lib/useDialog'
import { ProtocolError } from '../../protocol/jsonrpc'
import { useConnectionStore } from '../../stores/connection'
import { useDraftsStore } from '../../stores/drafts'
import { describe } from '../../stores/session'

/**
 * One instruction file of the Context panel, opened for editing. The shell
 * v-ifs it (`stores/instructionEdit.ts`), so mounted is open.
 *
 * It starts from the file's text (`context.instructionRead`) and saves with
 * the revision that text had, so a file that changed meanwhile is refused and
 * not overwritten. The file is named by its row's `entry`: this side never
 * sends a path. The session is the one the row was listed for, also when the
 * page shows another one by the time of the save.
 *
 * The text is somebody's work: only Save, Cancel or a confirmed question lets
 * go of it, never a click beside the dialog, and leaving the page asks first.
 */
const props = defineProps<{ sessionId: string; entry: string; path: string; tier: 'project' | 'personal' }>()
const emit = defineEmits<{ close: []; stale: [] }>()

/** The most an instruction file may hold (the server's InstructionFileLoader::MAX_DOCUMENT_BYTES). */
const LIMIT = 61_440

const connection = useConnectionStore()

/** The file as it was read; null until it has been. */
const opened = ref<{ content: string; revision: string } | null>(null)
const text = ref('')
const reading = ref(false)
const saving = ref(false)
const error = ref<string | null>(null)
/** The save was refused because the file is another one now. */
const changed = ref(false)

const dirty = computed(() => opened.value !== null && text.value !== inTextarea(opened.value.content))

const drafts = useDraftsStore()
watch(dirty, (on) => drafts.hold('instruction', on))
onBeforeUnmount(() => drafts.hold('instruction', false))

const panel = ref<HTMLElement | null>(null)
const area = ref<HTMLTextAreaElement | null>(null)

function leave(): void {
  if (dirty.value && !window.confirm(t('web.panels.ctx_edit_discard'))) return
  emit('close')
}

const dialog = useDialog({ panel, open: () => true, onClose: leave, focusOn: () => panel.value })

function reason(failure: unknown): string {
  switch (failure instanceof ProtocolError ? failure.kind : null) {
    case 'instruction_changed': return t('web.panels.ctx_edit_changed')
    case 'instruction_too_large': return t('web.panels.ctx_edit_too_large', { limit: LIMIT.toLocaleString() })
    case 'instruction_symlink': return t('web.panels.ctx_edit_link')
    case 'instruction_read_only': return t('web.panels.ctx_edit_read_only')
    case 'instruction_not_text': return t('web.panels.ctx_edit_not_text')
    case 'instruction_not_listed': return t('web.panels.ctx_edit_not_listed')
    default: return describe(failure)
  }
}

async function read(): Promise<void> {
  if (reading.value) return
  reading.value = true
  error.value = null
  try {
    const answer = await connection.request('context.instructionRead', { sessionId: props.sessionId, entry: props.entry })
    opened.value = { content: answer.content, revision: answer.revision }
    text.value = inTextarea(answer.content)
    changed.value = false
    await nextTick()
    area.value?.focus()
  } catch (failure) {
    error.value = reason(failure)
  } finally {
    reading.value = false
  }
}

function readAgain(): void {
  if (dirty.value && !window.confirm(t('web.panels.ctx_edit_discard'))) return
  void read()
}

async function save(): Promise<void> {
  if (opened.value === null || !dirty.value || saving.value) return
  const content = withEndingsOf(opened.value.content, text.value)
  if (new TextEncoder().encode(content).length > LIMIT) {
    error.value = t('web.panels.ctx_edit_too_large', { limit: LIMIT.toLocaleString() })
    return
  }
  saving.value = true
  error.value = null
  try {
    await connection.request('context.instructionWrite', {
      sessionId: props.sessionId,
      entry: props.entry,
      content,
      expectRevision: opened.value.revision,
    })
    emit('close')
  } catch (failure) {
    error.value = reason(failure)
    if (failure instanceof ProtocolError && failure.kind === 'instruction_changed') {
      changed.value = true
      // No announcement follows somebody else's change, so the listing is old too.
      emit('stale')
    }
  } finally {
    saving.value = false
  }
}

onMounted(() => void read())
</script>

<template>
  <div class="backdrop" data-testid="instruction-edit-backdrop" @click.self="dirty || emit('close')">
    <div ref="panel" class="dialog" role="dialog" aria-modal="true" :aria-label="t('web.panels.ctx_edit_aria')" tabindex="-1" data-testid="instruction-edit-modal" @keydown="dialog.onKeydown">
      <h3>{{ tier === 'personal' ? t('web.panels.ctx_personal_file') : t('web.panels.ctx_edit_modal_title') }}</h3>
      <p class="meta path">{{ path }}</p>
      <p v-if="reading" class="meta" role="status" data-testid="instruction-edit-reading">{{ t('web.panels.ctx_edit_reading') }}</p>
      <template v-if="opened !== null">
        <p class="meta">{{ t('web.panels.ctx_edit_note') }}</p>
        <textarea ref="area" v-model="text" rows="16" :readonly="saving || reading" :aria-label="t('web.panels.ctx_new_content_aria')" data-testid="instruction-edit-text"></textarea>
      </template>
      <p v-if="error" class="error" role="alert" data-testid="instruction-edit-error">{{ error }}</p>
      <div class="actions">
        <button v-if="changed || (opened === null && !reading)" type="button" class="link" :disabled="reading || saving" data-testid="instruction-edit-again" @click="readAgain">{{ t('web.panels.ctx_edit_load_again') }}</button>
        <button type="button" data-testid="instruction-edit-cancel" @click="emit('close')">{{ t('web.panels.cancel') }}</button>
        <button type="button" class="primary" data-testid="instruction-edit-save" :disabled="!dirty || saving || reading" @click="save">{{ t('web.panels.save') }}</button>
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
  padding: 8vh 1rem 1rem;
}
.dialog {
  width: min(48rem, 100%);
  max-height: min(84vh, calc(100dvh - 2rem));
  overflow-y: auto;
  display: grid;
  gap: 0.5rem;
  padding: 0.9rem 1rem;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: 8px;
  box-shadow: var(--shadow-2);
}
h3 {
  margin: 0;
  font-size: 1rem;
}
.meta {
  margin: 0;
  color: var(--muted);
  font-size: 0.8125rem;
}
.path {
  font-family: var(--mono);
  word-break: break-all;
}
textarea {
  width: 100%;
  box-sizing: border-box;
  resize: vertical;
  padding: 0.4rem;
  font-family: var(--mono);
  font-size: 0.8125rem;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 6px;
}
.error {
  margin: 0;
  color: var(--error);
  font-size: 0.875rem;
}
.actions {
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
}
</style>
