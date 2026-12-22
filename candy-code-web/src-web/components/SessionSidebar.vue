<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { ago, oneLine, sessionStatus, spendLabel } from '../lib/format'
import { provideClientAction } from '../lib/clientActions'
import { t } from '../lib/i18n'
import type { SessionSummary } from '../protocol/generated'
import { ProtocolError } from '../protocol/jsonrpc'
import { useSlowPending } from '../lib/slowPending'
import { useDialog } from '../lib/useDialog'
import { useApprovalsStore } from '../stores/approvals'
import { useConnectionStore } from '../stores/connection'
import { useLayoutStore } from '../stores/layout'
import { useNewSessionStore } from '../stores/newSession'
import { usePanelsStore } from '../stores/agents/panels'
import { directoryOf, useSessionsStore, type SessionShareRow } from '../stores/sessions'
import { treeKey, useSessionTreeStore, type TreeRow } from '../stores/sessionTree'
import SessionTree from './SessionTree.vue'

const props = defineProps<{ activeId: string | null }>()

const sessions = useSessionsStore()
const approvals = useApprovalsStore()
const connection = useConnectionStore()
const layout = useLayoutStore()
const newSession = useNewSessionStore()
const panels = usePanelsStore()
const tree = useSessionTreeStore()
const router = useRouter()
const filter = ref('')
const creating = ref(false)
/** MA-36: which button was pressed, so only that one takes the busy verb. */
const createKind = ref<'plain' | 'incognito'>('plain')
const slowCreating = useSlowPending(() => creating.value)
const error = ref<string | null>(null)
/** WEB-1a: the session whose row action menu is open, at most one at a time. */
const menuFor = ref<string | null>(null)
/**
 * CW-EU-01 (web seat for session.import): the file picker is driven by the
 * Import button through this hidden input — the input itself is never in
 * the tab order, and its value is cleared after every attempt so re-picking
 * the same file still fires change.
 */
const fileInput = ref<HTMLInputElement | null>(null)
const importing = ref(false)

/**
 * MA-32: the menu had no dismissal beyond its own toggle — a click anywhere else left it
 * open (and open menus swallow the row underneath them visually). The document listens
 * while a menu is up; clicks inside the open row (trigger or items) belong to that row's
 * own handlers. Test specs dispatch `click` without pointerdown, so the pinned menu
 * flows in the specs are untouched.
 */
function onDocPointer(event: PointerEvent): void {
  if (menuFor.value === null) return
  const target = event.target
  if (target instanceof Element && target.closest('.row.open') !== null) return
  menuFor.value = null
}

/**
 * MA-32: opening a menu by keyboard or click lands the focus on its first item, and the
 * arrows/Tab walk it (Escape already closes, from the sidebar's own onKey, which stands
 * down from j/k while a menu is open).
 */
async function revealMenu(id: string): Promise<void> {
  await nextTick()
  const menu = document.querySelector<HTMLElement>(`[data-menu-owner="${id}"]`)
  menu?.querySelector<HTMLElement>('[role="menuitem"]')?.focus()
}

watch(menuFor, (id) => {
  if (id !== null) void revealMenu(id)
})

function onMenuKey(event: KeyboardEvent): void {
  const menu = event.currentTarget
  if (!(menu instanceof HTMLElement)) return
  const items = [...menu.querySelectorAll<HTMLElement>('[role="menuitem"]')]
  if (items.length === 0) return
  const at = items.indexOf(document.activeElement as HTMLElement)
  if (event.key === 'ArrowDown') {
    event.preventDefault()
    items[(at + 1) % items.length]?.focus()
  } else if (event.key === 'ArrowUp') {
    event.preventDefault()
    items[(at - 1 + items.length) % items.length]?.focus()
  } else if (event.key === 'Home') {
    event.preventDefault()
    items[0]?.focus()
  } else if (event.key === 'End') {
    event.preventDefault()
    items[items.length - 1]?.focus()
  } else if (event.key === 'Tab') {
    // Tabbing out of the menu closes it, as WAI-ARIA menu pattern expects; focus moves on.
    menuFor.value = null
  }
}
/**
 * C-SES-7.e: the tray toggle drives the store (which re-reads the server);
 * the v-model write is the async reload itself, never a local sweep.
 */
const trayShown = computed({
  get: () => sessions.showArchived,
  set: (on: boolean) => void sessions.setShowArchived(on),
})

/** C-WEB-3.e: `session.share` / `session.unshare` are write-scoped; a read-only connection sees neither item. */
const canWrite = computed(() => connection.scopes.includes('write'))

/**
 * C-WEB-3.e: the just-published link, held in this dialog state only — the
 * token is never written to localStorage or sessionStorage; the server's
 * `session.shares` listing is the record.
 */
const shareDialog = ref<{ url: string; expiresAt: number } | null>(null)
/** The session about to be published: the same dialog, asking how long the link is to work. */
const shareAsk = ref<SessionSummary | null>(null)
const SHARE_DAYS = [1, 7, 30, 90, 365]
/** The server's own default, picked beforehand. */
const shareDays = ref(7)
const sharing = ref(false)
const shareDaysSelect = ref<HTMLElement | null>(null)
const shareCopied = ref(false)
/** MA-33: the dialog itself and its copy button, for the reveal after publishing. */
const sharePanel = ref<HTMLElement | null>(null)
const shareCopyButton = ref<HTMLElement | null>(null)
// CW-UX-07: the share dialog carries the modal spine now — Tab trap, opener
// restore on close, focus-on-open matching MA-33's copy-button landing.
// Escape stays owned by the sidebar's own onKey (the nav-level handler the
// pinned menu/share flows already answer).
const dialog = useDialog({
  panel: sharePanel,
  open: () => shareDialog.value !== null || shareAsk.value !== null,
  handleEscape: false,
  focusOn: () => shareCopyButton.value ?? shareDaysSelect.value ?? undefined,
})

