<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { describe } from '../stores/session'
import { useNewSessionStore, type DirListing, type RecentDirectory } from '../stores/newSession'
import { useSessionsStore } from '../stores/sessions'
import { t } from '../lib/i18n'
import { sessionIdOf } from '../lib/route'
import { useDialog } from '../lib/useDialog'
import PickerRecents from './PickerRecents.vue'

/**
 * The new-session directory picker (`features.dirBrowse` in the hello): browse the
 * directories under the server's browse root and start a session in one.
 *
 * Opens at the first of these that can be listed: the directory of the session
 * on screen, the one a session last ran in, the server's own project, the
 * browse root. The recent directories stand above the listing. The breadcrumb climbs to any ancestor inside the root, Up goes to the parent
 * (disabled at the root), a click or Enter opens a child, the path box takes
 * a typed or pasted path, and "Start session here" starts the session in the
 * directory on screen, going to a typed path first. Keys, with the list focused: ↑/↓ move, Enter or →
 * opens, Backspace or ← goes up, Home/End jump, and a letter goes to the
 * filter, which narrows the listing by name; anywhere, Ctrl/Cmd+Enter
 * starts the session and Escape cancels.
 * Only directory names ever come back from the server — never files.
 */
const picker = useNewSessionStore()
const sessions = useSessionsStore()
const router = useRouter()

const listing = ref<DirListing | null>(null)
const loading = ref(false)
const error = ref<string | null>(null)
const showHidden = ref(false)
const typed = ref('')
const filter = ref('')
/** What the server found for a filter in a listing it had cut. */
const found = ref<{ filter: string; listing: DirListing } | null>(null)
const filterEl = ref<HTMLInputElement | null>(null)
const selected = ref(0)
const recents = ref<RecentDirectory[]>([])
const list = ref<HTMLElement | null>(null)
const pickerEl = ref<HTMLElement | null>(null)
// CW-UX-07: Escape stays on the window listener below (a real key lands on
// the body when nothing else holds focus — the backdrop handler alone missed
// it) and open() keeps focusing the list; the spine adds the Tab trap and the
// restore to the composer on cancel or start.
const dialog = useDialog({
  panel: pickerEl,
  open: () => picker.pickerOpen,
  handleEscape: false,
  focusOn: () => list.value ?? undefined,
})

const needle = computed(() => filter.value.trim().toLowerCase())
/** The rows being narrowed: the server's own find while the filter still holds it, else the listing. */
const source = computed(() =>
  found.value !== null && needle.value.includes(found.value.filter) ? found.value.listing : listing.value)
const entries = computed(() =>
  (source.value?.entries ?? []).filter((entry) => entry.name.toLowerCase().includes(needle.value)))
const atRoot = computed(() => listing.value !== null && listing.value.parent === null)

/** How long the typing must pause before the server is asked. */
const FILTER_PAUSE_MS = 150

/** The current path's ancestors inside the browse root, root first. */
const crumbs = computed<{ label: string; path: string }[]>(() => {
  const current = listing.value
  if (current === null) return []
  const root = current.root
  const rest = current.path === root ? '' : current.path.slice(root === '/' ? 1 : root.length + 1)
  const out = [{ label: root, path: root }]
  let path = root
  for (const part of rest.split('/').filter((p) => p !== '')) {
    path = path === '/' ? `/${part}` : `${path}/${part}`
    out.push({ label: part, path })
  }
  return out
})

/** Counts the requests for a listing: only the newest one's answer is shown. */
let asked = 0

/** List $path; whether that worked and is what is on screen now. */
async function go(path: string | null): Promise<boolean> {
  const mine = ++asked
  loading.value = true
  error.value = null
  try {
    const next = await picker.list(path, showHidden.value)
    if (mine !== asked) return false
    listing.value = next
    filter.value = ''
    found.value = null
    typed.value = next.path
    selected.value = 0
    return true
  } catch (failure) {
    if (mine === asked) error.value = describe(failure)
    return false
  } finally {
    if (mine === asked) loading.value = false
  }
}

/** The directory of the session on screen, where there is one. */
function currentDirectory(): string | null {
  const summary = sessions.byId[sessionIdOf(router.currentRoute.value) ?? '']
  return summary?.root ?? summary?.cwd ?? null
}

