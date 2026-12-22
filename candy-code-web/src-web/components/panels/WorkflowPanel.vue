<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { stateName } from '../../lib/format'
import { t } from '../../lib/i18n'
import { useWorkflowsStore, parseVars, type WorkflowRun } from '../../stores/agents/workflows'
import { useConnectionStore } from '../../stores/connection'
import { useDraft, useDraftsStore } from '../../stores/drafts'
import { describe, useSessionStore } from '../../stores/session'
import MessageMarkdown from '../MessageMarkdown.vue'
import WorkflowRunView from '../agents/WorkflowRunView.vue'
import { withoutText } from '../agents/withoutText'
import WorkflowProgressLine from './WorkflowProgressLine.vue'

/**
 * Workflows (roadmap O-6c): start one in the session on screen — a run is
 * the session's turn, exactly as `/workflow run` — and the session's runs,
 * the `/workflow` ones and the model's own `Workflow` tool calls alike,
 * newest first, each with its report; one that stopped before its end resumes
 * from here, a running one says where it is and pauses. While a run is open, its live
 * status is polled every `STATUS_POLL_MS`; a terminal one reloads the runs
 * so the finished row carries its report.
 */
const props = defineProps<{ sessionId: string }>()

/** How often an open running row's live status is re-read while the panel is open. */
const STATUS_POLL_MS = 2000
/** The statuses that end a run; reaching one reloads the rows and stops the poll. */
const TERMINAL_STATUSES = new Set(['completed', 'failed', 'cancelled'])
/** The statuses of a run that still works. */
const WORKING_STATUSES = new Set(['running', 'resuming', 'pending'])

const workflows = useWorkflowsStore()
const connection = useConnectionStore()
const name = ref('')
const drafts = useDraftsStore()
const varsKey = computed(() => `workflow:${props.sessionId}`)
const vars = useDraft(() => varsKey.value)
const error = ref<string | null>(null)
const opened = ref<string | null>(null)
/** The run whose steps are on screen, in place of the list. */
const stepsOf = ref<string | null>(null)
const busy = computed(() => useSessionStore(props.sessionId).busy)
const canWrite = computed(() => connection.scopes.includes('write'))
const runs = computed(() => [...workflows.runsFor(props.sessionId)].reverse())

let pollTimer: ReturnType<typeof setInterval> | null = null

function stopPolling(): void {
  if (pollTimer !== null) clearInterval(pollTimer)
  pollTimer = null
}

watch(() => props.sessionId, (id, previous) => {
  // A session change re-reads from scratch and stops refreshing the session
  // left behind — its events would reload rows no open panel shows; the poll
  // re-arms only if the new session's rows hold an open running one.
  stopPolling()
  stepsOf.value = null
  if (previous !== undefined && previous !== id) workflows.unwatch(previous)
  void workflows.load(id)
  void workflows.loadRuns(id)
}, { immediate: true })
watch(() => workflows.names, (names) => {
  if (!names.includes(name.value)) name.value = names[0] ?? ''
}, { immediate: true })

/** The newest open running row the engine can answer about, or null. A `tool`
 * run whose row carries no `workflowId` stays unpolled: there is nothing to ask. */
const polled = computed(() => runs.value.find((run) => run.running && run.workflowId)?.workflowId ?? null)

async function pollStatus(workflowId: string): Promise<void> {
  const status = await workflows.status(props.sessionId, workflowId)
  if (status === null || WORKING_STATUSES.has(status)) return
  // One that was paused may still finish what it is at: it is asked again until its row says it stopped.
  if (TERMINAL_STATUSES.has(status)) stopPolling()
  void workflows.loadRuns(props.sessionId)
}

watch(polled, (workflowId) => {
  stopPolling()
  if (workflowId !== null) pollTimer = setInterval(() => void pollStatus(workflowId), STATUS_POLL_MS)
}, { immediate: true })

// Closing the panel destroys it; neither the interval nor the event watch
// may outlive the view.
onBeforeUnmount(() => {
  workflows.unwatch(props.sessionId)
  stopPolling()
})

/** One at a time: a second click asks for what is already asked for. */
const acting = ref(false)

async function act(action: () => Promise<unknown>): Promise<void> {
  if (acting.value) return
  acting.value = true
  error.value = null
  try {
    await action()
  } catch (failure) {
    error.value = describe(failure)
  } finally {
    acting.value = false
  }
}

async function pause(workflowId: string): Promise<void> {
  error.value = null
  try {
    await workflows.pause(props.sessionId, workflowId)
  } catch (failure) {
    error.value = describe(failure)
  }
}

async function start(): Promise<void> {
  const key = varsKey.value
  const typed = vars.value
  const parsed = parseVars(typed)
  if (typeof parsed === 'string') {
    error.value = parsed
    return
  }
  await act(async () => {
    await workflows.run(props.sessionId, name.value, parsed)
    drafts.sent(key, typed)
  })
}

/** What names a row while the list around it grows. */
function rowKey(run: WorkflowRun, index: number): string {
  return run.toolCallId ?? run.workflowId ?? `#${runs.value.length - index}`
}

/** Whether `/workflow resume` can take the run up again: one that stopped, or a background one that failed. */
function resumable(run: WorkflowRun): boolean {
  if (run.running || !run.workflowId) return false
  return run.status === 'paused' || run.status === 'orphaned' || (run.status === 'failed' && run.bgId !== undefined)
}

