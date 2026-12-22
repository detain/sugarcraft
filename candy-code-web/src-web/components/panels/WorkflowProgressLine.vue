<script setup lang="ts">
import { computed, onBeforeUnmount, watch } from 'vue'
import { t } from '../../lib/i18n'
import { progressOf, useWorkflowStepsStore } from '../../stores/agents/workflowSteps'

/** Where a workflow run stands, in one line that moves with it: its stage, how far that is, and what the stage's agents do. */
const props = defineProps<{ sessionId: string; runId: string }>()

const store = useWorkflowStepsStore()
let release: () => void = () => {}

watch(() => [props.sessionId, props.runId] as const, ([sessionId, runId]) => {
  release()
  release = store.follow(sessionId, runId)
}, { immediate: true })
onBeforeUnmount(() => release())

const progress = computed(() => progressOf(store.followed(props.sessionId, props.runId)))
const parts = computed(() => {
  const now = progress.value
  if (now === null) return []
  return [
    t('web.panels.wf_stage', { stage: now.stage, n: now.index, total: now.total }),
    ...(now.running > 0 ? [t('web.panels.wf_steps_running', { n: now.running })] : []),
    ...(now.done > 0 ? [t('web.panels.wf_steps_done', { n: now.done })] : []),
    ...(now.failed > 0 ? [t('web.panels.wf_steps_failed', { n: now.failed })] : []),
  ]
})
</script>

<template>
  <p v-if="parts.length > 0" class="progress" data-testid="workflow-progress">{{ parts.join(' · ') }}</p>
</template>

<style scoped>
.progress {
  margin: 0.2rem 0 0;
  font-size: 0.8125rem;
  color: var(--muted);
  overflow-wrap: anywhere;
}
</style>