const EXPORT_EXTENSIONS: Record<'markdown' | 'json' | 'text', string> = { markdown: 'md', json: 'json', text: 'txt' }

/**
 * C-SES-2.c: a non-empty filter lists what the SERVER ranked — typing routes
 * through `session.list {find}` (names, then what was said) via
 * the store's debounced `search()`, so matches in sessions that never made
 * the cached page are findable and body-only matches are not silently lost
 * the way the old client-side str filter dropped them.
 *
 * A hit is a row as it was when the search ran; what the index has heard of
 * the session since (its status, a new name) goes over it.
 */
const matching = computed<SessionSummary[]>(() => pinnedFirst(filter.value.trim() === '' ? sessions.items : (sessions.searchResults ?? []).map((hit) => ({ ...hit, ...sessions.byId[hit.id], snippet: hit.snippet }))))

/** As the terminal's list has them, in a search too; else the order stays. The server sorts the same way, over the pages not loaded here. */
function pinnedFirst(list: SessionSummary[]): SessionSummary[] {
  return [...list.filter((summary) => summary.pinned === true), ...list.filter((summary) => summary.pinned !== true)]
}

/** The git branch picked, empty for all: of the branches the sessions here started on. */
const branch = ref('')
const branches = computed(() => [...new Set(sessions.items.flatMap((summary) => (summary.branch ? [summary.branch] : [])))].sort((a, b) => a.localeCompare(b)))
/** A choice only where it would leave something out. */
const branchChoice = computed(() => branches.value.length > 1 || (branches.value.length === 1 && sessions.items.some((summary) => !summary.branch)))
/** The last session of the branch picked may go: then all are shown again. */
const onBranch = computed({
  get: () => (branchChoice.value && branches.value.includes(branch.value) ? branch.value : ''),
  set: (name: string) => { branch.value = name },
})
const shown = computed(() => (onBranch.value === '' ? matching.value : matching.value.filter((summary) => summary.branch === onBranch.value)))
watch([filter, () => tree.showNested, () => sessions.showArchived], ([term, nested]) => sessions.search(term, nested))
// A search the lost connection refused is put again by the one that follows.
watch(() => connection.connected, (on) => {
  if (on && sessions.searchError !== null) sessions.search(filter.value, tree.showNested)
})

/**
 * "Show sub-agents": the list becomes a tree (WAI-ARIA tree pattern) with one
 * tab stop. Its lines, sessions and runs alike, are siblings that say their
 * level, so what the keys walk is this one flat list.
 */
interface TreeLine {
  key: string
  parent: string | null
  expanded?: boolean
  row?: TreeRow
}
/** How often what is unfolded is read again while the page is on screen. */
const TREE_REFRESH_MS = 5000
const listElement = ref<HTMLElement | null>(null)
/** The line the keys are on. */
const focusKey = ref<string | null>(null)
const now = ref(Date.now())
const lines = computed<TreeLine[]>(() =>
  !tree.showNested ? [] : shown.value.flatMap((summary) => [
    { key: summary.id, parent: null, expanded: tree.tally(summary).total > 0 ? tree.isExpanded(summary.id) : undefined },
    ...tree.rowsOf(summary.id).map((row) => ({ key: row.key, parent: treeKey(row.sessionId, row.parentRunId), expanded: row.expanded, row })),
  ]),
)
const activeKey = computed(() => (props.activeId === null ? null : panels.agentId !== null && panels.sessionId === props.activeId ? treeKey(props.activeId, panels.agentId) : props.activeId))
const tabStop = computed(() => {
  const has = (key: string | null): boolean => key !== null && lines.value.some((line) => line.key === key)
  return has(focusKey.value) ? focusKey.value : has(activeKey.value) ? activeKey.value : has(props.activeId) ? props.activeId : lines.value[0]?.key ?? null
})

function lineElement(key: string): HTMLElement | undefined {
  return [...(listElement.value?.querySelectorAll<HTMLElement>('[data-tree-key]') ?? [])].find((line) => line.dataset.treeKey === key)
}

function focusLine(line: TreeLine | undefined): void {
  if (line === undefined) return
  focusKey.value = line.key
  void nextTick(() => lineElement(line.key)?.focus())
}

/** The line that had the focus went (folded away, or "show more" gave way to runs): its place keeps it. */
watch(lines, (next, before) => {
  const at = before.findIndex((line) => line.key === focusKey.value)
  if (at < 0 || next.some((line) => line.key === focusKey.value)) return
  if (listElement.value?.contains(document.activeElement)) focusLine(next[Math.min(at, next.length - 1)])
})

function toggleLine(line: TreeLine): void {
  if (line.expanded === undefined) return
  if (line.row === undefined) tree.toggle(line.key)
  else if (line.row.run !== null) tree.toggle(line.row.sessionId, line.row.run.runId)
}

function toggleFrom(key: string): void {
  const line = lines.value.find((other) => other.key === key)
  if (line === undefined) return
  focusLine(line)
  toggleLine(line)
}

function busyLine(row: TreeRow): boolean {
  if (row.run === null) return tree.branch(row.sessionId, row.parentRunId)?.loading === true
  return tree.branch(row.sessionId, row.run.runId)?.loading === true
}

/** A run opens in its session's Agents panel; one whose log is gone but whose saved session is not, as that. */
async function openRow(row: TreeRow): Promise<void> {
  const run = row.run
  if (run === null) {
    void tree.more(row.sessionId, row.parentRunId)
    return
  }
  if (run.transcript === 'expired' && run.childSessionId !== null) {
    open(run.childSessionId)
    return
  }
  layout.toggleSidebar(false)
  if (run.kind === 'workflow') {
    await router.push({ name: 'session', params: { id: row.sessionId } })
    panels.show('workflows')
    return
  }
  await router.push({ name: 'run', params: { id: row.sessionId, runId: run.runId } })
  // Again for a run whose address was already there: its view may have been closed.
  panels.openAgent(run.runId, row.sessionId)
}

