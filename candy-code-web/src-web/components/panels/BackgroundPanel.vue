<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { ago, spendLabel, stateName, tokens } from '../../lib/format'
import type { BackgroundSession, PermissionMode } from '../../protocol/generated'
import { isSettled, useBackgroundStore } from '../../stores/agents/background'
import ProcessesSection from './ProcessesSection.vue'
import SchedulesSection from './SchedulesSection.vue'
import { useConnectionStore } from '../../stores/connection'
import { useDraft, useDraftsStore } from '../../stores/drafts'
import { describe } from '../../stores/session'

/**
 * The background (`/bg`) sessions of the project on screen (roadmap O-4b / O-6c): each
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

// Only a client that may change the setting may read it.
watch(() => [props.sessionId, canWrite.value, connection.hello] as const, ([id, write]) => {
  if (id === null || !write) return
  void background.show(id)
  background.deliverOnItsOwn(id).catch(() => { /* the switch stays hidden */ })
}, { immediate: true })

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

async function setAutoDeliver(event: Event): Promise<void> {
  const box = event.target as HTMLInputElement
  const id = props.sessionId
  if (id === null) return
  await act(() => background.deliverOnItsOwn(id, box.checked))
  // A refused change left the setting as it was; the box must say so.
  box.checked = background.autoDeliver === true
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
    <label v-if="canWrite && sessionId && background.autoDeliver !== null" class="auto">
      <input type="checkbox" :checked="background.autoDeliver" data-testid="bg-auto-deliver" @change="setAutoDeliver">
      {{ t('web.panels.bg_auto_deliver') }}
    </label>
    <p v-if="error || background.error" class="error" role="alert">{{ error || background.error }}</p>
    <p v-if="background.items.length === 0" class="empty">{{ t('web.panels.bg_empty') }}</p>
    <ul class="items">
      <li v-for="session in background.items" :key="session.bgId" :data-status="session.status" data-testid="bg-item">
        <button type="button" class="head" :aria-expanded="expanded === session.bgId" @click="toggle(session)">
          <span class="status" :class="session.status">{{ stateName(session.status) }}</span>
          <span class="name">{{ session.name || session.task }}</span>
          <span v-if="background.isOwn(session)" class="mode" data-testid="bg-own">{{ t('web.panels.bg_this_session') }}</span>
          <span v-if="spawnMode" class="mode" :class="{ bypass: isBypassClass }" data-testid="bg-mode">{{ t('web.chrome.status.mode', { mode: spawnMode }) }}</span>
          <span class="meta">{{ ago(session.createdAt) }}<template v-if="session.tokensUsed"> · {{ tokens(session.tokensUsed) }} tok</template><template v-if="session.costUsd || isUnpriced(session)"> · {{ spendLabel(session.costUsd, isUnpriced(session)) }}</template></span>
        </button>
        <p v-if="isBypassClass" class="bypass-warning" role="alert" data-testid="bg-bypass-warning">
          {{ t('web.panels.bg_bypass', { mode: spawnMode ?? '' }) }}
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
    <SchedulesSection :session-id="sessionId" />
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
.auto {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.875rem;
}
.auto input {
  flex: none;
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
  grid-template-columns: auto 1fr auto auto;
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
  grid-column: 1 / -1;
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
</style>
