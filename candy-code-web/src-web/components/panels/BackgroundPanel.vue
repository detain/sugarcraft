<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { ago, spendLabel, tokens } from '../../lib/format'
import type { BackgroundSession, PermissionMode } from '../../protocol/generated'
import { isSettled, useBackgroundStore } from '../../stores/agents/background'
import ProcessesSection from './ProcessesSection.vue'
import { useConnectionStore } from '../../stores/connection'
import { useDraft, useDraftsStore } from '../../stores/drafts'
import { describe } from '../../stores/session'

/**
 * The workspace's background (`/bg`) sessions (roadmap O-4b / O-6c): each
 * with its status, live from the `bg.*` events; its output on demand; stop
 * one that runs; send a settled one's answer into the session on screen.
 *
 * Each row also badges the spawn permission mode and carries a loud warning
 * for the bypass-class modes that answer permission asks without a human: a
 * /bg run nobody is watching should not be one that nobody can stop. The
 * server's truth is that `bg.list` rows carry no per-session mode — the mode
 * every daemon inherits is the hello default `bg.spawn` threads through as
 * the spawn-config key (ISS-004, bg01 6bad89ebe) — so the chip reads that
 * server-level mode, matching the mode-note the spawn form prints.
 *
 * The Schedules section (C-AGT-5.b) is a thin client of the host's own
 * `/schedules` command: the roster renders as the command's listing text —
 * rows, kinds, next-due stamps, load notes, and the last fire outcome once
 * this host's pump has spoken for a row — and its buttons send the same
 * command's mutating verbs. No web-only schedule grammar exists on purpose:
 * the transcript and the panel can never drift into two vocabularies.
 */
const props = defineProps<{ sessionId: string | null }>()

/** Modes that never put a question in front of a human. */
const BYPASS_CLASS: PermissionMode[] = ['bypass-permissions', 'auto', 'dont-ask']

const background = useBackgroundStore()
const connection = useConnectionStore()

/** The mode every bg daemon is born with: the server's hello default. */
const spawnMode = computed<PermissionMode | null>(() => {
  const mode = connection.hello?.defaults?.permissionMode as string | undefined
  return mode === undefined || mode === '' ? null : (mode as PermissionMode)
})
const isBypassClass = computed(() => spawnMode.value !== null && BYPASS_CLASS.includes(spawnMode.value))
const drafts = useDraftsStore()
const taskKey = computed(() => `background:${props.sessionId ?? ''}`)
const task = useDraft(() => taskKey.value)
const expanded = ref<string | null>(null)
const error = ref<string | null>(null)
const starting = ref(false)
const canWrite = computed(() => connection.scopes.includes('write'))

/**
 * WEB-5 billing parity: a bg row is unpriced when its daemon's model has no
 * price on file — `costUsd` is then a lower bound, not a bill. The bit
 * shares the snapshot's SES-1 wire law: key `spendUnpriced`, present only
 * when true (wire-truth key flip 2026-10-23; the read used to chase an
 * `unpricedModel` key nothing ever emitted). The server carries the bit on
 * every bg summary row as of the SES-1 weld: `BackgroundEvents::summary()`
 * emits it present-only-when-true (docs-fix-1023 codeserver S1, fused ahead
 * of this lane), so an unpriced bg run lights this branch. A priced run
 * that has spent nothing stays off the meta line.
 */
function isUnpriced(session: BackgroundSession): boolean {
  return (session as unknown as { spendUnpriced?: unknown }).spendUnpriced === true
}

async function act(action: () => Promise<unknown>): Promise<void> {
  error.value = null
  try {
    await action()
  } catch (failure) {
    error.value = describe(failure)
  }
}

/** One listed roster line: its raw text, and the verb target when it is a row. */
interface ScheduleLine {
  text: string
  name: string | null
  enabled: boolean
}

/**
 * The listing's row shape is the host's: `[on] (file) name — every …`. Only
 * lines that match carry buttons; usage and load-note lines render verbatim,
 * so the panel never re-derives meaning the command did not print.
 */
function parseScheduleLine(line: string): ScheduleLine {
  const match = /^\[(on|off)\]\s+\((?:file|loop)\)\s+(\S+)\s+\u2014/u.exec(line)
  return { text: line, name: match?.[2] ?? null, enabled: (match?.[1] ?? 'on') === 'on' }
}

