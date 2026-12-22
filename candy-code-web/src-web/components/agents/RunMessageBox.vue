<script setup lang="ts">
import { computed, ref } from 'vue'
import { t } from '../../lib/i18n'
import type { MessageRefusal } from '../../protocol/generated'
import type { MessageMode, PendingMessage } from '../../stores/agents/agents'
import { useDraft, useDraftsStore } from '../../stores/drafts'

/**
 * The box that messages a run or a step of a workflow: what was sent and not
 * read yet, then the input — or, where nobody would read a message, why not,
 * instead of a box that refuses it afterwards. Under the input it says what a
 * message can do there: when it is read, as whose, and what becomes of one
 * nobody read.
 *
 * P-AGENT.d adds the TUI's interrupt send: the `⚡ interrupt` toggle (and the
 * Ctrl+Enter chord) deliver `mode: interrupt`, so the run skips the step's
 * unstarted sequential calls and reads the message first; a pending row
 * badges `⚡` for an interrupt and `⧗` for a plain steer — the web adds the
 * `⚡` to the TUI's `⧗` row-state vocabulary (`⧗` queued, `↻` running, `↩` replied).
 */
const props = defineProps<{
  /** What is being typed is kept under this name while the box is not on screen. */
  draftKey: string
  name: string
  /** Whether it works now; one that does not is continued by the message. */
  live: boolean
  /** Whether it is a step of a workflow, whose unread messages wait for a resume. */
  step?: boolean
  refusal: MessageRefusal | null
  messagesAs: 'user' | 'parent' | null
  pending: PendingMessage[]
  send: (text: string, mode?: MessageMode) => Promise<PendingMessage>
}>()
const emit = defineEmits<{ dismiss: [index: number] }>()

const REASONS: Record<MessageRefusal, () => string> = {
  workflow: () => t('web.agents.refused_workflow'),
  command: () => t('web.agents.refused_command'),
  starting: () => t('web.agents.refused_starting'),
  finished: () => t('web.agents.refused_finished'),
  session_over: () => t('web.agents.refused_session_over'),
  fork_over: () => t('web.agents.refused_fork_over'),
  no_mailbox: () => t('web.agents.refused_no_mailbox'),
}

/** Nothing more happens to these: the reader takes them away. */
const SETTLED: PendingMessage['status'][] = ['failed', 'undelivered', 'kept']

const drafts = useDraftsStore()
const draft = useDraft(() => props.draftKey)
const error = ref<string | null>(null)
const sending = ref(false)
/** Armed by the toggle or Ctrl+Enter: the next send skips unstarted calls. */
const interruptMode = ref(false)

const reason = computed(() => (props.refusal === null ? null : REASONS[props.refusal]()))
const limits = computed(() => {
  if (!props.live) return [t('web.agents.limit_continue')]
  return [
    t('web.agents.limit_next_step'),
    props.step ? t('web.agents.limit_unread_step') : t('web.agents.limit_unread'),
    ...(props.messagesAs === 'parent' ? [t('web.agents.limit_as_parent')] : []),
  ]
})

async function submit(mode?: MessageMode): Promise<void> {
  const key = props.draftKey
  const typed = draft.value
  const text = typed.trim()
  if (text === '' || sending.value) return
  sending.value = true
  error.value = null
  const interrupt = mode === 'interrupt' || (mode === undefined && props.live && interruptMode.value)
  const result = await props.send(text, interrupt ? 'interrupt' : undefined)
  sending.value = false
  // One-shot either way: any send that rode the armed toggle releases it
  // (an explicit Ctrl/⌘+Enter send clears a stale arm too, never arms one).
  if (interrupt) interruptMode.value = false
  if (result.status === 'failed') error.value = result.error ?? t('web.agents.send_failed')
  // What was typed while it went is not part of it.
  else drafts.sent(key, typed)
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Enter' || event.isComposing) return
  // Ctrl+Enter (⌘+Enter on a Mac) is the one-shot interrupt send, the TUI's chord.
  if (event.ctrlKey || event.metaKey) {
    event.preventDefault()
    void submit('interrupt')
    return
  }
  if (!event.shiftKey) {
    event.preventDefault()
    void submit()
  }
}

function badge(message: PendingMessage): string {
  switch (message.status) {
    case 'resuming':
      return '↻ ' + t('web.agents.pending_continuing')
    case 'sending':
      return t('web.agents.pending_sending')
    case 'failed':
      return '✗ ' + t('web.agents.pending_failed')
    case 'undelivered':
      return '✗ ' + t('web.agents.pending_undelivered')
    case 'kept':
      return '⧗ ' + t('web.agents.pending_kept')
  }
  const waiting = message.mode === 'interrupt' ? '⚡ ' + t('web.agents.interrupt') : '⧗ ' + t('web.agents.pending_waiting')
  return message.from === 'parent' ? `${waiting} · ${t('web.agents.sent_as_parent')}` : waiting
}
</script>

<template>
  <div class="message-box">
    <ul v-if="pending.length > 0" class="pending" data-testid="agent-pending">
      <li v-for="(message, i) in pending" :key="i" :class="message.status">
        {{ t('web.agents.who_you') }} → {{ message.text }} <span class="badge" data-testid="agent-pending-badge">{{ badge(message) }}</span>
        <span v-if="message.error"> — {{ message.error }}</span>
        <button v-if="SETTLED.includes(message.status)" type="button" class="link" @click="emit('dismiss', i)">{{ t('web.agents.dismiss') }}</button>
      </li>
    </ul>
    <p v-if="error" class="error" role="alert" data-testid="agent-error">{{ error }}</p>
    <p v-if="reason !== null" class="limits" role="note" data-testid="agent-unreachable">{{ reason }}</p>
    <!-- It ended while a message was being typed: the text is the writer's, to copy or to drop. -->
    <div v-if="reason !== null && draft.trim() !== ''" class="kept" data-testid="agent-draft-kept">
      <p class="limits">{{ t('web.agents.draft_kept') }}</p>
      <textarea :value="draft" rows="2" readonly :aria-label="t('web.agents.draft_kept')" />
      <button type="button" class="link" data-testid="agent-draft-drop" @click="draft = ''">{{ t('web.agents.dismiss') }}</button>
    </div>
    <template v-if="reason === null">
      <div class="compose">
        <textarea
          v-model="draft"
          rows="2"
          :placeholder="live ? t('web.agents.placeholder_live', { name }) : t('web.agents.placeholder_continue', { name })"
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
        <button type="button" class="primary" :disabled="sending || draft.trim() === ''" data-testid="agent-send" @click="submit()">{{ t('web.agents.send') }}</button>
      </div>
      <p class="limits" role="note" data-testid="agent-limits">{{ limits.join(' ') }}</p>
    </template>
  </div>
</template>

<style scoped>
.message-box {
  display: grid;
  gap: 0.4rem;
  min-width: 0;
}
.error {
  margin: 0;
  color: var(--error);
  font-size: 0.875rem;
}
.limits {
  margin: 0;
  color: var(--muted);
  font-size: 0.8125rem;
}
.pending {
  margin: 0;
  padding-left: 1rem;
  font-size: 0.875rem;
}
.pending .failed,
.pending .undelivered {
  color: var(--error);
}
.badge {
  color: var(--muted);
  font-size: 0.75rem;
}
.kept {
  display: grid;
  gap: 0.2rem;
  justify-items: start;
}
.kept textarea {
  width: 100%;
  box-sizing: border-box;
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
