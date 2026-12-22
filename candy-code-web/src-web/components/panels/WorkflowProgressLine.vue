<script setup lang="ts">
import { computed, onBeforeUnmount, watch } from 'vue'
import { progressOf, useWorkflowStepsStore } from '../../stores/agents/workflowSteps'
import { progressText } from '../agents/progressText'

/** Where a workflow run stands, in one line that moves with it: its stage, how far that is, and what the stage's agents do. */
const props = defineProps<{ sessionId: string; runId: string }>()

const store = useWorkflowStepsStore()
let release: () => void = () => {}

watch(() => [props.sessionId, props.runId] as const, ([sessionId, runId]) => {
  release()
  release = store.follow(sessionId, runId)
}, { immediate: true })
onBeforeUnmount(() => release())

const text = computed(() => progressText(progressOf(store.followed(props.sessionId, props.runId))))
</script>

<template>
  <p v-if="text !== ''" class="progress" data-testid="workflow-progress">{{ text }}</p>
</template>

<style scoped>
.progress {
  margin: 0.2rem 0 0;
  font-size: 0.8125rem;
  color: var(--muted);
  overflow-wrap: anywhere;
}
</style>