async function open(): Promise<void> {
  listing.value = null
  error.value = null
  typed.value = ''
  recents.value = []
  const before = ++asked
  const known = picker.recent()
  void known.then((items) => {
    recents.value = items
  })
  const tried = new Set<string | null>()
  let mine = before
  for (const next of [
    currentDirectory,
    async () => (await known).find((item) => item.exists)?.root ?? null,
    () => picker.serverRoot,
  ]) {
    const path = await next()
    // Closed, or already somewhere else (a typed path, a recent directory).
    if (!picker.pickerOpen || asked !== mine) return
    if (path === null || tried.has(path)) continue
    tried.add(path)
    mine = asked + 1
    await go(path)
    if (listing.value !== null || asked !== mine) break
  }
  // Each of them may be gone or outside the browse root, which always lists.
  if (listing.value === null && asked === mine) await go(null)
  await nextTick()
  list.value?.focus()
}

watch(() => picker.pickerOpen, (isOpen) => {
  if (isOpen) void open()
}, { immediate: true })

watch(showHidden, () => {
  if (listing.value !== null) void go(listing.value.path)
})

/**
 * A whole listing is narrowed here. One the server had to cut may leave out
 * the very name typed, so the server is asked too, once the typing pauses.
 */
let pause: ReturnType<typeof setTimeout> | undefined
watch(needle, (value) => {
  selected.value = 0
  clearTimeout(pause)
  if (value !== '' && source.value?.truncated === true) pause = setTimeout(() => void ask(value), FILTER_PAUSE_MS)
})
onBeforeUnmount(() => clearTimeout(pause))

async function ask(value: string): Promise<void> {
  const current = listing.value
  if (current === null || !picker.pickerOpen) return
  try {
    const next = await picker.list(current.path, showHidden.value, value)
    // Still the same directory, and nothing typed since that this misses.
    if (listing.value === current && needle.value.includes(value)) found.value = { filter: value, listing: next }
  } catch {
    // The rows already here stay narrowed.
  }
}

function up(): void {
  const parent = listing.value?.parent
  if (parent) void go(parent)
}

function descend(index: number): void {
  const entry = entries.value[index]
  if (entry) void go(entry.path)
}

function submitTyped(): void {
  const path = typed.value.trim()
  if (path !== '') void go(path)
}

/**
 * Start in the directory typed and shown, never in one that is on its way out:
 * a typed path is gone to first, and nothing starts while one is loading.
 */
async function start(): Promise<void> {
  if (listing.value === null || loading.value || picker.starting) return
  const path = typed.value.trim()
  if (path !== '' && path !== listing.value.path && !await go(path)) return
  const current = listing.value
  if (!picker.pickerOpen || picker.starting) return
  try {
    const summary = await picker.startIn(current.path)
    await router.push({ name: 'session', params: { id: summary.id } })
  } catch {
    // picker.error says why; the dialog stays open.
  }
}

function onListKey(event: KeyboardEvent): void {
  if (event.ctrlKey || event.metaKey || event.altKey) return
  const n = entries.value.length
  switch (event.key) {
    case 'ArrowDown':
      event.preventDefault()
      if (n > 0) selected.value = Math.min(n - 1, selected.value + 1)
      break
    case 'ArrowUp':
      event.preventDefault()
      if (n > 0) selected.value = Math.max(0, selected.value - 1)
      break
    case 'Home':
      event.preventDefault()
      selected.value = 0
      break
    case 'End':
      event.preventDefault()
      if (n > 0) selected.value = n - 1
      break
    case 'Enter':
    case 'ArrowRight':
      event.preventDefault()
      descend(selected.value)
      break
    case 'Backspace':
    case 'ArrowLeft':
      event.preventDefault()
      up()
      break
    default:
      if (event.key.length === 1 && event.key !== ' ') {
        event.preventDefault()
        filter.value += event.key
        filterEl.value?.focus()
      }
  }
}

/** In the filter, the arrows and Enter act on the listing it narrows. */
function onFilterKey(event: KeyboardEvent): void {
  if (event.isComposing) return
  if (['ArrowDown', 'ArrowUp', 'Enter'].includes(event.key)) onListKey(event)
}

function onKey(event: KeyboardEvent): void {
  // Guard the open state: with both the backdrop's own handler and the
  // document listener, a keydown that starts inside the picker reaches
  // onKey twice, and a second cancel() would resolve the start promise
  // with no settle left to resolve. A second start() sees the first one.
  if (event.key === 'Escape' && picker.pickerOpen) {
    event.preventDefault()
    picker.cancel()
  }
  if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && picker.pickerOpen) {
    event.preventDefault()
    void start()
  }
}