const scheduleLines = ref<ScheduleLine[]>([])
const schedulesBusy = ref(false)

async function loadSchedules(): Promise<void> {
  const id = props.sessionId
  if (id === null) {
    scheduleLines.value = []
    return
  }
  schedulesBusy.value = true
  await act(async () => {
    const result = await connection.request('command.exec', { sessionId: id, name: 'schedules' })
    const listing = 'rows' in result ? result.rows.map((row) => row.content).join('\n') : ''
    scheduleLines.value = listing.split('\n').filter((line) => line.trim() !== '').map(parseScheduleLine)
  })
  schedulesBusy.value = false
}

/** A mutating verb, then the fresh listing — the command is the only writer. */
async function editSchedule(args: string): Promise<void> {
  const id = props.sessionId
  if (id === null) return
  await act(async () => {
    await connection.request('command.exec', { sessionId: id, name: 'schedules', args })
  })
  await loadSchedules()
}

onMounted(() => void loadSchedules())
watch(() => props.sessionId, () => void loadSchedules())

async function start(): Promise<void> {
  const key = taskKey.value
  const typed = task.value
  const text = typed.trim()
  if (text === '') return
  starting.value = true
  await act(async () => {
    await background.spawn(text)
    drafts.sent(key, typed)
  })
  starting.value = false
}

function toggle(session: BackgroundSession): void {
  expanded.value = expanded.value === session.bgId ? null : session.bgId
  if (expanded.value !== null) void background.loadOutput(session.bgId)
}
</script>

<template>
  <div class="background-panel" data-testid="background-panel">
    <form v-if="canWrite" class="spawn" @submit.prevent="start">
      <input v-model="task" type="text" :placeholder="t('web.panels.bg_ph')" :aria-label="t('web.panels.bg_task_aria')" data-testid="bg-task">
      <button type="submit" class="primary" :disabled="starting || task.trim() === ''">{{ t('web.panels.bg_start') }}</button>
      <!-- bg01 row 1: the mode is the server's, the refusal consequence is the user-facing half. -->
      <p class="mode-note" data-testid="bg-mode-note">{{ t('web.panels.bg_mode_note') }}</p>
    </form>
    <p v-if="error || background.error" class="error" role="alert">{{ error || background.error }}</p>
    <p v-if="background.items.length === 0" class="empty">{{ t('web.panels.bg_empty') }}</p>
    <ul class="items">
      <li v-for="session in background.items" :key="session.bgId" :data-status="session.status" data-testid="bg-item">
        <button type="button" class="head" :aria-expanded="expanded === session.bgId" @click="toggle(session)">
          <span class="status" :class="session.status">{{ session.status.replace('_', ' ') }}</span>
          <span class="name">{{ session.name || session.task }}</span>
          <span v-if="spawnMode" class="mode" :class="{ bypass: isBypassClass }" data-testid="bg-mode">mode: {{ spawnMode }}</span>
          <span class="meta">{{ ago(session.createdAt) }}<template v-if="session.tokensUsed"> · {{ tokens(session.tokensUsed) }} tok</template><template v-if="session.costUsd || isUnpriced(session)"> · {{ spendLabel(session.costUsd, isUnpriced(session)) }}</template></span>
        </button>
        <p v-if="isBypassClass" class="bypass-warning" role="alert" data-testid="bg-bypass-warning">
          Permission mode {{ spawnMode }}: nothing will ask a human before this run acts.
        </p>
        <div v-if="expanded === session.bgId" class="body">
          <p class="task">{{ session.task }}</p>
          <p v-if="session.error" class="error">{{ session.error }}</p>
          <pre data-testid="bg-output">{{ background.output(session.bgId).text || (background.output(session.bgId).loading ? t('web.panels.bg_loading') : t('web.panels.bg_no_output')) }}</pre>
          <div v-if="canWrite" class="actions">
            <button type="button" @click="background.loadOutput(session.bgId)">{{ t('web.panels.bg_refresh_output') }}</button>
            <button v-if="!isSettled(session)" type="button" class="danger" @click="act(() => background.stop(session.bgId))">{{ t('web.panels.stop') }}</button>
            <button v-else-if="sessionId" type="button" data-testid="bg-inject" @click="act(() => background.inject(session.bgId, sessionId!))">{{ t('web.panels.bg_send') }}</button>
          </div>
        </div>
      </li>
    </ul>
    <section class="schedules" data-testid="bg-schedules">
      <div class="sched-head">
        <h3>{{ t('web.panels.bg_schedules') }}</h3>
        <button v-if="sessionId" type="button" data-testid="bg-schedules-refresh" :disabled="schedulesBusy" @click="act(loadSchedules)">{{ t('web.panels.refresh') }}</button>
      </div>
      <p v-if="!sessionId" class="empty">{{ t('web.panels.bg_open_roster') }}</p>
      <p v-else-if="scheduleLines.length === 0" class="empty" data-testid="bg-schedules-empty">{{ schedulesBusy ? t('web.panels.bg_loading') : t('web.panels.bg_no_schedules') }}</p>
      <ul v-else>
        <li v-for="(line, index) in scheduleLines" :key="index" data-testid="bg-schedule-line">
          <span class="sched-text">{{ line.text }}</span>
          <span v-if="line.name !== null && canWrite" class="actions">
            <button type="button" :data-testid="`bg-schedule-toggle-${line.name}`" @click="editSchedule(`${line.enabled ? 'disable' : 'enable'} ${line.name}`)">{{ line.enabled ? 'Disable' : 'Enable' }}</button>
            <button type="button" class="danger" :data-testid="`bg-schedule-delete-${line.name}`" @click="editSchedule(`delete ${line.name}`)">{{ t('web.panels.delete') }}</button>
          </span>
        </li>
      </ul>
    </section>
    <ProcessesSection :session-id="sessionId" />
  </div>
