<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import {
  appliesLabel,
  choices,
  displayValue,
  fieldKind,
  inputText,
  parseInput,
  provenance,
  type EffectiveValue,
  type SettingRow,
  type Staged,
} from '../../stores/settings/fields'
import { useDraft, useDraftsStore } from '../../stores/drafts'

/**
 * One setting in the web settings form, drawn from its `settings.schema` row:
 * the control its type asks for, when a change applies, where the current
 * value comes from, and — when it may not be edited here — why.
 */
const props = defineProps<{
  row: SettingRow
  effective: EffectiveValue | undefined
  editable: boolean
  reason: string | null
  staged: Staged | undefined
}>()

const emit = defineEmits<{
  stage: [value: unknown]
  reset: []
  unstage: []
}>()

const kind = computed(() => fieldKind(props.row))
const options = computed(() => choices(props.row))
const current = computed(() => (props.staged?.action === 'set' ? props.staged.value : props.effective?.value))
const drafts = useDraftsStore()
const draftKey = computed(() => `setting:${props.row.key}`)
/** What was typed and is not staged, because it does not parse yet; undefined shows the value. */
const typed = computed(() => drafts.texts[draftKey.value])
const draft = useDraft(() => draftKey.value, () => inputText(props.row, current.value))
const inputId = computed(() => `setting-${props.row.key.replace(/[^A-Za-z0-9_-]/g, '-')}`)
const source = computed(() => provenance(props.effective))
const isDefault = computed(() => (props.effective?.source ?? 'default') === 'default')

function problem(text: string | undefined): string | null {
  if (text === undefined) return null
  const parsed = parseInput(props.row, text)
  return parsed.ok ? null : parsed.error
}

// A field drawn again says at once what is wrong with the text kept for it.
const fieldError = ref<string | null>(problem(typed.value))

// The value moving on, also by another client's save, takes nothing typed away.
watch([current, typed], () => {
  if (typed.value === undefined) fieldError.value = null
})

function commit(raw: string | boolean): void {
  const parsed = parseInput(props.row, raw)
  if (!parsed.ok) {
    fieldError.value = parsed.error
    return
  }
  fieldError.value = null
  drafts.drop(draftKey.value)
  emit('stage', parsed.value)
}

/** Undo and Reset take back what was typed as well. */
function release(what: 'unstage' | 'reset'): void {
  drafts.drop(draftKey.value)
  if (what === 'unstage') emit('unstage')
  else emit('reset')
}

function onCheckbox(event: Event): void {
  commit((event.target as HTMLInputElement).checked)
}
</script>

