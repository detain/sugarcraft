<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import type { MemoryEntry } from '../../protocol/generated'
import { ProtocolError } from '../../protocol/jsonrpc'
import { MEMORY_SCOPES, useMemoryStore, type MemoryRevision, type MemoryScope } from '../../stores/agents/memory'
import { useConnectionStore } from '../../stores/connection'
import { useDraft, useDraftsStore } from '../../stores/drafts'
import { describe } from '../../stores/session'

/**
 * The notes `/memory` keeps (roadmap O-6c): a tab per scope, a search across
 * every scope, and add, edit and delete — the scope a new note goes to is the
 * tab it was written in. Since ISS-020 a `project` tab lists both stores and
 * badges each note with its source: `repo` notes live in the checkout and are
 * shared with teammates, `home` notes are private to this machine. A note
 * that could not land in the repository says so. A History tab beside the
 * scope tabs lists the home store's `memory.log` commits — loaded when the
 * tab opens, not on mount, because the log commits pending notes first — and
 * each row offers a confirmed `memory.undo` back to that revision, but only
 * with write scope; the note list reloads after an undo. The notes are those
 * of the project the session on screen runs in, so another session loads its
 * own; without a session they are the server's.
 */
const props = withDefaults(defineProps<{ sessionId?: string | null }>(), { sessionId: null })
const memory = useMemoryStore()
const connection = useConnectionStore()
const query = ref('')
const error = ref<string | null>(null)
const notice = ref('')
const tab = ref<'notes' | 'history'>('notes')
const canWrite = computed(() => connection.scopes.includes('write'))

// What is being written belongs to the project it is written for: another
// session shows its own, and this one's is there again when it comes back.
// Several notes can be open for editing at once.
const drafts = useDraftsStore()
const draftKey = computed(() => `memory:${props.sessionId ?? ''}`)
const draft = useDraft(() => draftKey.value)
const editsOf = (scope: string): string => `memory-edit:${props.sessionId ?? ''}:${scope}:`
const editKey = (entry: MemoryEntry): string => editsOf(entry.scope) + entry.id

/** Unsaved edits of notes this scope no longer has: deleted in another window, by the agent, or by an undo. */
const homeless = computed(() => {
  if (memory.complete === null) return []
  const there = new Set(memory.entries.map(editKey))
  return Object.keys(drafts.texts).filter((key) => key.startsWith(editsOf(memory.complete ?? '')) && !there.has(key) && drafts.changed(key))
})

/** The text goes on as a new note, after what is being written there already. */
function keepAsNew(key: string): void {
  draft.value = [draft.value, drafts.texts[key] ?? ''].filter((text) => text.trim() !== '').join('\n\n')
  drafts.drop(key)
}

watch(() => props.sessionId, (id) => {
  error.value = null
  notice.value = ''
  query.value = ''
  void memory.show(id)
  if (tab.value === 'history') void memory.log()
}, { immediate: true })

async function act(action: () => Promise<unknown>): Promise<void> {
  error.value = null
  notice.value = ''
  try {
    await action()
  } catch (failure) {
    error.value = describe(failure)
  }
}

function pick(scope: MemoryScope): void {
  tab.value = 'notes'
  query.value = ''
  void memory.load(scope)
}

/** `memory.log` commits pending notes first, so the history opens on demand. */
function openHistory(): void {
  tab.value = 'history'
  void memory.log()
}

async function undoTo(revision: MemoryRevision): Promise<void> {
  if (typeof window !== 'undefined' && !window.confirm(`Undo the memory store to ${revision.shortSha} ("${revision.subject}")? The home store's notes are replaced by that commit's state.`)) return
  await act(async () => {
    await memory.undo(revision.sha)
    await memory.log()
  })
}

async function add(): Promise<void> {
  const key = draftKey.value
  const typed = draft.value
  const text = typed.trim()
  if (text === '') return
  await act(async () => {
    const receipt = await memory.add(text)
    if (receipt.fellBackToHome) {
      notice.value = 'This project note could not be written into the repository; it was saved to your home memory instead, where teammates will not see it.'
    }
    drafts.sent(key, typed)
  })
}


async function saveEdit(entry: MemoryEntry): Promise<void> {
  const key = editKey(entry)
  const typed = drafts.texts[key]
  if (typed === undefined) return
  await act(async () => {
    try {
      await memory.edit(entry.id, typed)
    } catch (failure) {
      // Without the note its text needs another place, which a fresh list gives it.
      if (failure instanceof ProtocolError && failure.kind === 'note_not_found') void memory.load(memory.scope)
      throw failure
    }
    drafts.sent(key, typed)
  })
}

async function remove(id: string): Promise<void> {
  if (typeof window !== 'undefined' && !window.confirm('Delete this note?')) return
  await act(() => memory.remove(id))
}
</script>

