<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { useDialog } from '../../lib/useDialog'
import { useRouter } from 'vue-router'
import { commandName, worksHere } from '../../lib/commandRows'
import { oneLine } from '../../lib/format'
import { bindingFor, captureActive, matchesBinding } from '../../lib/keymap'
import { PANEL_LABELS, PANELS, usePanelsStore } from '../../stores/agents/panels'
import { useLayoutStore } from '../../stores/layout'
import { useConnectionStore } from '../../stores/connection'
import { describe, restoredPrompt, useSessionStore, type CommandInfo } from '../../stores/session'
import { useNewSessionStore } from '../../stores/newSession'
import { useSessionsStore } from '../../stores/sessions'
import { useSettingsStore } from '../../stores/settings'
import { clearPromptHistory } from '../../stores/promptHistory'
import { readJson, writeJson } from '../../stores/storage'
import { PERMISSION_MODES } from '../../lib/permissionModes'
import type { PermissionMode } from '../../protocol/generated'

/**
 * The command palette (rebindable, default Ctrl/⌘K — see `lib/keymap`;
 * roadmap O-6c, Appendix O §7.4, the TUI's
 * `PaletteAction` categories): jump to a session, start one, open a panel,
 * change how the page looks, stop the turn or change the mode of the session on
 * screen, and run its commands — the server's catalogue, so what the page can do
 * for a command it offers here too. One that takes no argument runs at once, one
 * that does is put in the composer. What this principal may not do is not
 * offered. Typing narrows the list (every word must appear); without a word the
 * ones used last come first. Arrows move, Enter picks, Escape closes.
 */
const props = defineProps<{ sessionId: string | null }>()

interface Entry {
  id: string
  /** Chrome group label — rendered, filtered, and translated with the entry. */
  group: string
  label: string
  hint?: string
  /** Other words it is found by. */
  also?: string
  /** It opens a dialog of its own, so the palette gets out of the way first. */
  closesFirst?: boolean
  run: () => unknown
}

/** Entry ids used last, newest first. Sessions are left out, being listed by activity, and so are modes. */
const RECENT_KEY = 'paletteRecent'
const RECENT_MAX = 8
const storedRecent = readJson<unknown>(RECENT_KEY, [])
const recent = ref<string[]>(Array.isArray(storedRecent) ? storedRecent.filter((id): id is string => typeof id === 'string' && isKept(id)).slice(0, RECENT_MAX) : [])

/** A mode is chosen for one session: first in the list, it would be one Enter away in the next. */
function isKept(id: string): boolean {
  return !id.startsWith('session-') && !id.startsWith('mode-')
}

function remember(id: string): void {
  if (!isKept(id)) return
  recent.value = [id, ...recent.value.filter((known) => known !== id)].slice(0, RECENT_MAX)
  writeJson(RECENT_KEY, recent.value)
}

const connection = useConnectionStore()
const mayWrite = computed(() => !connection.hello || connection.scopes.includes('write'))

/** The modes this server admits; none until it has said so. */
const modes = ref<readonly PermissionMode[]>([])

async function askModes(): Promise<void> {
  if (!connection.connected || !mayWrite.value) return
  try {
    modes.value = (await connection.request('server.info', {})).permissionModes ?? []
  } catch {
    modes.value = []
  }
}

const panels = usePanelsStore()
const sessions = useSessionsStore()
const layout = useLayoutStore()
const settings = useSettingsStore()
const newSessionFlow = useNewSessionStore()
const router = useRouter()
const query = ref('')
const selected = ref(0)
const error = ref<string | null>(null)
// n59: a background command.list failure rides the SAME alert line — the
// commands group vanishing is then explained, not silent. The store keeps the
// state across opens; the local `error` stays transient (cleared on open/pick).
const commandsUnavailable = computed<string | null>(() =>
  props.sessionId === null ? null : useSessionStore(props.sessionId).commandsError,
)
const input = ref<HTMLInputElement | null>(null)
const paletteEl = ref<HTMLElement | null>(null)
// CW-UX-07: the palette keeps its own Escape (the input's handler) and its
// open-focus on the filter field; the spine adds the Tab trap that stops the
// keyboard walking into the page behind a modal dialog, and the restore on
// close.
const dialog = useDialog({
  panel: paletteEl,
  open: () => panels.paletteOpen,
  handleEscape: false,
  focusOn: () => input.value ?? undefined,
})