</template>

<style scoped>
.background-panel {
  display: grid;
  gap: 0.5rem;
  min-width: 0;
}
.spawn {
  display: flex;
  gap: 0.4rem;
}
input {
  flex: 1;
  min-width: 0;
  font: inherit;
  padding: 0.3rem 0.5rem;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 6px;
}
.empty {
  margin: 0;
  color: var(--muted);
  font-size: 0.875rem;
}
.error {
  margin: 0;
  color: var(--error);
  font-size: 0.875rem;
}
.items {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.35rem;
}
.head {
  display: grid;
  grid-template-columns: auto 1fr auto;
  gap: 0.1rem 0.5rem;
  width: 100%;
  text-align: left;
  background: var(--bg);
}
.status {
  font-size: 0.75rem;
  text-transform: uppercase;
  color: var(--accent);
}
.status.completed {
  color: var(--ok);
}
.status.failed,
.status.timed_out,
.status.stopped {
  color: var(--error);
}
.name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}
.mode {
  align-self: center;
  font-size: 0.6875rem;
  text-transform: uppercase;
  letter-spacing: 0.03em;
  padding: 0.05rem 0.35rem;
  border: 1px solid var(--line);
  border-radius: 999px;
  color: var(--muted);
  white-space: nowrap;
}
.mode.bypass {
  border-color: var(--warn);
  color: var(--warn);
}
.mode-note {
  color: var(--muted);
  font-size: var(--fs-small);
  margin: 0.25rem 0 0;
}

.bypass-warning {
  margin: 0;
  padding: 0.2rem 0.5rem;
  font-size: 0.8125rem;
  color: var(--warn);
  background: color-mix(in srgb, var(--warn) 14%, transparent);
  border-radius: 4px;
}
.meta {
  grid-column: 1 / 4;
  font-size: 0.8125rem;
  color: var(--muted);
}
.body {
  display: grid;
  gap: 0.4rem;
  padding: 0.4rem 0.2rem;
}
.task {
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
pre {
  margin: 0;
  padding: 0.4rem;
  max-height: 16rem;
  overflow: auto;
  font-family: var(--mono);
  font-size: 0.8125rem;
  background: var(--bg);
  border-radius: 4px;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.actions {
  display: flex;
  gap: 0.4rem;
  flex-wrap: wrap;
}
.schedules {
  display: grid;
  gap: 0.4rem;
  border-top: 1px solid var(--line);
  padding-top: 0.5rem;
}
.sched-head {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}
.sched-head h3 {
  margin: 0;
}
.schedules ul {
  margin: 0;
  padding: 0;
  list-style: none;
  display: grid;
  gap: 0.35rem;
}
.schedules li {
  display: flex;
  align-items: baseline;
  gap: 0.5rem;
  flex-wrap: wrap;
}
.sched-text {
  flex: 1;
  min-width: 0;
  font-family: var(--mono, ui-monospace, monospace);
  font-size: 0.8125rem;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
</style>