<template>
  <div
    class="field"
    :class="{ staged: staged !== undefined, locked: !editable }"
    data-testid="settings-field"
    :data-key="row.key"
    :data-editable="editable ? 'true' : 'false'"
    :data-source="effective?.source ?? 'default'"
    :data-applies="row.applies"
  >
    <div class="head">
      <label :for="inputId" class="label">{{ row.label }}</label>
      <code class="key">{{ row.key }}</code>
      <span class="badge applies" :data-applies="row.applies" :title="t('web.settings.applies_title', {label: appliesLabel(row)})" data-testid="settings-applies">{{ appliesLabel(row) }}</span>
      <span class="badge source" :class="{ lock: effective?.locked }" :title="effective?.sourcePath ?? source" data-testid="settings-source">
        <svg v-if="effective?.locked" class="lock-glyph" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path fill="currentColor" d="M8 1a3 3 0 0 0-3 3v2H4.5A1.5 1.5 0 0 0 3 7.5v6A1.5 1.5 0 0 0 4.5 15h7a1.5 1.5 0 0 0 1.5-1.5v-6A1.5 1.5 0 0 0 11.5 6H11V4a3 3 0 0 0-3-3Zm0 1.5A1.5 1.5 0 0 1 9.5 4v2h-3V4A1.5 1.5 0 0 1 8 2.5Z" /></svg>{{ isDefault ? t('web.settings.badge_default') : source }}
      </span>
    </div>
    <p v-if="row.help" class="help">{{ row.help }}</p>

    <div class="control">
      <input
        v-if="kind === 'bool'"
        :id="inputId"
        type="checkbox"
        :checked="current === true"
        :disabled="!editable"
        data-testid="settings-input"
        @change="onCheckbox"
      >
      <select
        v-else-if="kind === 'select'"
        :id="inputId"
        v-model="draft"
        :disabled="!editable"
        data-testid="settings-input"
        @change="commit(draft)"
      >
        <option v-if="current === undefined || current === null" value="" disabled>{{ t('web.settings.unset') }}</option>
        <option v-for="option in options" :key="option" :value="option">{{ option }}</option>
      </select>
      <textarea
        v-else-if="kind === 'list' || kind === 'json'"
        :id="inputId"
        v-model="draft"
        :rows="kind === 'json' ? 4 : 3"
        :disabled="!editable"
        :placeholder="kind === 'list' ? t('web.settings.placeholder_list') : 'JSON'"
        spellcheck="false"
        data-testid="settings-input"
        @change="commit(draft)"
      />
      <input
        v-else
        :id="inputId"
        v-model="draft"
        :type="kind === 'number' ? 'number' : 'text'"
        :min="row.min"
        :max="row.max"
        :step="row.type === 'int' ? 1 : 'any'"
        :placeholder="row.defaultText ?? (row.default !== undefined ? displayValue(row.default) : t('web.settings.unset'))"
        :disabled="!editable"
        data-testid="settings-input"
        @change="commit(draft)"
        @keydown.enter="commit(draft)"
      >

      <template v-if="editable">
        <button v-if="staged !== undefined" type="button" class="link" data-testid="settings-unstage" @click="release('unstage')">{{ t('web.settings.undo') }}</button>
        <button v-else-if="!isDefault" type="button" class="link" :title="t('web.settings.reset_title')" data-testid="settings-reset" @click="release('reset')">{{ t('web.settings.reset') }}</button>
      </template>
    </div>

    <p v-if="fieldError" class="error" role="alert" data-testid="settings-field-error">{{ fieldError }}</p>
    <p v-if="staged?.action === 'reset'" class="note" data-testid="settings-staged">{{ t('web.settings.staged_reset') }}</p>
    <p v-else-if="staged" class="note" data-testid="settings-staged">{{ t('web.settings.staged_changed', {value: displayValue(effective?.value)}) }}</p>
    <p v-if="!editable && reason" class="reason" data-testid="settings-reason">{{ reason }}</p>
  </div>
</template>

<style scoped>
.field {
  padding: 0.6rem 0.75rem;
  border-bottom: 1px solid var(--line);
}
.field.staged {
  border-left: 3px solid var(--accent);
}
.head {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.4rem 0.6rem;
}
.label {
  font-weight: 600;
}
.key {
  font-family: var(--mono);
  font-size: 0.75rem;
  color: var(--muted);
}
.badge {
  font-size: 0.7rem;
  border: 1px solid var(--line);
  border-radius: 999px;
  padding: 0 0.45rem;
  color: var(--muted);
  white-space: nowrap;
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
}
.applies[data-applies='live'] {
  color: var(--ok);
  border-color: var(--ok);
}
.applies[data-applies='restart'],
.applies[data-applies='frozen'] {
  color: var(--warn);
  border-color: var(--warn);
}
.source.lock {
  color: var(--warn);
}
/* UX-18: inline SVG lock replaces the U+1F512 emoji — currentColor keeps it
   on the warn tint the badge already commits to, and the em sizing rides the
   0.7rem badge font. */
.lock-glyph {
  width: 0.75em;
  height: 0.75em;
  vertical-align: -0.05em;
  margin-right: 0.15rem;
  flex: none;
}
.help {
  margin: 0.25rem 0 0;
  font-size: 0.8125rem;
  color: var(--muted);
}
.control {
  display: flex;
  align-items: flex-start;
  gap: 0.5rem;
  margin-top: 0.4rem;
}
.control input[type='text'],
.control input[type='number'],
.control select,
.control textarea {
  font: inherit;
  font-size: 0.875rem;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 6px;
  padding: 0.25rem 0.5rem;
  min-width: 0;
  width: min(100%, 24rem);
}
.control textarea {
  font-family: var(--mono);
  width: min(100%, 32rem);
}
.control :disabled {
  opacity: 0.6;
}
.error {
  color: var(--error);
  font-size: 0.8125rem;
  margin: 0.25rem 0 0;
}
.note {
  color: var(--accent);
  font-size: 0.8125rem;
  margin: 0.25rem 0 0;
}
.reason {
  color: var(--muted);
  font-size: 0.8125rem;
  font-style: italic;
  margin: 0.25rem 0 0;
}
</style>