function onTreeKey(event: KeyboardEvent): void {
  if (!tree.showNested || menuFor.value !== null || event.altKey || event.ctrlKey || event.metaKey) return
  const target = event.target
  if (!(target instanceof HTMLElement)) return
  const key = target.closest<HTMLElement>('[data-tree-key]')?.dataset.treeKey
  const at = lines.value.findIndex((line) => line.key === key)
  const line = lines.value[at]
  if (line === undefined) return
  if (event.key === 'ContextMenu' || (event.key === 'F10' && event.shiftKey)) {
    if (line.row !== undefined) return
    event.preventDefault()
    menuFor.value = line.key
    return
  }
  if (event.shiftKey) return
  switch (event.key) {
    case 'ArrowDown':
      focusLine(lines.value[at + 1])
      break
    case 'ArrowUp':
      focusLine(lines.value[at - 1])
      break
    case 'Home':
      focusLine(lines.value[0])
      break
    case 'End':
      focusLine(lines.value[lines.value.length - 1])
      break
    case 'ArrowRight':
      if (line.expanded === false) toggleLine(line)
      else if (line.expanded === true && lines.value[at + 1]?.parent === line.key) focusLine(lines.value[at + 1])
      break
    case 'ArrowLeft':
      if (line.expanded === true) toggleLine(line)
      else focusLine(lines.value.find((other) => other.key === line.parent))
      break
    case 'Enter':
      // A button the mouse left the focus on answers for itself.
      if (target.closest('button') !== null) return
      if (line.row !== undefined) void openRow(line.row)
      else open(line.key)
      break
    default:
      return
  }
  event.preventDefault()
}

function onTreeFocus(event: FocusEvent): void {
  const key = event.target instanceof HTMLElement ? event.target.closest<HTMLElement>('[data-tree-key]')?.dataset.treeKey : undefined
  if (key !== undefined) focusKey.value = key
}

function runsLabel(summary: SessionSummary): string {
  const { total, running } = tree.tally(summary)
  return (total === 1 ? t('web.agents.runs_one', { n: total }) : t('web.agents.runs_other', { n: total })) + (running > 0 ? t('web.agents.runs_going', { n: running }) : '')
}

let treeClock: ReturnType<typeof setInterval> | null = null
watch(() => tree.showNested, (on) => {
  if (treeClock !== null) clearInterval(treeClock)
  treeClock = !on ? null : setInterval(() => {
    if (document.visibilityState === 'hidden') return
    now.value = Date.now()
    tree.refreshVisible(shown.value.map((summary) => summary.id))
  }, TREE_REFRESH_MS)
}, { immediate: true })

/** The row's spend, in the TUI's lower-bound form; empty when none is recorded. */
function spendFor(summary: SessionSummary): string {
  return summary.spentUsd === null || summary.spentUsd === undefined
    ? ''
    : spendLabel(summary.spentUsd, summary.spendUnpriced === true)
}

function title(summary: SessionSummary): string {
  return summary.name || (summary.preview ? oneLine(summary.preview, 48) : summary.id)
}

/** The directory a session runs in, when it is not the server's own root. */
function elsewhere(summary: SessionSummary): string | null {
  const directory = directoryOf(summary, connection.hello?.server.root)
  return directory === undefined ? null : directory.split('/').filter((part) => part !== '').pop() ?? directory
}

/** Whether another directory's workspace host answered for the row: only then is there a host to close. */
function hosted(summary: SessionSummary): boolean {
  return summary.root !== undefined && elsewhere(summary) !== null
}

function open(id: string): void {
  layout.toggleSidebar(false)
  void router.push({ name: 'session', params: { id } })
}

async function create(incognito = false): Promise<void> {
  if (creating.value) return
  creating.value = true
  createKind.value = incognito ? 'incognito' : 'plain'
  error.value = null
  try {
    const summary = await newSession.start(incognito)
    if (summary) open(summary.id)
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : String(failure)
  } finally {
    creating.value = false
  }
}

/**
 * CW-EU-01/CWPM-3 (web seat for session.import): upload a transcript file
 * and follow the minted session, exactly as a creation does. The server
 * detects the source format from the content and idempotency rides the
 * protocol lane's keying; a refusal lands in the sidebar's one error line.
 */
function pickTranscript(): void {
  fileInput.value?.click()
}

async function importTranscript(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  if (!file || importing.value) return
  importing.value = true
  error.value = null
  try {
    const content = await file.text()
    const summary = await connection.request('session.import', { content, name: file.name })
    if (summary) open(summary.id)
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : String(failure)
  } finally {
    importing.value = false
  }
}

/** Run a menu action, landing any refusal in the sidebar's one error line. */
async function act(action: () => Promise<unknown>): Promise<void> {
  error.value = null
  try {
    await action()
  } catch (failure) {
    error.value = failure instanceof Error ? failure.message : String(failure)
  }
}

/** WEB-1a: fork on the server and follow the new session, as a creation does. */
async function fork(summary: SessionSummary): Promise<void> {
  menuFor.value = null
  await act(async () => {
    const forked = await sessions.fork(summary.id)
    open(forked.id)
  })
}

async function closeRow(summary: SessionSummary): Promise<void> {
  menuFor.value = null
  await act(() => sessions.close(summary.id))
}

/**
 * C-SES-7.e: the archive tray's two row actions. `session.archive` /
 * `session.unarchive` are write-scoped and idempotent, and the store applies
 * the tray law to the answer — an archived row disappears while the tray is
 * hidden, exactly as the server's default listing will hide it.
 */
async function archiveRow(summary: SessionSummary): Promise<void> {
  menuFor.value = null
  await act(() => sessions.archive(summary.id))
}

async function restoreRow(summary: SessionSummary): Promise<void> {
  menuFor.value = null
  await act(() => sessions.unarchive(summary.id))
}