<template>
  <div class="memory-panel" data-testid="memory-panel">
    <div class="scopes" role="tablist" :aria-label="t('web.panels.mem_scope_aria')">
      <button
        v-for="scope in MEMORY_SCOPES"
        :key="scope"
        type="button"
        role="tab"
        :aria-selected="tab === 'notes' && memory.query === '' && memory.scope === scope"
        :class="{ on: tab === 'notes' && memory.query === '' && memory.scope === scope }"
        :data-testid="`memory-scope-${scope}`"
        @click="pick(scope)"
      >{{ scope }}</button>
      <button
        type="button"
        role="tab"
        :aria-label="t('web.panels.mem_history_aria')"
        :aria-selected="tab === 'history'"
        :class="{ on: tab === 'history' }"
        data-testid="memory-tab-history"
        @click="openHistory"
      >{{ t('web.panels.mem_history') }}</button>
    </div>
    <p v-if="error || memory.error" class="error" role="alert">{{ error || memory.error }}</p>
    <p v-if="notice" class="notice" role="status" data-testid="memory-notice">{{ notice }}</p>
    <template v-if="tab === 'notes'">
    <form class="search" role="search" @submit.prevent="memory.search(query)">
      <input v-model="query" type="search" :placeholder="t('web.panels.mem_search_ph')" :aria-label="t('web.panels.mem_search_aria')" data-testid="memory-search">
    </form>
    <form v-if="canWrite && memory.query === ''" class="add" @submit.prevent="add">
      <textarea v-model="draft" rows="2" :placeholder="t('web.panels.mem_new_note', { scope: memory.scope })" :aria-label="t('web.panels.mem_new_note_aria')" data-testid="memory-draft" />
      <button type="submit" class="primary" :disabled="draft.trim() === ''" data-testid="memory-add">{{ t('web.panels.mem_add') }}</button>
    </form>
    <ul v-if="homeless.length > 0" class="notes">
      <li v-for="key in homeless" :key="key" data-testid="memory-homeless">
        <p class="meta">{{ t('web.panels.mem_gone') }}</p>
        <p class="content">{{ drafts.texts[key] }}</p>
        <div class="actions">
          <button v-if="canWrite" type="button" class="primary" data-testid="memory-homeless-keep" @click="keepAsNew(key)">{{ t('web.panels.mem_gone_keep') }}</button>
          <button type="button" data-testid="memory-homeless-discard" @click="drafts.drop(key)">{{ t('web.panels.mem_gone_discard') }}</button>
        </div>
      </li>
    </ul>
    <p v-if="memory.entries.length === 0 && !memory.loading" class="empty">{{ memory.query ? 'No note matches.' : `No ${memory.scope} notes.` }}</p>
    <ul class="notes">
      <li v-for="entry in memory.entries" :key="entry.id" data-testid="memory-entry" :data-id="entry.id">
        <template v-if="drafts.texts[editKey(entry)] !== undefined">
          <textarea v-model="drafts.texts[editKey(entry)]" rows="3" :aria-label="t('web.panels.mem_edit_aria')" data-testid="memory-edit-text" />
          <div class="actions">
            <button type="button" class="primary" :disabled="(drafts.texts[editKey(entry)] ?? '').trim() === ''" data-testid="memory-edit-save" @click="saveEdit(entry)">{{ t('web.panels.save') }}</button>
            <button type="button" data-testid="memory-edit-cancel" @click="drafts.drop(editKey(entry))">{{ t('web.panels.cancel') }}</button>
          </div>
        </template>
        <template v-else>
          <p class="content">{{ entry.content }}</p>
          <p class="meta">
            <span v-if="entry.source" class="source" :data-testid="`memory-source-${entry.source}`">{{ entry.source }}</span>
            <span v-if="memory.query">{{ entry.scope }} · </span>{{ entry.modifiedAt || entry.createdAt || '' }}<span v-if="entry.tags && entry.tags.length > 0"> · {{ entry.tags.join(', ') }}</span>
          </p>
          <div v-if="canWrite" class="actions">
            <button type="button" class="link" data-testid="memory-edit" @click="drafts.begin(editKey(entry), entry.content)">{{ t('web.panels.mem_edit') }}</button>
            <button type="button" class="link" data-testid="memory-delete" @click="remove(entry.id)">{{ t('web.panels.mem_delete') }}</button>
          </div>
        </template>
      </li>
    </ul>
    </template>
    <template v-else>
      <p v-if="memory.revisions.length === 0 && !memory.historyLoading" class="empty">{{ t('web.panels.mem_empty_history') }}</p>
      <ul class="revisions" data-testid="memory-history">
        <li v-for="revision in memory.revisions" :key="revision.sha" data-testid="memory-revision" :data-sha="revision.sha">
          <p class="meta"><span data-testid="memory-rev-sha">{{ revision.shortSha }}</span> · <span>{{ revision.committedAt }}</span> · <span data-testid="memory-rev-subject">{{ revision.subject }}</span></p>
          <div v-if="canWrite" class="actions">
            <button type="button" class="link" data-testid="memory-undo" @click="undoTo(revision)">{{ t('web.panels.mem_undo') }}</button>
          </div>
        </li>
      </ul>
    </template>
  </div>
</template>

<style scoped>
.memory-panel {
  display: grid;
  gap: 0.5rem;
  min-width: 0;
}
.scopes {
  display: flex;
  gap: 0.3rem;
}
.scopes .on {
  border-color: var(--accent);
  color: var(--accent);
}
input,
textarea {
  width: 100%;
  font: inherit;
  padding: 0.3rem 0.5rem;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 6px;
  min-width: 0;
}
textarea {
  resize: vertical;
}
.add {
  display: flex;
  gap: 0.4rem;
  align-items: flex-end;
}
.empty,
.meta {
  margin: 0;
  color: var(--muted);
  font-size: 0.8125rem;
}
.error {
  margin: 0;
  color: var(--error);
  font-size: 0.875rem;
}
.notice {
  margin: 0;
  color: var(--warn);
  font-size: 0.875rem;
}
.source {
  display: inline-block;
  padding: 0 0.35rem;
  border: 1px solid var(--line);
  border-radius: 999px;
  font-size: 0.75rem;
  color: var(--muted);
}
.notes,
.revisions {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.5rem;
}
.notes li,
.revisions li {
  padding: 0.4rem 0.5rem;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: var(--bg);
  display: grid;
  gap: 0.25rem;
}
.content {
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.actions {
  display: flex;
  gap: 0.6rem;
}
</style>
