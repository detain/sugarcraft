<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { money, tokens } from '../../lib/format'
import { useAgentsStore, type ControlVerb, type MessageMode } from '../../stores/agents/agents'
import { isLive, statusIcon, type AgentRun } from '../../stores/agents/tree'
import { useConnectionStore } from '../../stores/connection'
import { describe } from '../../stores/session'
import AgentTranscript from './AgentTranscript.vue'
import RunMessageBox from './RunMessageBox.vue'
import { useFollowedTranscript } from './useFollowedTranscript'

/**
 * One delegated run, up close (roadmap O-6c; the TUI's Agent View, Appendix P
 * §5): its own transcript, followed while it runs; a box to message it —
 * read at its next step while it runs, a follow-up once it finished — and its
 * controls (pause, resume, cancel, and — for a run the conversation itself
 * delegated — send it to the background, the TUI's `Ctrl+X b`), all through
 * the run's signed mailbox. A background run is the same view: the server says
 * which controls it takes, and why a message would not be read.
 */
const props = defineProps<{ sessionId: string; run: AgentRun; readOnly?: boolean }>()
const emit = defineEmits<{ close: [] }>()

const agents = useAgentsStore()
const connection = useConnectionStore()
const error = ref<string | null>(null)

const live = computed(() => isLive(props.run))
const view = useFollowedTranscript(() => props.sessionId, () => props.run.id, () => live.value)
const canWrite = computed(() => !props.readOnly && connection.scopes.includes('write'))
const canContinue = computed(() => !live.value && props.run.resumeId !== null)
const refusal = computed(() => (live.value || canContinue.value ? props.run.refusal : props.run.refusal ?? 'finished'))

watch(() => [props.sessionId, props.run.id] as const, () => {
  error.value = null
})

/** What the server said the run takes; for a run only its beats told of, what any delegated one does. */
function takes(verb: ControlVerb): boolean {
  if (!live.value) return false
  // As in the TUI: a nested run's Task call belongs to the run that made it.
  return props.run.controls?.includes(verb) ?? (verb !== 'background' || props.run.parentAgentId === null)
}

function send(text: string, mode?: MessageMode) {
  error.value = null
  return agents.message(props.sessionId, props.run.id, text, mode)
}

async function control(verb: ControlVerb): Promise<void> {
  error.value = null
  try {
    await agents.control(props.sessionId, props.run.id, verb)
  } catch (failure) {
    error.value = describe(failure)
  }
}
</script>

<template>
  <section class="agent-view" data-testid="agent-view" :data-agent-id="run.id" :data-status="run.status">
    <header>
      <button type="button" class="link back" data-testid="agent-back" @click="emit('close')">← {{ t('web.agents.back') }}</button>
      <h3><span class="icon" :class="run.status" aria-hidden="true">{{ statusIcon(run.status) }}</span> {{ run.name }}</h3>
      <p v-if="run.description || run.task" class="task">{{ run.description || run.task }}</p>
      <p class="figures">
        {{ run.status }}<template v-if="run.maxSteps > 0"> · {{ t('web.agents.step_count', {step: run.step, max: run.maxSteps}) }}</template> · {{ tokens(run.tokens) }} tok<template v-if="run.cost > 0"> · {{ money(run.cost) }}</template><template v-if="run.model"> · {{ run.model }}</template>
      </p>
      <p v-if="run.error" class="error">{{ run.error }}</p>
      <div v-if="canWrite" class="controls">
        <button v-if="takes('pause')" type="button" data-testid="agent-pause" @click="control('pause')">{{ t('web.agents.pause') }}</button>
        <button v-if="takes('resume')" type="button" data-testid="agent-resume" @click="control('resume')">{{ t('web.agents.resume') }}</button>
        <button v-if="takes('background')" type="button" data-testid="agent-background" :title="t('web.agents.background_title')" @click="control('background')">{{ t('web.agents.background_btn') }}</button>
        <button v-if="takes('cancel')" type="button" class="danger" data-testid="agent-cancel" @click="control('cancel')">{{ t('web.agents.cancel') }}</button>
        <button v-if="canContinue" type="button" data-testid="agent-continue" @click="control('resume')">{{ t('web.agents.continue') }}</button>
      </div>
    </header>
    <p v-if="view.error" class="error" role="alert">{{ view.error }}</p>
    <p v-if="view.expired" class="empty" role="status" data-testid="agent-expired">{{ t('web.agents.transcript_expired') }}</p>
    <p v-else-if="view.items.length === 0 && !view.loading" class="empty">{{ t('web.agents.transcript_empty') }}</p>
    <AgentTranscript :items="view.items" />
    <p v-if="error" class="error" role="alert">{{ error }}</p>
    <RunMessageBox
      v-if="canWrite"
      :key="run.id"
      :draft-key="`agent:${sessionId}:${run.id}`"
      :name="run.name"
      :live="live"
      :refusal="refusal"
      :messages-as="run.messagesAs"
      :pending="view.pending"
      :send="send"
      @dismiss="(i: number) => agents.dismissPending(sessionId, run.id, i)"
    />
  </section>
</template>

<style scoped>
.agent-view {
  display: grid;
  gap: 0.6rem;
  min-width: 0;
}
header {
  display: grid;
  gap: 0.25rem;
}
.back,
.controls {
  justify-self: start;
}
h3 {
  margin: 0;
  font-size: 1rem;
}
.icon.running {
  color: var(--accent);
}
.icon.done {
  color: var(--ok);
}
.icon.failed,
.icon.cancelled {
  color: var(--error);
}
.task {
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}
.figures,
.empty {
  margin: 0;
  color: var(--muted);
  font-size: 0.8125rem;
}
.controls {
  display: flex;
  gap: 0.4rem;
  flex-wrap: wrap;
}
.error {
  margin: 0;
  color: var(--error);
  font-size: 0.875rem;
}
</style>