/**
 * C-WEB-3.d: stop the workspace host of a root that is not the server's own.
 * The first confirm is the ask. When the server refuses because one of the
 * host's turns is still running (`turn_running`), a second confirm retries
 * with force; anything else lands in the sidebar's one error line.
 */
async function closeHost(summary: SessionSummary): Promise<void> {
  menuFor.value = null
  const root = summary.root
  if (!root) return
  if (!window.confirm(t('web.chrome.sidebar.close_host_confirm', { root }))) return
  await act(async () => {
    try {
      await sessions.closeRoot(root)
    } catch (failure) {
      if (!(failure instanceof ProtocolError) || failure.kind !== 'turn_running') throw failure
      if (!window.confirm(t('web.chrome.sidebar.close_host_turn_confirm'))) return
      await sessions.closeRoot(root, true)
    }
  })
}

/** WEB-1a: delete is the one destructive row action — it asks first. */
async function removeRow(summary: SessionSummary): Promise<void> {
  menuFor.value = null
  if (!window.confirm(t('web.chrome.sidebar.delete_confirm', { name: title(summary) }))) return
  await act(async () => {
    try {
      await sessions.remove(summary.id)
    } catch (failure) {
      if (!(failure instanceof ProtocolError) || failure.kind !== 'turn_running') throw failure
      if (!window.confirm(t('web.chrome.sidebar.delete_turn_confirm', { name: title(summary) }))) return
      await sessions.remove(summary.id, true)
    }
  })
}

async function renameRow(summary: SessionSummary): Promise<void> {
  menuFor.value = null
  const name = window.prompt(t('web.views.session.rename_prompt'), summary.name ?? '')?.trim() ?? ''
  if (name !== '') await act(() => sessions.rename(summary.id, name))
}

async function pinRow(summary: SessionSummary): Promise<void> {
  menuFor.value = null
  await act(() => sessions.pin(summary.id, summary.pinned !== true))
}

async function exportRow(summary: SessionSummary, format: 'markdown' | 'json' | 'text'): Promise<void> {
  menuFor.value = null
  await act(async () => {
    const result = await sessions.exportTranscript(summary.id, format)
    download(`session-${summary.id}.${EXPORT_EXTENSIONS[format]}`, result.content)
  })
}

/**
 * The live share pages of one row, straight from the store's server
 * listing. Gated on the write scope like the menu item itself: revoking is
 * a write call, so a read-only connection is not shown a door it cannot open.
 */
function shareRows(summary: SessionSummary): SessionShareRow[] {
  return canWrite.value ? sessions.sharesBySession[summary.id] ?? [] : []
}

/**
 * `expiresAt` is unix seconds; a UTC ISO render keeps the stamp identical
 * wherever the page is opened (no locale- or timezone-dependent text).
 */
function expiryLabel(expiresAt: number): string {
  return new Date(expiresAt * 1000).toISOString().slice(0, 16).replace('T', ' ')
}

/** Ask before publishing: who can read it, and for how long. */
async function shareRow(summary: SessionSummary): Promise<void> {
  menuFor.value = null
  shareDialog.value = null
  shareCopied.value = false
  shareAsk.value = summary
  await revealShare()
}

/**
 * MA-33: the dialog stands at the bottom of a scrollable list and the sidebar
 * never moves: one that scrolled off-screen silently fails to exist.
 */
async function revealShare(): Promise<void> {
  await nextTick()
  // Optional-call: a missing scrollIntoView (some DOM shims) must not break the share
  // itself — the reveal is a progressive enhancement on top of the emitted dialog.
  sharePanel.value?.scrollIntoView?.({ block: 'nearest' })
}

/**
 * C-WEB-3.e: publish a share page and show its URL. The full token arrives
 * only in this response and renders as plain interpolation below — never
 * v-html, never a stored value.
 */
async function publishShare(): Promise<void> {
  const summary = shareAsk.value
  if (summary === null || sharing.value) return
  sharing.value = true
  await act(async () => {
    const result = await sessions.share(summary.id, shareDays.value)
    shareDialog.value = { url: `${window.location.origin}${result.path}`, expiresAt: result.expiresAt }
  })
  sharing.value = false
  shareAsk.value = null
  await revealShare()
  shareCopyButton.value?.focus()
}

/** C-WEB-3.e: revoke one listed share by its full token; the store re-reads the listing after. */
async function unshareRow(row: SessionShareRow): Promise<void> {
  menuFor.value = null
  await act(() => sessions.unshare(row.token))
}

function closeShareDialog(): void {
  shareDialog.value = null
  shareAsk.value = null
  shareCopied.value = false
}

/**
 * Copy the link when the browser offers a clipboard; without one (or on a
 * refusal) the URL stays on screen selectable — no claimed success.
 */
async function copyShareUrl(): Promise<void> {
  const url = shareDialog.value?.url
  if (!url || !navigator.clipboard) return
  try {
    await navigator.clipboard.writeText(url)
    shareCopied.value = true
  } catch {
    // A clipboard refusal keeps the dialog's text, selectable by hand.
  }
}

/**
 * Save exported text through a blob link: the browser downloads it, no
 * navigation. w2h M4: the URL is revoked when the next export replaces it
 * or the sidebar unmounts — revoking synchronously right after click() can
 * race the browser, which may not have read the blob yet.
 */
let downloadUrl: string | null = null

function download(filename: string, content: string): void {
  if (downloadUrl !== null) URL.revokeObjectURL(downloadUrl)
  downloadUrl = URL.createObjectURL(new Blob([content], { type: 'text/plain' }))
  const link = document.createElement('a')
  link.href = downloadUrl
  link.download = filename
  link.click()
}

const filterInput = ref<HTMLInputElement | null>(null)

/** The row a command means; one the list has not loaded is still named by its id. */
function rowOf(id: string): SessionSummary {
  const summary = sessions.byId[id]
  if (summary === undefined) throw new Error(t('web.actions.not_here'))
  return summary
}

