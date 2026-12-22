<script setup lang="ts">
import { computed } from 'vue'
import { t } from '../../lib/i18n'
import { money, stateName, tokens } from '../../lib/format'
import { useAgentsStore, type MessageMode, type RunTarget } from '../../stores/agents/agents'
import type { WorkflowStep } from '../../stores/agents/workflowSteps'
import { useConnectionStore } from '../../stores/connection'
import AgentTranscript from './AgentTranscript.vue'
import RunMessageBox from './RunMessageBox.vue'
import { useFollowedTranscript } from './useFollowedTranscript'

/**
 * One step of a workflow run: what its agent wrote, followed while it works,
 * and the box to message it. A command keeps no transcript and reads nothing,
 * and a step that is over is not continued: the box says so before anybody types.
 */
const props = defineProps<{ sessionId: string; runId: string; step: WorkflowStep; messagesAs: 'user' | 'parent' | null }>()
const emit = defineEmits<{ close: [] }>()

const agents = useAgentsStore()
const connection = useConnectionStore()
const canWrite = computed(() => connection.scopes.includes('write'))
const live = computed(() => props.step.status === 'running')
const target = computed<RunTarget>(() => ({ runId: props.runId, stepId: props.step.stepId }))
const view = useFollowedTranscript(() => props.sessionId, () => target.value, () => live.value, () => props.step.hasTranscript)

function send(text: string, mode?: MessageMode) {
  return agents.message(props.sessionId, target.value, text, mode)
}
</script>

<template>
  <section class="step-view" data-testid="workflow-step-view" :data-step-id="step.stepId">
    <header>
      <button type="button" class="link back" data-testid="workflow-step-back" @click="emit('close')">← {{ t('web.agents.steps_back') }}</button>
      <h3>{{ step.label || step.agent }}</h3>
      <p class="figures">
        {{ stateName(step.status) }}<template v-if="step.optional"> · {{ t('web.agents.optional') }}</template><template v-if="step.model"> · {{ step.model }}</template> · {{ tokens(step.tokens) }} tok<template v-if="step.cost > 0"> · {{ money(step.cost) }}</template>
      </p>
      <p v-if="step.error" class="error" :class="{ optional: step.optional }">{{ step.error }}</p>
    </header>
    <template v-if="step.hasTranscript">
      <p v-if="view.error" class="error" role="alert">{{ view.error }}</p>
      <p v-if="view.items.length === 0 && !view.loading" class="figures">{{ t('web.agents.transcript_empty') }}</p>
      <AgentTranscript :items="view.items" />
    </template>
    <p v-else class="figures">{{ t('web.agents.step_no_transcript') }}</p>
    <RunMessageBox
      v-if="canWrite"
      :key="step.stepId"
      step
      :draft-key="`step:${sessionId}:${runId}:${step.stepId}`"
      :name="step.agent"
      :live="live"
      :refusal="step.refusal"
      :messages-as="messagesAs"
      :pending="view.pending"
      :send="send"
      @dismiss="(i: number) => agents.dismissPending(sessionId, target, i)"
    />
  </section>
</template>

<style scoped>
.step-view,
header {
  display: grid;
  gap: 0.4rem;
  min-width: 0;
}
h3,
.figures,
.error {
  margin: 0;
}
h3 {
  font-size: 1rem;
}
.back {
  justify-self: start;
}
.figures {
  color: var(--muted);
  font-size: 0.8125rem;
}
.error {
  color: var(--error);
  font-size: 0.875rem;
  overflow-wrap: anywhere;
}
/* The run went on without it. */
.error.optional {
  color: var(--warn);
}
</style>
