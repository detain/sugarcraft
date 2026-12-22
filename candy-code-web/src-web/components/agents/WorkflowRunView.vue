<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { money, oneLine, stateName, tokens } from '../../lib/format'
import { useWorkflowStepsStore, type WorkflowStep } from '../../stores/agents/workflowSteps'
import { useWorkflowsStore } from '../../stores/agents/workflows'
import { useConnectionStore } from '../../stores/connection'
import { describe } from '../../stores/session'
import WorkflowStepView from './WorkflowStepView.vue'
import { stepIcon } from './stepIcon'
import { withoutText } from './withoutText'

/**
 * One workflow run, up close: its stages in the plan's order, and under each
 * the agents and commands it started, as they go. A step opens its transcript
 * and the box to message it. Looking never touches the run.
 */
const props = defineProps<{ sessionId: string; runId: string; pausable?: boolean }>()
const emit = defineEmits<{ close: [] }>()

const store = useWorkflowStepsStore()
const workflows = useWorkflowsStore()
const connection = useConnectionStore()
const stepId = ref<string | null>(null)
const error = ref<string | null>(null)
/** What the server answered to a pause, until the run itself says how it stands. */
const answered = ref<string | null>(null)
let release: () => void = () => {}

watch(() => [props.sessionId, props.runId] as const, ([sessionId, runId]) => {
  release()
  stepId.value = null
  error.value = null
  answered.value = null
  release = store.follow(sessionId, runId)
}, { immediate: true })
onBeforeUnmount(() => release())

const followed = computed(() => store.followed(props.sessionId, props.runId))
const run = computed(() => followed.value.run)
watch(() => run.value?.status, () => {
  answered.value = null
})
const pausing = computed(() => workflows.isPausing(props.sessionId, props.runId))
const step = computed(() => followed.value.steps.find((one) => one.stepId === stepId.value) ?? null)
const canWrite = computed(() => connection.scopes.includes('write'))

/** Each stage with the steps it started; steps of a stage the plan does not name come last. */
const stages = computed(() => {
  const byStage = new Map<string, WorkflowStep[]>()
  for (const one of followed.value.steps) byStage.set(one.topStage, [...(byStage.get(one.topStage) ?? []), one])
  const planned = (run.value?.stages ?? []).map((stage) => ({ ...stage, steps: byStage.get(stage.name) ?? [] }))
  const known = new Set(planned.map((stage) => stage.name))
  return [
    ...planned,
    ...[...byStage].filter(([name]) => !known.has(name)).map(([name, steps]) => ({ name, status: '', round: 1, error: null, optional: undefined, steps })),
  ]
})

function label(one: WorkflowStep): string {
  return [one.stage === one.topStage ? null : one.stage, one.item, one.step, one.role].filter((part) => part !== null && part !== '').join(' · ') || one.agent
}

async function pause(): Promise<void> {
  error.value = null
  const asked = props.runId
  try {
    const status = await workflows.pause(props.sessionId, asked)
    if (asked === props.runId && run.value?.status === 'running') answered.value = status
  } catch (failure) {
    error.value = describe(failure)
  }
}
</script>

<template>
  <WorkflowStepView v-if="step" :session-id="sessionId" :run-id="runId" :step="step" :messages-as="followed.messagesAs" @close="stepId = null" />
  <section v-else class="run-view" data-testid="workflow-run-view" :data-run-id="runId">
    <header>
      <button type="button" class="link back" data-testid="workflow-run-back" @click="emit('close')">← {{ t('web.agents.back') }}</button>
      <h3>{{ run?.name || runId }}</h3>
      <p v-if="run" class="figures" data-testid="workflow-run-state">{{ stateName(answered ?? run.status) }}<span v-if="withoutText(run.optionalFailed)" class="optional">, {{ withoutText(run.optionalFailed) }}</span></p>
      <div v-if="canWrite && pausable && run?.status === 'running' && answered !== 'paused'" class="controls">
        <button type="button" data-testid="workflow-run-pause" :disabled="pausing" @click="pause">{{ t('web.panels.wf_pause') }}</button>
      </div>
    </header>
    <p v-if="error || followed.error" class="error" role="alert">{{ error || followed.error }}</p>
    <p v-if="run && stages.length === 0" class="figures">{{ t('web.agents.steps_none') }}</p>
    <ol class="stages">
      <li v-for="stage in stages" :key="stage.name" data-testid="workflow-stage" :data-stage="stage.name" :data-status="stage.status" :data-optional="stage.optional">
        <p class="stage"><span class="icon" :class="[stage.status, { optional: stage.optional }]" aria-hidden="true">{{ stepIcon(stage.status) }}</span> {{ stage.name }} <span class="figures">{{ stateName(stage.status) }}<template v-if="stage.optional"> · {{ t('web.agents.optional') }}</template></span></p>
        <p v-if="stage.error" class="error" :class="{ optional: stage.optional }">{{ stage.error }}</p>
        <ul v-if="stage.steps.length > 0" class="steps">
          <li v-for="one in stage.steps" :key="one.stepId">
            <button type="button" class="step" :data-status="one.status" :data-step-id="one.stepId" data-testid="workflow-step" @click="stepId = one.stepId">
              <span class="icon" :class="[one.status, { optional: one.optional }]" aria-hidden="true">{{ stepIcon(one.status) }}</span>
              <span class="name">{{ label(one) }}</span>
              <span class="figures">{{ stateName(one.status) }}<template v-if="one.optional"> · {{ t('web.agents.optional') }}</template><template v-if="one.model"> · {{ one.model }}</template><template v-if="one.tokens > 0"> · {{ tokens(one.tokens) }} tok</template><template v-if="one.cost > 0"> · {{ money(one.cost) }}</template></span>
              <span v-if="one.error" class="error" :class="{ optional: one.optional }">{{ oneLine(one.error, 140) }}</span>
            </button>
          </li>
        </ul>
      </li>
    </ol>
  </section>
</template>

<style scoped>
.run-view,
header,
.stages {
  display: grid;
  gap: 0.4rem;
  min-width: 0;
}
.stages,
.steps {
  list-style: none;
  margin: 0;
  padding: 0;
}
.steps {
  display: grid;
  gap: 0.2rem;
  margin: 0.2rem 0 0 0.9rem;
}
h3,
.stage,
.figures,
.error {
  margin: 0;
}
h3 {
  font-size: 1rem;
}
.back,
.controls {
  justify-self: start;
}
.stage {
  font-weight: 600;
}
.stage .figures {
  font-weight: 400;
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
.step {
  display: grid;
  grid-template-columns: 1.2em 1fr;
  gap: 0.1rem 0.4rem;
  width: 100%;
  text-align: left;
  background: var(--bg);
  min-width: 0;
}
.step .name,
.step .figures {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}
.step .figures,
.step .error {
  grid-column: 2;
}
.icon.running {
  color: var(--accent);
}
.icon.completed {
  color: var(--ok);
}
.icon.failed,
.icon.timed_out {
  color: var(--error);
}
/* It failed, and the run went on without it: no failure of the run. */
.icon.optional,
.error.optional,
.figures .optional {
  color: var(--warn);
}
</style>
