<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { oneLine } from '../../lib/format'
import { useAgentsStore } from '../../stores/agents/agents'
import { useLingerStore } from '../../stores/agents/linger'
import { usePanelsStore } from '../../stores/agents/panels'
import { buildTree, foldRuns, isLive, statusIcon, type AgentNode, type AgentRun } from '../../stores/agents/tree'
import { useSessionStore } from '../../stores/session'

/**
 * The working line (P-AGENT.d, OpenClaw's "N agents running" countdown and
 * launch rows): while the session has delegated runs going, one line under
 * the transcript counts them and lists each one's live activity. One that ended
 * stays for the moment the `agentListLingerSeconds` setting gives it, marked
 * with how it ended; in the Agents panel it stays for good. A row opens
 * that run's agent view, exactly like the tree's rows do. Sits in the
 * transcript's `#after` slot, so it reads as the tail of the conversation.
 */
const props = defineProps<{ sessionId: string }>()

const agents = useAgentsStore()
const panels = usePanelsStore()
const linger = useLingerStore()
const session = computed(() => useSessionStore(props.sessionId))

let release: () => void = () => {}
watch(() => props.sessionId, (id) => {
  release()
  release = agents.follow(id)
}, { immediate: true })
onBeforeUnmount(() => release())

const runs = computed(() => foldRuns(agents.seed(props.sessionId), Object.values(session.value.state.subagents)))

/** Every run at any depth, in tree order. */
const ordered = computed<AgentRun[]>(() => {
  const walk = (nodes: AgentNode[]): AgentRun[] => nodes.flatMap((node) => [node.run, ...walk(node.children)])
  return walk(buildTree(Object.values(runs.value)))
})
const running = computed(() => ordered.value.filter(isLive))

/** When each run this list showed working was seen to have ended, on the page's clock; null while it works. */
const seen = ref<Record<string, number | null>>({})
const now = ref(Date.now())
let sweep: ReturnType<typeof setTimeout> | null = null

/** Drop the runs whose time is up, and come back when the next one's is. */
function settle(): void {
  if (sweep !== null) clearTimeout(sweep)
  sweep = null
  now.value = Date.now()
  const next: Record<string, number | null> = {}
  let soonest = Infinity
  for (const run of ordered.value) {
    if (isLive(run)) {
      next[run.id] = null
      continue
    }
    const since = seen.value[run.id]
    if (since === undefined) continue
    const ended = since ?? now.value
    const left = ended + linger.seconds * 1000 - now.value
    if (left <= 0) continue
    next[run.id] = ended
    soonest = Math.min(soonest, left)
  }
  seen.value = next
  if (soonest !== Infinity) sweep = setTimeout(settle, soonest)
}

watch([ordered, () => linger.seconds], settle, { immediate: true })
watch(() => running.value.length > 0, (some) => {
  if (some) void linger.need()
}, { immediate: true })
onBeforeUnmount(() => {
  if (sweep !== null) clearTimeout(sweep)
})

/** The runs listed: those that work, and for a moment those that just ended. */
const listed = computed(() => ordered.value.filter((run) => isLive(run) || seen.value[run.id] != null))

function activity(run: AgentRun): string {
  const call = run.calls[run.calls.length - 1]
  if (call && run.status === 'running') return oneLine(call.label, 100)
  return oneLine(run.task || run.description, 100)
}
</script>

<template>
  <section v-if="listed.length > 0" class="running-line" data-testid="running-agents-line">
    <p v-if="running.length > 0" class="head" data-testid="running-agents-count">⠋ {{ running.length === 1 ? t('web.agents.line_one', {n: running.length}) : t('web.agents.line_other', {n: running.length}) }}</p>
    <ul class="rows">
      <li v-for="run in listed" :key="run.id">
        <button
          type="button"
          class="row"
          :title="run.task || run.name"
          data-testid="running-agents-row"
          :data-agent-id="run.id"
          :data-status="run.status"
          @click="panels.openAgent(run.id)"
        >
          <span class="name"><template v-if="!isLive(run)">{{ statusIcon(run.status) }} </template>{{ run.name }}</span>
          <span class="activity">{{ activity(run) }}</span>
        </button>
      </li>
    </ul>
  </section>
</template>

<style scoped>
.running-line {
  display: grid;
  gap: 0.2rem;
  padding: 0.35rem 0.5rem;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: var(--bg);
  min-width: 0;
}
.head {
  margin: 0;
  font-size: 0.8125rem;
  font-weight: 600;
  color: var(--accent);
}
.rows {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.1rem;
}
.row {
  display: flex;
  gap: 0.5rem;
  width: 100%;
  text-align: left;
  padding: 0.1rem 0.2rem;
  background: none;
  border: none;
  font: inherit;
  font-size: 0.8125rem;
  color: var(--text);
  min-width: 0;
  cursor: pointer;
}
.row:hover {
  color: var(--accent);
}
.name {
  font-weight: 600;
  white-space: nowrap;
}
.activity {
  color: var(--muted);
  font-family: var(--mono);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}
</style>