/**
 * A div only receives keydown when it holds focus, and the backdrop does not:
 * the browser dispatches Escape to whatever is focused (the body when nothing
 * else is), where it bubbles to document and never touches this subtree. The
 * unit test triggers on the element, so it could not catch this — the e2e
 * press does. Listen where a real key actually lands, only while open.
 */
watch(() => picker.pickerOpen, (open) => {
  if (open) globalThis.window?.addEventListener('keydown', onKey)
  else globalThis.window?.removeEventListener('keydown', onKey)
})
onBeforeUnmount(() => globalThis.window?.removeEventListener('keydown', onKey))

watch(selected, async () => {
  await nextTick()
  list.value?.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' })
})
</script>

<template>
  <div v-if="picker.pickerOpen" class="backdrop" data-testid="dir-picker-backdrop" @click.self="picker.cancel()" @keydown="onKey">
    <div ref="pickerEl" class="picker" role="dialog" aria-modal="true" aria-labelledby="dir-picker-title" data-testid="dir-picker" @keydown="dialog.onKeydown">
      <h2 id="dir-picker-title">{{ t('web.composer.picker_title') }}</h2>

      <PickerRecents v-if="recents.length > 0" :items="recents" :current="listing?.path ?? null" @go="go" />

      <nav class="crumbs" :aria-label="t('web.composer.picker_crumb_aria')" data-testid="picker-crumbs">
        <template v-for="(crumb, i) in crumbs" :key="crumb.path">
          <span v-if="i > 0" class="sep" aria-hidden="true">/</span>
          <button
            type="button"
            class="link crumb"
            :aria-current="i === crumbs.length - 1 ? 'location' : undefined"
            data-testid="picker-crumb"
            @click="go(crumb.path)"
          >{{ crumb.label }}</button>
        </template>
      </nav>

      <form class="path" @submit.prevent="submitTyped">
        <input
          v-model="typed"
          type="text"
          spellcheck="false"
          autocomplete="off"
          :aria-label="t('web.composer.picker_path_aria')"
          placeholder="/path/to/project"
          data-testid="picker-path"
        >
        <button type="submit" :disabled="loading" data-testid="picker-go">{{ t('web.composer.picker_go') }}</button>
      </form>

      <div class="tools">
        <input
          ref="filterEl"
          v-model="filter"
          class="filter"
          type="text"
          maxlength="128"
          spellcheck="false"
          autocomplete="off"
          :aria-label="t('web.composer.picker_filter')"
          :placeholder="t('web.composer.picker_filter')"
          aria-controls="picker-list"
          data-testid="picker-filter"
          @keydown="onFilterKey"
        >
        <button type="button" :disabled="atRoot || loading || listing === null" :title="t('web.composer.picker_up_title')" data-testid="picker-up" @click="up">{{ t('web.composer.picker_up') }}</button>
        <label class="hidden-toggle">
          <input v-model="showHidden" type="checkbox" data-testid="picker-hidden">
          {{ t('web.composer.picker_show_hidden') }}
        </label>
        <span v-if="listing?.project" class="badge here" :title="t('web.composer.picker_project_title')">{{ t('web.composer.picker_project') }}</span>
      </div>

      <p v-if="error" class="error" role="alert" data-testid="picker-error">{{ error }}</p>
      <p v-if="picker.error" class="error" role="alert" data-testid="picker-start-error">{{ picker.error }}</p>

      <ul
        id="picker-list"
        ref="list"
        class="entries"
        role="listbox"
        tabindex="0"
        :aria-label="t('web.composer.picker_list_aria')"
        :aria-activedescendant="entries[selected] ? `picker-entry-${selected}` : undefined"
        :aria-busy="loading"
        data-testid="picker-list"
        @keydown="onListKey"
      >
        <li
          v-for="(entry, i) in entries"
          :id="`picker-entry-${i}`"
          :key="entry.path"
          role="option"
          :aria-selected="i === selected"
          :class="{ on: i === selected, unreadable: !entry.readable }"
          data-testid="picker-entry"
          :data-name="entry.name"
          @mousemove="selected = i"
          @click="descend(i)"
        >
          <span class="name">{{ entry.name }}/</span>
          <span v-if="entry.project" class="badge" data-testid="picker-project">{{ t('web.composer.picker_project') }}</span>
          <span v-if="!entry.readable" class="muted">{{ t('web.composer.picker_no_access') }}</span>
        </li>
        <li v-if="listing !== null && !listing.readable" class="none">{{ t('web.composer.picker_unreadable') }}</li>
        <li v-else-if="listing !== null && entries.length === 0" class="none">{{ needle === '' ? t('web.composer.picker_empty') : t('web.composer.picker_no_match') }}</li>
        <li v-if="source?.truncated && source.entries.length > 0" class="none">{{ t('web.composer.picker_truncated', { n: source.entries.length }) }}</li>
      </ul>

      <footer>
        <span class="target" :title="listing?.path ?? ''" data-testid="picker-current">{{ listing?.path ?? '…' }}</span>
        <button type="button" data-testid="picker-cancel" @click="picker.cancel()">{{ t('web.composer.picker_cancel') }}</button>
        <button type="button" class="primary" :disabled="listing === null || loading || picker.starting" aria-keyshortcuts="Control+Enter Meta+Enter" data-testid="picker-start" @click="start">{{ t('web.composer.picker_start') }}</button>
      </footer>
    </div>
  </div>
