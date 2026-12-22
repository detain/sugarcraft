<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { useAgentsStore } from '../../stores/agents/agents'
import { usePanelsStore } from '../../stores/agents/panels'
import { activeCount, buildTree, foldRuns, isLive, runOfRecord, type AgentRun } from '../../stores/agents/tree'
import { STALL_TICK_MS } from '../../stores/agents/stall'
import { useConnectionStore } from '../../stores/connection'
import { useSessionStore } from '../../stores/session'
import { useSessionTreeStore } from '../../stores/sessionTree'
import AgentGroupActions from './AgentGroupActions.vue'
import AgentView from './AgentView.vue'
import SubAgentTree from './SubAgentTree.vue'
import WorkflowRunView from './WorkflowRunView.vue'

/**
 * The Agents panel (roadmap O-6c): every run of the session — the ones its
 * turns delegated, its background agents and sessions, its workflows — as a
 * live tree — the runs the server knows (`agents.subtree`, which includes
 * those finished before this tab followed the session) folded with the beats
 * the session's events are bringing now — and, for the run picked, its agent
 * view, or the steps of the workflow it is.
 */
const props = defineProps<{ sessionId: string }>()

/** How often the stored record of a run that is going is read again. */
const STORED_POLL_MS = 5000

const agents = useAgentsStore()
const panels = usePanelsStore()
const connection = useConnectionStore()
const sessionTree = useSessionTreeStore()
const session = computed(() => useSessionStore(props.sessionId))

const runs = computed(() => foldRuns(agents.seed(props.sessionId), Object.values(session.value.state.subagents)))
const tree = computed(() => buildTree(Object.values(runs.value)))
const running = computed(() => activeCount(tree.value))
const stored = ref<AgentRun | null>(null)
/** The run asked for by a link that this session knows nothing of. */
const missing = ref<string | null>(null)
const picked = computed(() => (panels.agentId === null ? null : runs.value[panels.agentId] ?? (stored.value?.id === panels.agentId ? stored.value : null)))

const canWrite = computed(() => !readOnly.value && connection.scopes.includes('write'))
const working = computed(() => Object.values(runs.value).filter(isLive))
/** The runs ticked for one action on several of them; one that ended counts no more. */
const picks = ref<ReadonlySet<string>>(new Set())
const ticked = computed(() => new Set(working.value.map((run) => run.id).filter((id) => picks.value.has(id))))

function tick(id: string): void {
  const next = new Set(ticked.value)
  if (!next.delete(id)) next.add(id)
  picks.value = next
}

let release: () => void = () => {}
watch(() => props.sessionId, (id) => {
  picks.value = new Set()
  release()
  release = agents.follow(id)
}, { immediate: true })
onUnmounted(() => release())

/**
 * CWP-03 (PTV-P01 parity): feed the store's stall detector from this panel's
 * own fold — every beat that lands re-observes at once, and the tick keeps the
 * badge honest through silence, which (unlike the server's per-tick pump) never
 * arrives as an event of its own.
 */
watch(runs, (current) => agents.observeStalls(props.sessionId, current, Date.now()), { immediate: true })
const stallClock = setInterval(() => agents.observeStalls(props.sessionId, runs.value, Date.now()), STALL_TICK_MS)
onUnmounted(() => clearInterval(stallClock))

/**
 * A run the session's events never told of — one from the sidebar's tree, a
 * link opened later — is shown by its stored record, read again while it goes.
 */
async function readStored(): Promise<void> {
  const [sessionId, runId] = [props.sessionId, panels.agentId]
  if (runId === null || runs.value[runId] !== undefined) return
  const record = await sessionTree.lookup(sessionId, runId)
  if (sessionId !== props.sessionId || runId !== panels.agentId) return
  missing.value = record === null ? runId : null
  if (record !== null) stored.value = runOfRecord(record)
}
watch(() => [props.sessionId, panels.agentId, connection.connected], () => {
  if (connection.connected) void readStored()
}, { immediate: true })
/**
 * Messages and controls go through the open session and the run's events: in
 * a session this server does not have open (a terminal does), and for a run
 * known by its record alone, there is only something to read.
 */
