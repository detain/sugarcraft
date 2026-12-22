<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { money, tokens } from '../../lib/format'
import { useAgentsStore, type ControlVerb, type MessageMode } from '../../stores/agents/agents'
import { statusIcon, type AgentRun } from '../../stores/agents/tree'
import { useConnectionStore } from '../../stores/connection'
import { useDraft, useDraftsStore } from '../../stores/drafts'
import { describe } from '../../stores/session'
import AgentTranscript from './AgentTranscript.vue'

/**
 * One delegated run, up close (roadmap O-6c; the TUI's Agent View, Appendix P
 * §5): its own transcript, followed while it runs; a box to message it —
 * read at its next step while it runs, a follow-up once it finished — and its
 * controls (pause, resume, cancel, and — for a run the conversation itself
 * delegated — send it to the background, the TUI's `Ctrl+X b`), all through
 * the run's signed mailbox.
 *
 * P-AGENT.d adds the TUI's interrupt send: the `⚡ interrupt` toggle (and the
 * Ctrl+Enter chord) deliver `mode: interrupt`, so the run skips the step's
 * unstarted sequential calls and reads the message first; a pending row
 * badges `⚡` for an interrupt and `⧗` for a plain steer — the web adds the
 * `⚡` to the TUI's `⧗` row-state vocabulary (`⧗` queued, `↻` running, `↩` replied).
 */
const props = defineProps<{ sessionId: string; run: AgentRun; readOnly?: boolean }>()
const emit = defineEmits<{ close: [] }>()

/** How often the transcript is re-read while the run is going. */
const POLL_MS = 1500

const agents = useAgentsStore()
const connection = useConnectionStore()
const drafts = useDraftsStore()
const draftKey = computed(() => `agent:${props.sessionId}:${props.run.id}`)
const draft = useDraft(() => draftKey.value)
const error = ref<string | null>(null)
const sending = ref(false)
/** Armed by the toggle or Ctrl+Enter: the next send skips unstarted calls. */
const interruptMode = ref(false)
let timer: ReturnType<typeof setInterval> | null = null

const view = computed(() => agents.transcript(props.sessionId, props.run.id))
const live = computed(() => props.run.status === 'running' || props.run.status === 'queued')
const canWrite = computed(() => !props.readOnly && connection.scopes.includes('write'))
const canContinue = computed(() => !live.value && props.run.resumeId !== null)
// As in the TUI: a nested run's Task call belongs to the run that made it.
const canBackground = computed(() => live.value && props.run.parentAgentId === null)

function stopPolling(): void {
  if (timer !== null) clearInterval(timer)
  timer = null
}

watch(() => [props.sessionId, props.run.id] as const, ([sessionId, agentId]) => {
  error.value = null
  void agents.loadTranscript(sessionId, agentId, true)
}, { immediate: true })

watch(live, (running) => {
  stopPolling()
  if (running) {
    timer = setInterval(() => void agents.loadTranscript(props.sessionId, props.run.id), POLL_MS)
  } else {
    // One last read: the run's end and its last words.
    void agents.loadTranscript(props.sessionId, props.run.id)
  }
}, { immediate: true })

onBeforeUnmount(stopPolling)

async function send(mode?: MessageMode): Promise<void> {
  const key = draftKey.value
  const typed = draft.value
  const text = typed.trim()
  if (text === '' || sending.value) return
  sending.value = true
  error.value = null
  const interrupt = mode === 'interrupt' || (mode === undefined && live.value && interruptMode.value)
  const result = await agents.message(props.sessionId, props.run.id, text, interrupt ? 'interrupt' : undefined)
  sending.value = false
  // One-shot either way: any send that rode the armed toggle releases it
  // (an explicit Ctrl/⌘+Enter send clears a stale arm too, never arms one).
  if (interrupt) interruptMode.value = false
  if (result.status === 'failed') error.value = result.error ?? 'could not send'
  else drafts.sent(key, typed)
}