</template>

<style scoped>
.backdrop {
  position: fixed;
  inset: 0;
  z-index: var(--z-picker);
  background: rgb(0 0 0 / 0.35);
  display: flex;
  justify-content: center;
  align-items: flex-start;
  padding: 8vh 1rem 1rem;
}
.picker {
  width: min(40rem, 100%);
  max-height: min(80vh, calc(100dvh - 2rem));
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.8rem;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: 8px;
  box-shadow: 0 0.8rem 2rem rgb(0 0 0 / 0.4);
  min-width: 0;
}
h2 {
  margin: 0;
  font-size: 1rem;
}
.crumbs {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.15rem;
  font-family: var(--mono);
  font-size: 0.8125rem;
  min-width: 0;
}
.crumb {
  overflow-wrap: anywhere;
}
.crumb[aria-current] {
  color: var(--text);
  font-weight: 600;
}
.sep {
  color: var(--muted);
}
.path {
  display: flex;
  gap: 0.4rem;
}
.path input {
  flex: 1;
  min-width: 0;
  font-family: var(--mono);
}
.tools {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.8rem;
}
.filter {
  flex: 1;
  min-width: 6rem;
}
.hidden-toggle {
  display: flex;
  align-items: center;
  gap: 0.3rem;
  color: var(--muted);
  font-size: 0.875rem;
}
.entries {
  list-style: none;
  margin: 0;
  padding: 0.3rem;
  overflow-y: auto;
  min-height: 8rem;
  flex: 1;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: var(--bg);
}
.entries:focus-visible {
  outline: 2px solid var(--accent);
}
.entries li {
  display: flex;
  align-items: baseline;
  gap: 0.5rem;
  padding: 0.3rem 0.5rem;
  border-radius: 6px;
  cursor: pointer;
  min-width: 0;
}
.entries li.on {
  outline: 1px solid var(--accent);
  background: var(--panel);
}
.entries li.unreadable .name {
  color: var(--muted);
}
.name {
  font-family: var(--mono);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}
.badge {
  font-size: 0.6875rem;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  padding: 0 0.35rem;
  border-radius: 4px;
  border: 1px solid var(--ok);
  color: var(--ok);
}
.muted {
  color: var(--muted);
  font-size: 0.8125rem;
}
.entries li.none {
  display: block;
  color: var(--muted);
  cursor: default;
}
footer {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}
.target {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  direction: rtl;
  text-align: left;
  font-family: var(--mono);
  font-size: 0.8125rem;
  color: var(--muted);
}
.error {
  margin: 0;
  color: var(--error);
}
/* CW-UX-08: on short viewports the vh gutters eat the screen - collapse them
   to a constant and tighten the cap so the dialog's own scroll stays visible.
   UX-12: short — height axis of the shared scale (App.vue header). */
@media (max-height: 480px) {
  .backdrop {
    padding: 1rem;
  }
  .picker {
    max-height: calc(100dvh - 1rem);
  }
}
@media (pointer: coarse) {
  .entries li {
    min-height: 44px;
    align-items: center;
  }
}
/* UX-12: narrow — the dialog is the screen, with its buttons at the bottom. */
@media (max-width: 600px) {
  .backdrop {
    padding: 0;
  }
  .picker {
    width: 100%;
    height: 100dvh;
    max-height: none;
    border: 0;
    border-radius: 0;
  }
  .entries {
    min-height: 5rem;
  }
}
</style>