provideClientAction('find-session', async ({ args }) => {
  layout.toggleSidebar(true)
  filter.value = args
  // Off-canvas the sidebar is inert until the drawer has opened.
  await nextTick()
  filterInput.value?.focus()
})
provideClientAction('pin-session', async ({ sessionId }) => {
  const summary = rowOf(sessionId)
  const pinned = summary.pinned !== true
  await sessions.pin(sessionId, pinned)
  return t(pinned ? 'web.actions.pinned' : 'web.actions.unpinned', { name: title(summary) })
})
provideClientAction('delete-session', ({ sessionId }) => removeRow(rowOf(sessionId)))
provideClientAction('export-session', ({ sessionId }) => exportRow(rowOf(sessionId), 'markdown'))
provideClientAction('share-session', async ({ sessionId }) => {
  const summary = rowOf(sessionId)
  // The dialog stands in here.
  layout.toggleSidebar(true)
  await shareRow(summary)
})

onMounted(() => document.addEventListener('pointerdown', onDocPointer))
onBeforeUnmount(() => {
  document.removeEventListener('pointerdown', onDocPointer)
  if (treeClock !== null) clearInterval(treeClock)
  if (downloadUrl !== null) URL.revokeObjectURL(downloadUrl)
})

/**
 * j / k move between sessions, as in a list view — but only for keyboard
 * navigation (ISS-053): what is typed into the filter box, the composer, or
 * any other editable target stays a keystroke there, and a modified key is
 * somebody else's shortcut. The same guard PermissionCard applies to y/a/n.
 */
function onKey(event: KeyboardEvent): void {
  if (event.key === 'Escape' && (shareDialog.value !== null || shareAsk.value !== null)) {
    closeShareDialog()
    return
  }
  if (event.key === 'Escape' && menuFor.value !== null) {
    if (tree.showNested) focusLine(lines.value.find((line) => line.key === menuFor.value))
    menuFor.value = null
    return
  }
  if (menuFor.value !== null) return // The menu owns the keys now; see onMenuKey.
  if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return
  const typedInto = event.target
  if (
    typedInto instanceof HTMLElement &&
    (typedInto.isContentEditable || typedInto.tagName === 'INPUT' || typedInto.tagName === 'TEXTAREA' || typedInto.tagName === 'SELECT')
  ) {
    return
  }
  if (event.key !== 'j' && event.key !== 'k') return
  const list = shown.value
  if (list.length === 0) return
  const at = list.findIndex((s) => s.id === props.activeId)
  const next = event.key === 'j' ? Math.min(list.length - 1, at + 1) : Math.max(0, at - 1)
  const target = list[next]
  if (target) open(target.id)
}
</script>