const entries = computed<Entry[]>(() => {
  const list: Entry[] = []
  const actionsGroup = t('web.panels.palette_group_actions')
  if (mayWrite.value) {
    list.push({ id: 'new-session', group: actionsGroup, label: newSessionFlow.canBrowse ? t('web.panels.palette_new_browse') : t('web.panels.palette_new'), hint: newSessionFlow.canBrowse ? t('web.panels.palette_new_hint') : undefined, closesFirst: true, run: () => newSession(false) })
    list.push({ id: 'new-incognito', group: actionsGroup, label: t('web.panels.palette_incognito'), hint: t('web.chrome.sidebar.incognito_hint'), closesFirst: true, run: () => newSession(true) })
  }
  list.push({ id: 'theme', group: actionsGroup, label: t('web.panels.palette_theme', { theme: settings.theme }), run: () => settings.cycleTheme() })
  list.push({ id: 'diff-style', group: actionsGroup, label: t('web.panels.palette_diff', { style: settings.diffStyle }), run: () => settings.cycleDiffStyle() })
  list.push({ id: 'grid', group: actionsGroup, label: t('web.panels.palette_grid'), run: () => router.push({ name: 'grid' }) })
  list.push({ id: 'approvals', group: actionsGroup, label: t('web.panels.palette_approvals'), closesFirst: true, run: () => { layout.approvalsOpen = true } })
  list.push({ id: 'clear-history', group: actionsGroup, label: t('web.panels.palette_clear'), hint: t('web.panels.palette_clear_hint'), run: clearHistory })
  list.push({ id: 'panels', group: actionsGroup, label: panels.open ? t('web.panels.palette_panels_close') : t('web.panels.palette_panels_open'), run: () => panels.toggle() })
  for (const panel of PANELS) {
    list.push({ id: `panel-${panel}`, group: t('web.panels.palette_group_panels'), label: t('web.panels.palette_panel_entry', { label: PANEL_LABELS[panel] }), run: () => panels.show(panel) })
  }
  if (props.sessionId !== null) {
    const session = useSessionStore(props.sessionId)
    const mayChange = mayWrite.value && session.readOnly === null
    if (mayChange) {
      if (session.busy) {
        list.push({ id: 'stop', group: actionsGroup, label: t('web.composer.stop'), run: () => session.cancel('hard') })
        list.push({ id: 'stop-soft', group: actionsGroup, label: t('web.composer.stop_after_step'), hint: t('web.composer.stop_after_step_title'), run: () => session.cancel('soft') })
      }
      const current = session.state.permissionMode ?? 'default'
      const planning = current === 'plan'
      list.push({ id: 'plan', group: actionsGroup, label: planning ? t('web.panels.palette_plan_off') : t('web.panels.palette_plan_on'), run: () => session.setMode(planning ? 'default' : 'plan') })
      for (const mode of PERMISSION_MODES) {
        if (mode !== current && modes.value.includes(mode)) list.push({ id: `mode-${mode}`, group: actionsGroup, label: t('web.panels.palette_mode', { mode }), run: () => changeMode(session, mode) })
      }
    }
    for (const command of session.commands) {
      if (!worksHere(command) || (command.scope !== 'read' && !mayChange)) continue
      const name = commandName(command)
      const typed = command.slash === false ? (command.label ?? name) : `/${name}`
      list.push({
        id: `cmd-${name}`,
        group: t('web.panels.palette_group_commands'),
        label: typed,
        hint: [command.argumentHint, command.description].filter((part) => part).join(' — '),
        also: [command.label, ...(command.aliases ?? [])].join(' '),
        closesFirst: command.action !== undefined,
        run: () => runCommand(command),
      })
    }
  }
  for (const summary of sessions.items) {
    if (summary.id === props.sessionId) continue
    list.push({
      id: `session-${summary.id}`,
      group: t('web.panels.palette_group_sessions'),
      label: summary.name || (summary.preview ? oneLine(summary.preview, 60) : summary.id),
      hint: summary.status === 'closed' ? '' : summary.status.replace('_', ' '),
      run: () => router.push({ name: 'session', params: { id: summary.id } }),
    })
  }
  return list
})