async function control(verb: ControlVerb): Promise<void> {
  error.value = null
  try {
    await agents.control(props.sessionId, props.run.id, verb)
  } catch (failure) {
    error.value = describe(failure)
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Enter' || event.isComposing) return
  // Ctrl+Enter (⌘+Enter on a Mac) is the one-shot interrupt send, the TUI's chord.
  if (event.ctrlKey || event.metaKey) {
    event.preventDefault()
    void send('interrupt')
    return
  }
  if (!event.shiftKey) {
    event.preventDefault()
    void send()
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
        <template v-if="live">
          <button type="button" data-testid="agent-pause" @click="control('pause')">{{ t('web.agents.pause') }}</button>
          <button type="button" data-testid="agent-resume" @click="control('resume')">{{ t('web.agents.resume') }}</button>
          <button v-if="canBackground" type="button" data-testid="agent-background" :title="t('web.agents.background_title')" @click="control('background')">{{ t('web.agents.background_btn') }}</button>
          <button type="button" class="danger" data-testid="agent-cancel" @click="control('cancel')">{{ t('web.agents.cancel') }}</button>
        </template>
        <button v-else-if="canContinue" type="button" data-testid="agent-continue" @click="control('resume')">{{ t('web.agents.continue') }}</button>
      </div>
    </header>
    <p v-if="view.error" class="error" role="alert">{{ view.error }}</p>
    <p v-if="view.expired" class="empty" role="status" data-testid="agent-expired">{{ t('web.agents.transcript_expired') }}</p>
    <p v-else-if="view.items.length === 0 && !view.loading" class="empty">{{ t('web.agents.transcript_empty') }}</p>
    <AgentTranscript :items="view.items" />
    <ul v-if="view.pending.length > 0" class="pending" data-testid="agent-pending">
      <li v-for="(message, i) in view.pending" :key="i" :class="message.status">
        {{ t('web.agents.who_you') }} → {{ message.text }} <span class="badge" data-testid="agent-pending-badge">{{ message.status === 'queued' ? (message.mode === 'interrupt' ? '⚡ ' + t('web.agents.interrupt') : '⧗ ' + t('web.agents.pending_waiting')) : message.status === 'resuming' ? '↻ ' + t('web.agents.pending_continuing') : message.status }}</span>
        <span v-if="message.error"> — {{ message.error }}</span>
        <button v-if="message.status === 'failed'" type="button" class="link" @click="agents.dismissPending(sessionId, run.id, i)">{{ t('web.agents.dismiss') }}</button>
      </li>
    </ul>
    <p v-if="error" class="error" role="alert" data-testid="agent-error">{{ error }}</p>
    <div v-if="canWrite && (live || canContinue)" class="compose">
      <textarea
        v-model="draft"
        rows="2"
        :placeholder="live ? t('web.agents.placeholder_live', {name: run.name}) : t('web.agents.placeholder_continue', {name: run.name})"
        :aria-label="t('web.agents.message_aria')"
        data-testid="agent-input"
        @keydown="onKeydown"
      />
      <button
        v-if="live"
        type="button"
        class="interrupt"
        :class="{ on: interruptMode }"
        :aria-pressed="interruptMode"
        :title="t('web.agents.interrupt_title')"
        data-testid="agent-interrupt"
        @click="interruptMode = !interruptMode"
      >⚡ {{ t('web.agents.interrupt') }}</button>
      <button type="button" class="primary" :disabled="sending || draft.trim() === ''" data-testid="agent-send" @click="send()">{{ t('web.agents.send') }}</button>
    </div>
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
.pending {
  margin: 0;
  padding-left: 1rem;
  font-size: 0.875rem;
}
.pending .failed {
  color: var(--error);
}
.badge {
  color: var(--muted);
  font-size: 0.75rem;
}
.compose {
  display: flex;
  gap: 0.4rem;
  align-items: flex-end;
}
textarea {
  flex: 1;
  min-width: 0;
  resize: vertical;
  font: inherit;
  padding: 0.4rem 0.5rem;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 6px;
}
.interrupt {
  white-space: nowrap;
}
.interrupt.on {
  border-color: var(--accent);
  color: var(--accent);
  font-weight: 600;
}
</style>