<template>
  <nav class="sidebar" :aria-label="t('web.chrome.sidebar.heading')" data-testid="sidebar" @keydown="onKey">
    <div class="top">
      <h2>{{ t('web.chrome.sidebar.heading') }}</h2>
      <!-- MA-36: the pressed button takes the busy verb after a short grace, and a
           disconnected server says why on the button instead of silently greying it. -->
      <button
        type="button"
        class="primary"
        :disabled="creating || !connection.connected"
        :aria-busy="creating"
        :title="connection.connected ? newSession.hint : t('web.chrome.banner.no_answer')"
        data-testid="new-session"
        @click="create()"
      >
        {{ createKind === 'plain' && slowCreating ? t('web.chrome.about.loading') : t('web.chrome.sidebar.new') }}
      </button>
      <button type="button" :disabled="creating || !connection.connected" :aria-busy="creating" :title="!connection.connected ? t('web.chrome.banner.no_answer') : t('web.chrome.sidebar.incognito_hint')" data-testid="new-incognito" @click="create(true)">{{ createKind === 'incognito' && slowCreating ? t('web.chrome.about.loading') : t('web.chrome.sidebar.incognito_button') }}</button>
      <!-- CW-EU-01: the import seat, mirroring the create pair's busy/disabled
           discipline; session.import is write-scoped, so a read-only
           connection is not shown a door it cannot open. -->
      <input ref="fileInput" type="file" accept=".json,.md,.txt" class="pick-file" data-testid="import-file" @change="importTranscript">
      <button v-if="canWrite" type="button" :disabled="importing || !connection.connected" :aria-busy="importing" :title="!connection.connected ? t('web.chrome.banner.no_answer') : t('web.chrome.sidebar.import_hint')" data-testid="import-session" @click="pickTranscript">{{ t('web.chrome.sidebar.import') }}</button>
    </div>
    <input ref="filterInput" v-model="filter" type="search" :placeholder="t('web.chrome.sidebar.filter_placeholder')" :aria-label="t('web.chrome.sidebar.filter_aria')">
    <label v-if="branchChoice" class="tray">{{ t('web.chrome.sidebar.branch_filter') }}
      <select v-model="onBranch" data-testid="branch-filter">
        <option value="">{{ t('web.chrome.sidebar.branch_all') }}</option>
        <option v-for="name in branches" :key="name" :value="name">{{ name }}</option>
      </select>
    </label>
    <!-- C-SES-7.e: the tray toggle drives the store's re-read of the server. -->
    <label class="tray"><input v-model="trayShown" type="checkbox" data-testid="show-archived"> {{ t('web.chrome.sidebar.show_archived') }}</label>
    <label class="tray"><input v-model="tree.showNested" type="checkbox" data-testid="show-nested"> {{ t('web.chrome.sidebar.show_nested') }}</label>
    <!-- One error line, three sources: an action refusal (local `error`), the
         store's listing failure (sessions.error) — a refused cold load must
         never leave the list area silent — or a search that failed, which is
         not "no matches". Raw server message, house precedent. -->
    <p v-if="error || sessions.error || sessions.searchError" class="error" role="alert" data-testid="sidebar-error">{{ error ?? sessions.error ?? sessions.searchError }}</p>
    <!-- M-21: a cold index must never read as an empty one — until the
         first list has landed (and unless the store itself reported a
         load failure) this row carries role=status. The "no sessions
         yet" claim below stays gated on sessions.loaded. -->
    <p v-if="!sessions.loaded && sessions.error === null" class="empty" role="status" data-testid="sidebar-loading">{{ t('web.chrome.sidebar.loading') }}</p>
    <p v-else-if="sessions.loaded && sessions.items.length === 0" class="empty">{{ t('web.chrome.sidebar.empty') }}</p>
    <p v-else-if="filter.trim() !== '' && !sessions.searching && sessions.searchError === null && shown.length === 0" class="empty" data-testid="search-empty">{{ matching.length === 0 ? t('web.chrome.sidebar.search_empty', { query: filter.trim() }) : t('web.chrome.sidebar.search_empty_branch', { query: filter.trim(), branch: onBranch }) }}</p>
    <!-- B-81 (CW-UX-A NIT-5): the list region itself carries the busy mark.
         Cold branch mirrors the m21 row's predicate byte-exactly (one state
         machine rules both surfaces); the searching branch marks stale rows
         non-final while a server query is in flight. An error refuses busy —
         the alert line at :432 names the failure instead. -->
    <ul
      ref="listElement"
      :role="tree.showNested ? 'tree' : undefined"
      :aria-label="tree.showNested ? t('web.chrome.sidebar.heading') : undefined"
      :aria-busy="sessions.searching || (!sessions.loaded && sessions.error === null)"
      data-testid="session-list"
      @keydown="onTreeKey"
      @focusin="onTreeFocus"
    >
      <template v-for="summary in shown" :key="summary.id">
      <li
        class="row"
        :class="{ open: menuFor === summary.id, branching: tree.showNested }"
        :role="tree.showNested ? 'treeitem' : undefined"
        :aria-level="tree.showNested ? 1 : undefined"
        :aria-expanded="tree.showNested && tree.tally(summary).total > 0 ? tree.isExpanded(summary.id) : undefined"
        :aria-busy="tree.showNested && tree.branch(summary.id)?.loading ? true : undefined"
        :tabindex="tree.showNested ? (summary.id === tabStop ? 0 : -1) : undefined"
        :data-tree-key="tree.showNested ? summary.id : undefined"
      >
        <template v-if="tree.showNested">
          <button v-if="tree.tally(summary).total > 0" type="button" class="expander" :class="{ going: tree.tally(summary).running > 0 }" tabindex="-1" :aria-label="runsLabel(summary)" :title="runsLabel(summary)" :data-testid="`expand-${summary.id}`" @click="toggleFrom(summary.id)">
            <span aria-hidden="true">{{ tree.isExpanded(summary.id) ? '▾' : '▸' }}</span>
            <span class="count" aria-hidden="true">{{ tree.tally(summary).total }}<span v-if="tree.tally(summary).running > 0" data-testid="runs-going">●</span></span>
          </button>
          <span v-else class="expander" aria-hidden="true" />
        </template>
        <a
          :href="`#/s/${summary.id}`"
          class="session"
          :class="{ active: summary.id === activeId }"
          :aria-current="summary.id === activeId ? 'page' : undefined"
          data-testid="session-link"
          :tabindex="tree.showNested ? -1 : undefined"
          :data-session-id="summary.id"
          @click.prevent="open(summary.id)"
        >
          <span class="dot" :class="summary.status" aria-hidden="true" />
          <span class="name">{{ title(summary) }}</span>
          <span v-if="approvals.countFor(summary.id) > 0" class="badge" :title="t('web.chrome.sidebar.badge_title', { n: approvals.countFor(summary.id) })" data-testid="ask-badge">{{ approvals.countFor(summary.id) }}</span>
          <span v-if="summary.snippet" class="snippet" data-testid="session-snippet">{{ oneLine(summary.snippet, 90) }}</span>
          <span class="meta">{{ sessionStatus(summary.status) }}<template v-if="summary.updatedAt"> · {{ ago(summary.updatedAt) }}</template><template v-if="spendFor(summary)"> · <span data-testid="session-spend">{{ spendFor(summary) }}</span></template><template v-if="summary.branch"> · <span :title="t('web.chrome.sidebar.branch_title', { branch: summary.branch })" data-testid="session-branch">⎇ {{ summary.branch }}</span></template><template v-if="summary.pr"> · <span :title="t('web.chrome.sidebar.pr_title', { number: summary.pr.number, state: summary.pr.state, checks: summary.pr.checks })" data-testid="session-pr">#{{ summary.pr.number }}<span class="pr-dot" :class="'is-' + summary.pr.checks" aria-hidden="true" /></span></template><template v-if="summary.parentName"> · <span data-testid="session-parent">↳ {{ summary.parentName }}</span></template><template v-if="elsewhere(summary)"> · <span :title="summary.root ?? summary.cwd ?? undefined" data-testid="session-root">{{ elsewhere(summary) }}/</span></template><template v-if="summary.ephemeral === true"> · <span data-testid="session-incognito">{{ t('web.chrome.sidebar.incognito_label') }}</span></template><template v-if="summary.archived === true"> · <span data-testid="session-archived">{{ t('web.chrome.sidebar.archived_label') }}</span></template><template v-if="summary.pinned === true"> · <span :title="t('web.chrome.sidebar.pinned_title')" data-testid="session-pinned">★</span></template></span>
        </a>
        <button
          type="button"
          class="more"
          :tabindex="tree.showNested ? -1 : undefined"
          :aria-label="t('web.chrome.sidebar.actions_aria', { name: title(summary) })"
          aria-haspopup="menu"
          :aria-expanded="menuFor === summary.id"
          :data-testid="`row-menu-${summary.id}`"
          @click="menuFor = menuFor === summary.id ? null : summary.id"
        >&#8942;</button>
        <ul v-if="menuFor === summary.id" class="menu" role="menu" data-testid="row-actions" :data-menu-owner="summary.id" @keydown="onMenuKey">
          <!-- An incognito session has no row on the server that could keep either. -->
          <li v-if="canWrite && summary.ephemeral !== true"><button type="button" role="menuitem" :data-testid="`row-pin-${summary.id}`" @click="pinRow(summary)">{{ summary.pinned === true ? t('web.chrome.sidebar.unpin') : t('web.chrome.sidebar.pin') }}</button></li>
          <li v-if="canWrite && summary.ephemeral !== true"><button type="button" role="menuitem" :data-testid="`row-rename-${summary.id}`" @click="renameRow(summary)">{{ t('web.chrome.sidebar.rename') }}</button></li>
          <li><button type="button" role="menuitem" :data-testid="`row-fork-${summary.id}`" @click="fork(summary)">{{ t('web.chrome.sidebar.fork') }}</button></li>
          <li><button type="button" role="menuitem" :data-testid="`row-export-markdown-${summary.id}`" @click="exportRow(summary, 'markdown')">{{ t('web.chrome.sidebar.export_markdown') }}</button></li>
          <li><button type="button" role="menuitem" :data-testid="`row-export-json-${summary.id}`" @click="exportRow(summary, 'json')">{{ t('web.chrome.sidebar.export_json') }}</button></li>
          <li><button type="button" role="menuitem" :data-testid="`row-export-text-${summary.id}`" @click="exportRow(summary, 'text')">{{ t('web.chrome.sidebar.export_text') }}</button></li>
          <li v-if="canWrite"><button type="button" role="menuitem" :data-testid="`row-share-${summary.id}`" @click="shareRow(summary)">{{ t('web.chrome.sidebar.share') }}</button></li>
          <li v-for="row in shareRows(summary)" :key="row.token">
            <button type="button" role="menuitem" :data-testid="`row-unshare-${summary.id}-${row.tokenPrefix}`" @click="unshareRow(row)">{{ t('web.chrome.sidebar.revoke_share', { prefix: row.tokenPrefix, when: expiryLabel(row.expiresAt) }) }}</button>
          </li>
          <li v-if="canWrite && summary.ephemeral !== true && summary.archived !== true"><button type="button" role="menuitem" :data-testid="`row-archive-${summary.id}`" @click="archiveRow(summary)">{{ t('web.chrome.sidebar.archive') }}</button></li>
          <li v-if="canWrite && summary.archived === true"><button type="button" role="menuitem" :data-testid="`row-restore-${summary.id}`" @click="restoreRow(summary)">{{ t('web.chrome.sidebar.restore') }}</button></li>
          <li v-if="summary.status !== 'closed'"><button type="button" role="menuitem" :data-testid="`row-close-${summary.id}`" @click="closeRow(summary)">{{ t('web.chrome.sidebar.close') }}</button></li>
          <li v-if="summary.ephemeral !== true"><button type="button" role="menuitem" class="danger" :data-testid="`row-delete-${summary.id}`" @click="removeRow(summary)">{{ t('web.chrome.sidebar.delete') }}</button></li>
          <li v-if="hosted(summary)"><button type="button" role="menuitem" :data-testid="`row-close-host-${summary.id}`" @click="closeHost(summary)">{{ t('web.chrome.sidebar.close_host', { dir: elsewhere(summary) ?? '' }) }}</button></li>
        </ul>
      </li>
      <SessionTree v-if="tree.showNested" :rows="tree.rowsOf(summary.id)" :tab-stop="tabStop" :active-key="activeKey" :busy="busyLine" :now="now" @open="openRow" @load="openRow" @toggle="(row: TreeRow) => toggleFrom(row.key)" />
      </template>
    </ul>
    <!-- M-20: the listing walk caps at sessions.listCap rows; say so loudly
         instead of letting the next-oldest sessions be invisibly nonexistent. -->
    <p v-if="filter.trim() !== '' && sessions.searchCapped" class="capped" role="status" data-testid="search-capped">{{ t('web.chrome.sidebar.search_capped', { n: matching.length }) }}</p>
    <p v-else-if="filter.trim() === '' && sessions.capped" class="capped" role="status" data-testid="sessions-capped">{{ t('web.chrome.sidebar.capped', { n: sessions.listCap }) }}</p>
    <div v-if="shareDialog || shareAsk" ref="sharePanel" class="share" role="dialog" aria-modal="true" :aria-label="t('web.chrome.sidebar.share_dialog_aria')" data-testid="share-dialog" @keydown="dialog.onKeydown">
      <template v-if="shareAsk">
      <p>{{ t('web.chrome.sidebar.share_confirm', { name: title(shareAsk) }) }}</p>
      <label class="share-days">{{ t('web.chrome.sidebar.share_days_label') }}
        <select ref="shareDaysSelect" v-model.number="shareDays" data-testid="share-days">
          <option v-for="days in SHARE_DAYS" :key="days" :value="days">{{ days === 1 ? t('web.chrome.sidebar.share_day') : t('web.chrome.sidebar.share_days', { n: days }) }}</option>
        </select>
      </label>
      <div class="share-actions">
        <button type="button" class="primary" :disabled="sharing" :aria-busy="sharing" data-testid="share-publish" @click="publishShare">{{ t('web.chrome.sidebar.share_publish') }}</button>
        <button type="button" data-testid="share-cancel" @click="closeShareDialog">{{ t('web.panels.cancel') }}</button>
      </div>
      </template>
      <template v-else-if="shareDialog">
      <p>{{ t('web.chrome.sidebar.share_published') }}</p>
      <code class="share-url" data-testid="share-url">{{ shareDialog.url }}</code>
      <p class="share-expiry" data-testid="share-expiry">{{ t('web.chrome.sidebar.share_expiry', { when: expiryLabel(shareDialog.expiresAt) }) }}</p>
      <div class="share-actions">
        <button ref="shareCopyButton" type="button" class="primary" data-testid="share-copy" @click="copyShareUrl">{{ shareCopied ? t('web.chrome.sidebar.revoked') : t('web.chrome.sidebar.share_copy') }}</button>
        <button type="button" data-testid="share-close" @click="closeShareDialog">{{ t('web.chrome.sidebar.close') }}</button>
      </div>
      </template>
    </div>
  </nav>