const shown = computed(() => {
  const words = query.value.toLowerCase().split(/\s+/).filter((word) => word !== '')
  if (words.length === 0) {
    const used = recent.value.flatMap((id) => entries.value.filter((entry) => entry.id === id))
    return [...used, ...entries.value.filter((entry) => !recent.value.includes(entry.id))]
  }
  return entries.value.filter((entry) => {
    const haystack = `${entry.group} ${entry.label} ${entry.hint ?? ''} ${entry.also ?? ''}`.toLowerCase()
    return words.every((word) => haystack.includes(word))
  })
})

const listEl = ref<HTMLElement | null>(null)

watch(query, () => {
  selected.value = 0
})

watch(() => panels.paletteOpen, async (open) => {
  if (!open) return
  query.value = ''
  error.value = null
  selected.value = 0
  void askModes()
  await nextTick()
  input.value?.focus()
})

/** As the terminal does, ask again before the mode in which nothing asks. */
async function changeMode(session: ReturnType<typeof useSessionStore>, mode: PermissionMode): Promise<void> {
  if (mode === 'bypass-permissions' && !window.confirm(t('web.panels.palette_bypass_confirm', { mode }))) return
  await session.setMode(mode)
}

async function newSession(incognito: boolean): Promise<void> {
  const summary = await newSessionFlow.start(incognito)
  if (summary) await router.push({ name: 'session', params: { id: summary.id } })
}

/**
 * WEB-6-P2: the README advertised a prompt-history clear "any time without
 * signing out" while the only caller was `logout()`. This is the UI: the
 * confirm is deliberate — the ring is the only local record of what was typed
 * in this browser, and the clear reaches every open tab.
 */
function clearHistory(): void {
  if (window.confirm(t('web.panels.palette_clear_confirm'))) clearPromptHistory()
}

async function runCommand(command: CommandInfo): Promise<void> {
  // The page may show another session by the time the answer comes.
  const id = props.sessionId
  if (id === null) return
  const name = commandName(command)
  if (command.argumentHint && command.action === undefined) {
    // It needs an argument: hand it to the composer to finish.
    layout.setDraft(id, `/${name} `)
    return
  }
  // `/undo` hands back the prompt it took out, to edit and send again.
  const prompt = restoredPrompt(await useSessionStore(id).send(`/${name}`))
  if (prompt !== '') layout.setDraft(id, prompt)
}

async function pick(entry: Entry | undefined): Promise<void> {
  if (!entry) return
  error.value = null
  remember(entry.id)
  if (entry.closesFirst) {
    panels.togglePalette(false)
    // Closed for good, focus given back: the dialog takes it from there.
    await nextTick()
  }
  try {
    await entry.run()
    if (!entry.closesFirst) panels.togglePalette(false)
  } catch (failure) {
    panels.togglePalette(true)
    await nextTick()
    error.value = describe(failure)
  }
}

/** The pointer already has its row in view; the arrows bring theirs there. */
async function step(by: number): Promise<void> {
  const n = shown.value.length
  if (n === 0) return
  selected.value = (selected.value + by + n) % n
  await nextTick()
  listEl.value?.querySelector('[aria-selected="true"]')?.scrollIntoView?.({ block: 'nearest' })
}