function label(run: WorkflowRun): string {
  return run.name || t(run.source === 'tool' ? 'web.panels.wf_unnamed_plan' : 'web.panels.wf_unnamed')
}
</script>

<template>
  <WorkflowRunView v-if="stepsOf !== null" :session-id="sessionId" :run-id="stepsOf" :pausable="runs.some((run) => run.workflowId === stepsOf && run.pausable)" @close="stepsOf = null" />
  <div v-else class="workflow-panel" data-testid="workflow-panel">
    <p v-if="!workflows.available" class="empty">{{ t('web.panels.wf_no_engine') }}</p>
    <form v-else-if="canWrite" class="start" @submit.prevent="start">
      <select v-model="name" :aria-label="t('web.panels.wf_workflow_aria')" data-testid="workflow-name" :disabled="workflows.names.length === 0">
        <option v-if="workflows.names.length === 0" value="">{{ t('web.panels.wf_none_defined') }}</option>
        <option v-for="workflow in workflows.names" :key="workflow" :value="workflow">{{ workflow }}</option>
      </select>
      <input v-model="vars" type="text" :placeholder="t('web.panels.wf_vars_ph')" :aria-label="t('web.panels.wf_context_aria')" data-testid="workflow-vars">
      <button type="submit" class="primary" :disabled="name === '' || busy || acting" :title="busy ? t('web.panels.wf_busy_title') : ''" data-testid="workflow-run">{{ t('web.panels.run') }}</button>
    </form>
    <p v-if="error || workflows.error" class="error" role="alert" data-testid="workflow-error">{{ error || workflows.error }}</p>
    <p v-if="runs.length === 0" class="empty">{{ t('web.panels.wf_no_runs') }}</p>
    <ul class="runs">
      <li v-for="(run, i) in runs" :key="rowKey(run, i)" :data-status="run.status" :data-source="run.source" data-testid="workflow-runitem">
        <button type="button" class="head" :aria-expanded="opened === rowKey(run, i)" @click="opened = opened === rowKey(run, i) ? null : rowKey(run, i)">
          <span class="status" :class="[run.status, { without: run.optionalFailed }]">{{ stateName(run.status) }}</span>
          <span class="name">{{ label(run) }}</span>
          <span class="source">{{ run.source === 'tool' ? t('web.panels.wf_source_tool') : t('web.panels.wf_source_command') }}</span>
          <span v-if="withoutText(run.optionalFailed)" class="missing" data-testid="workflow-without">{{ withoutText(run.optionalFailed) }}</span>
        </button>
        <WorkflowProgressLine v-if="run.running && run.workflowId" :session-id="sessionId" :run-id="run.workflowId" />
        <div v-if="opened === rowKey(run, i)" class="body">
          <MessageMarkdown v-if="run.report" :text="run.report" />
          <p v-else-if="run.running" class="empty">{{ t('web.panels.wf_running') }}</p>
          <div v-if="canWrite && resumable(run)" class="actions">
            <button type="button" data-testid="workflow-resume" :disabled="busy || acting" @click="act(() => workflows.resume(sessionId, run.workflowId!))">{{ t('web.panels.wf_resume') }}</button>
          </div>
        </div>
        <div v-if="run.workflowId && (run.source === 'tool' || run.running)" class="actions">
          <button type="button" data-testid="workflow-steps" @click="stepsOf = run.workflowId">{{ t('web.panels.wf_steps') }}</button>
          <button v-if="canWrite && run.pausable" type="button" data-testid="workflow-pause" :disabled="workflows.isPausing(sessionId, run.workflowId)" @click="pause(run.workflowId)">{{ t('web.panels.wf_pause') }}</button>
        </div>
      </li>
    </ul>
  </div>
</template>

<style scoped>
.workflow-panel {
  display: grid;
  gap: 0.5rem;
  min-width: 0;
}
.start {
  display: flex;
  gap: 0.4rem;
  flex-wrap: wrap;
}
select,
input {
  font: inherit;
  padding: 0.3rem 0.5rem;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 6px;
  min-width: 0;
}
input {
  flex: 1;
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
.runs {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.35rem;
}
.head {
  display: grid;
  grid-template-columns: auto 1fr auto;
  gap: 0.5rem;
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
/* It completed, but not all of it. */
.status.without,
.missing {
  color: var(--warn);
}
.missing {
  grid-column: 1 / -1;
  font-size: 0.8125rem;
}
.status.failed,
.status.cancelled {
  color: var(--error);
}
/* Arms completing the run-row vocabulary the template binds at :class.
 * `resuming` is an active continuation: pinned to the accent explicitly so
 * a future default change cannot silently recolor it. `orphaned` is paused's
 * crash-class sibling — warning-colored like ProcessesSection's .status.unknown,
 * never the "still working" accent it wore unarmed. */
.status.resuming {
  color: var(--accent);
}
.status.orphaned {
  color: var(--warn);
}
.name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}
.source {
  font-size: 0.75rem;
  color: var(--muted);
}
.body {
  padding: 0.4rem 0.2rem;
  font-size: 0.875rem;
}
.actions {
  display: flex;
  gap: 0.4rem;
  margin-top: 0.3rem;
}
</style>