</template>

<style scoped>
.sidebar {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.75rem;
  min-height: 0;
  overflow-y: auto;
}
/* The heading takes its own line and the buttons share the next one: the sidebar
   is narrower than heading + three buttons, and a squeezed "+ New" label broke
   onto two lines, rendering that button taller than its neighbours. */
.top {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem 0.5rem;
  align-items: center;
}
.top h2 {
  flex-basis: 100%;
}
.top button {
  white-space: nowrap;
}
/* CW-EU-01: the file input is a programmatic trigger for the OS picker —
   the Import button carries the label and focus, the input carries neither. */
.pick-file {
  display: none;
}
.tray {
  display: flex;
  align-items: center;
  gap: 0.375rem;
  margin: 0.25rem 0 0;
  color: var(--muted, #888);
  font-size: 0.75rem;
}
h2 {
  margin: 0;
  font-size: 0.8125rem;
  text-transform: uppercase;
  letter-spacing: 0.06em;
  color: var(--muted);
}
input {
  font: inherit;
  padding: 0.3rem 0.5rem;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 6px;
}
ul {
  list-style: none;
  margin: 0;
  padding: 0;
}
.session {
  display: grid;
  grid-template-columns: auto 1fr auto;
  grid-template-areas: 'dot name badge' '. snippet snippet' '. meta meta';
  column-gap: 0.4rem;
  padding: 0.35rem 0.5rem;
  border-radius: 6px;
  color: var(--text);
  text-decoration: none;
  min-width: 0;
}
.session:hover {
  background: var(--line);
}
.session.active {
  background: var(--line);
  outline: 1px solid var(--accent);
}
.session {
  padding-right: 1.6rem;
}
.row {
  position: relative;
}
.branching {
  display: flex;
}
.branching .session {
  flex: 1;
  padding-left: 0.25rem;
}
.expander {
  flex: 0 0 1.5rem;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 0;
  border: 0;
  background: none;
  color: var(--muted);
  line-height: 1.1;
}
button.expander {
  cursor: pointer;
}
.expander.going {
  color: var(--accent);
}
.count {
  font-size: 0.625rem;
  font-variant-numeric: tabular-nums;
}
@media (max-width: 760px), (pointer: coarse) {
  .expander {
    flex-basis: 2.75rem;
    min-height: 2.75rem;
  }
}
.more {
  position: absolute;
  right: 0.15rem;
  bottom: 0.3rem;
  padding: 0 0.35rem;
  border: 0;
  background: none;
  color: var(--muted);
  font-size: 0.875rem;
  line-height: 1.2;
  cursor: pointer;
  opacity: 0;
}
.row:hover .more,
.row.open .more,
.more:focus-visible {
  opacity: 1;
}
.menu {
  position: absolute;
  right: 0.25rem;
  top: calc(100% - 0.5rem);
  z-index: 6;
  display: flex;
  flex-direction: column;
  gap: 0.1rem;
  margin: 0;
  padding: 0.25rem;
  list-style: none;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: 6px;
  box-shadow: 0 0.2rem 0.6rem rgb(0 0 0 / 0.25);
}
.menu button {
  width: 100%;
  text-align: left;
  font-size: 0.8125rem;
  padding: 0.2rem 0.5rem;
}
.menu .danger {
  color: var(--error);
}
.dot {
  grid-area: dot;
  align-self: center;
  width: 0.55rem;
  height: 0.55rem;
  border-radius: 50%;
  border: 1px solid var(--muted);
}
.dot.idle {
  background: var(--muted);
}
.dot.busy {
  background: var(--accent);
  border-color: var(--accent);
}
.dot.waiting_permission {
  background: var(--warn);
  border-color: var(--warn);
}
.name {
  grid-area: name;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.badge {
  grid-area: badge;
  background: var(--warn);
  color: var(--bg);
  border-radius: 999px;
  padding: 0 0.4rem;
  font-size: 0.75rem;
  font-weight: 700;
}
.snippet {
  grid-area: snippet;
  font-size: 0.75rem;
  color: var(--muted);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.meta {
  grid-area: meta;
  font-size: 0.75rem;
  color: var(--muted);
}
.pr-dot {
  display: inline-block;
  width: 0.5em;
  height: 0.5em;
  border-radius: 50%;
  margin-left: 0.2em;
}
.pr-dot.is-pass {
  background: var(--ok);
}
.pr-dot.is-fail {
  background: var(--error);
}
.pr-dot.is-pending {
  background: var(--warn);
}
.empty,
.capped,
.error {
  margin: 0;
  font-size: 0.875rem;
  color: var(--muted);
}
.error {
  color: var(--error);
}
.share {
  margin-top: 0.5rem;
  padding: 0.5rem;
  background: var(--panel);
  border: 1px solid var(--line);
  border-radius: 6px;
  font-size: 0.8125rem;
}
.share p {
  margin: 0 0 0.4rem;
}
.share-url {
  display: block;
  font-family: ui-monospace, monospace;
  font-size: 0.75rem;
  line-height: 1.4;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 4px;
  padding: 0.3rem;
  overflow-wrap: anywhere;
}
.share-expiry {
  color: var(--muted);
}
.share-days,
.tray:has(select) {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.375rem;
  margin-bottom: 0.4rem;
}
select {
  max-width: 100%;
  min-width: 0;
  font: inherit;
  padding: 0.2rem 0.3rem;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 6px;
}
.share-actions {
  display: flex;
  gap: 0.4rem;
}
</style>