const readOnly = computed(() => {
  const followed = session.value.phase === 'live' && session.value.state.readOnly === null
  return (agents.notOpen[props.sessionId] === true && !followed) || (picked.value !== null && runs.value[picked.value.id] === undefined)
})
const storedClock = setInterval(() => {
  if (stored.value?.status === 'running' && stored.value.id === panels.agentId) void readStored()
}, STORED_POLL_MS)
onUnmounted(() => clearInterval(storedClock))
const stalled = computed(() =>
  Object.entries(agents.stalledRuns[props.sessionId] ?? {}).map(([agentId, seconds]) => ({
    agentId,
    name: runs.value[agentId]?.name || agentId,
    seconds,
  })),
)
/**
 * CW-COVER-B F4: rows the server trimmed off the snapshot roster to hold the
 * display cap. The folded tree below looks complete; this count says it isn't.
 */
const dropped = computed(() => session.value.state.subagentsDropped)
</script>

<template>
  <div class="agents-panel" data-testid="agents-panel">
    <WorkflowRunView v-if="picked?.workflowRunId" :session-id="sessionId" :run-id="picked.workflowRunId" :pausable="!readOnly && picked.controls?.includes('cancel')" @close="panels.closeAgent()" />
    <AgentView v-else-if="picked" :session-id="sessionId" :run="picked" :read-only="readOnly" @close="panels.closeAgent()" />
    <template v-else>
      <p v-if="missing !== null && missing === panels.agentId" class="missing" role="status" data-testid="agent-missing">{{ t('web.agents.not_found', { id: missing }) }}</p>
      <p class="summary">
        <template v-if="tree.length === 0">{{ t('web.agents.none_yet') }}</template>
        <template v-else>{{ Object.keys(runs).length === 1 ? t('web.agents.runs_one', {n: Object.keys(runs).length}) : t('web.agents.runs_other', {n: Object.keys(runs).length}) }}<template v-if="running > 0">{{ t('web.agents.runs_going', {n: running}) }}</template></template>
        <button type="button" class="link" @click="agents.refresh(sessionId)">{{ t('web.agents.refresh') }}</button>
      </p>
      <p v-if="agents.errors[sessionId]" class="error" role="alert">{{ agents.errors[sessionId] }}</p>
      <p v-if="stalled.length" class="stalled" role="status" data-testid="agent-stall-badges">
        <span v-for="s in stalled" :key="s.agentId" class="stall-chip" data-testid="agent-stall" :title="'⚠ ' + s.name + ' · ' + s.seconds + 's'">⚠ {{ s.name }} · {{ s.seconds }}s</span>
      </p>
      <AgentGroupActions v-if="canWrite && working.length > 0" :session-id="sessionId" :runs="working" :ticked="ticked" @pick="(ids: ReadonlySet<string>) => picks = ids" />
      <SubAgentTree :nodes="tree" :selected="panels.agentId" :ticked="canWrite ? ticked : undefined" @tick="tick" @open="(id: string) => panels.openAgent(id)" />
      <p v-if="dropped > 0" class="dropped" role="status" data-testid="agents-dropped">{{ dropped === 1 ? t('web.agents.dropped_one', { n: dropped }) : t('web.agents.dropped_other', { n: dropped }) }}</p>
    </template>
  </div>
</template>

<style scoped>
.agents-panel {
  display: grid;
  gap: 0.5rem;
  min-width: 0;
}
.summary {
  margin: 0;
  color: var(--muted);
  font-size: 0.875rem;
  display: flex;
  gap: 0.5rem;
  justify-content: space-between;
}
.missing {
  margin: 0;
  overflow-wrap: anywhere;
}
.error {
  margin: 0;
  color: var(--error);
  font-size: 0.875rem;
}
.stalled {
  margin: 0;
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  font-size: 0.8125rem;
}
.stall-chip {
  color: var(--error);
  border: 1px solid var(--error);
  border-radius: 999px;
  padding: 0 0.45rem;
}
.dropped {
  margin: 0;
  color: var(--muted);
  font-size: 0.8125rem;
}
</style>
