<script setup lang="ts">
import { computed, onBeforeUnmount, watch } from 'vue'
import { t } from '../../lib/i18n'
import { useAgentsStore } from '../../stores/agents/agents'
import { usePanelsStore } from '../../stores/agents/panels'
import { foldRuns, isLive } from '../../stores/agents/tree'
import { progressOf, useWorkflowStepsStore } from '../../stores/agents/workflowSteps'
import type { SessionState } from '../../stores/reducer'
import { progressText } from './progressText'

/**
 * The status bar's word on the session's working workflows, as in the TUI:
 * one by its name and where it stands, several by their number. It opens the
 * run, or the list of them. No workflow, no chip.
 */
const props = defineProps<{ state: SessionState }>()

const agents = useAgentsStore()
const panels = usePanelsStore()
const store = useWorkflowStepsStore()

const sessionId = computed(() => props.state.sessionId)
const working = computed(() =>
  Object.values(foldRuns(agents.seed(sessionId.value), Object.values(props.state.subagents))).filter((run) => run.kind === 'workflow' && isLive(run)),
)
/** The one working run, whose progress the chip follows. */
const only = computed(() => (working.value.length === 1 ? working.value[0] ?? null : null))
const runId = computed(() => only.value?.workflowRunId ?? null)

let leaveSession: () => void = () => {}
let leaveRun: () => void = () => {}
watch(sessionId, (id) => {
  leaveSession()
  leaveSession = agents.follow(id)
}, { immediate: true })
watch([sessionId, runId] as const, ([id, run]) => {
  leaveRun()
  leaveRun = run === null ? () => {} : store.follow(id, run)
}, { immediate: true })
onBeforeUnmount(() => {
  leaveSession()
  leaveRun()
})

const followed = computed(() => (runId.value === null ? null : store.followed(sessionId.value, runId.value)))
const text = computed(() => {
  if (only.value === null) return t('web.chrome.status.workflows', { n: working.value.length })
  const progress = followed.value === null ? '' : progressText(progressOf(followed.value))
  const name = t('web.chrome.status.workflow', { name: followed.value?.run?.name || only.value.name })
  return progress === '' ? name : `${name}: ${progress}`
})

function open(): void {
  if (only.value === null) panels.show('workflows')
  else panels.openAgent(only.value.id)
}
</script>

<template>
  <button v-if="working.length > 0" type="button" class="chip" data-testid="workflow-chip" :title="text" @click="open"><span aria-hidden="true">⚙</span> {{ text }}</button>
</template>

<style scoped>
.chip {
  font: inherit;
  color: var(--accent);
  background: transparent;
  border: 1px solid var(--line);
  border-radius: 4px;
  padding: 0.1rem 0.4rem;
  min-height: 1.5rem;
  max-width: 24rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  cursor: pointer;
}
</style>