function onInputKey(event: KeyboardEvent): void {
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    void step(event.key === 'ArrowDown' ? 1 : -1)
  } else if (event.key === 'Enter') {
    event.preventDefault()
    void pick(shown.value[selected.value])
  } else if (event.key === 'Escape') {
    event.preventDefault()
    panels.togglePalette(false)
  }
}

function onGlobalKey(event: KeyboardEvent): void {
  if (captureActive()) return
  if (matchesBinding(event, bindingFor('palette'))) {
    event.preventDefault()
    panels.togglePalette()
  }
}

onMounted(() => window.addEventListener('keydown', onGlobalKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onGlobalKey))
</script>

<template>
  <div v-if="panels.paletteOpen" class="backdrop" data-testid="palette-backdrop" @click.self="panels.togglePalette(false)">
    <div ref="paletteEl" class="palette" role="dialog" aria-modal="true" :aria-label="t('web.panels.palette_aria')" data-testid="command-palette" @keydown="dialog.onKeydown">
      <input
        ref="input"
        v-model="query"
        type="text"
        :placeholder="t('web.panels.palette_ph')"
        :aria-label="t('web.panels.palette_search_aria')"
        role="combobox"
        aria-controls="palette-list"
        :aria-expanded="true"
        :aria-activedescendant="shown[selected] ? `palette-${shown[selected]!.id}` : undefined"
        data-testid="palette-input"
        @keydown="onInputKey"
      >
      <p v-if="error || commandsUnavailable" class="error" role="alert">{{ error || commandsUnavailable }}</p>
      <ul id="palette-list" ref="listEl" role="listbox">
        <li
          v-for="(entry, i) in shown"
          :id="`palette-${entry.id}`"
          :key="entry.id"
          role="option"
          :aria-selected="i === selected"
          :class="{ on: i === selected }"
          data-testid="palette-entry"
          :data-entry="entry.id"
          @mousemove="selected = i"
          @mousedown.prevent="pick(entry)"
        >
          <span class="group">{{ entry.group }}</span>
          <span class="label">{{ entry.label }}</span>
          <span v-if="entry.hint" class="hint">{{ entry.hint }}</span>
        </li>
        <li v-if="shown.length === 0" class="none">{{ t('web.panels.palette_empty') }}</li>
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
.palette {
  width: min(36rem, 100%);
  max-height: min(70vh, calc(100dvh - 2rem));
  display: flex;
  flex-direction: column;
  background: var(--panel);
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
  outline: none;
}
/* MA-35: this block deleted the focus ring and nothing replaced it — the global
   tokens.css rule cannot win here (same specificity, injected earlier). */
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
li {
  display: grid;
  grid-template-columns: 5.5rem auto 1fr;
  gap: 0.6rem;
  align-items: baseline;
  padding: 0.35rem 0.5rem;
  border-radius: 6px;
  cursor: pointer;
  min-width: 0;
}
li.on {
  background: var(--bg);
  outline: 1px solid var(--accent);
}
.group {
  font-size: 0.75rem;
  text-transform: uppercase;
  color: var(--muted);
}
.label {
  white-space: nowrap;
}
.hint {
  color: var(--muted);
  font-size: 0.8125rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}
.none {
  display: block;
  color: var(--muted);
  cursor: default;
}
.error {
  margin: 0.4rem 0.8rem 0;
  color: var(--error);
  font-size: 0.875rem;
}
@media (max-width: 760px) {
  /* UX-12: medium */
  li {
    grid-template-columns: auto 1fr;
  }
  .group {
    display: none;
  }
}
/* CW-UX-08: on short viewports the vh gutters eat the screen - collapse them
   to a constant and tighten the cap so the dialog's own scroll stays visible.
   UX-12: short — height axis of the shared scale (App.vue header). */
@media (max-height: 480px) {
  .backdrop {
    padding: 1rem;
  }
  .palette {
    max-height: calc(100dvh - 1rem);
  }
}
</style>
