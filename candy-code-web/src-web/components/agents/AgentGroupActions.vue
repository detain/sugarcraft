<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { useAgentsStore, type ControlVerb, type MessageMode, type PendingMessage } from '../../stores/agents/agents'
import { readsMessages, takesControl, type AgentRun } from '../../stores/agents/tree'
import { ProtocolError } from '../../protocol/jsonrpc'
import { describe } from '../../stores/session'
import RunMessageBox from './RunMessageBox.vue'
import { refusalText } from './refusalText'

/**
 * One action on several runs: tick them (or all that work), then stop them,
 * send them to the background or message them. Each button counts the ticked
 * runs that take its action, and the ones that refused it are named with
 * their reason. Stopping asks once more.
 */
const props = defineProps<{ sessionId: string; runs: AgentRun[]; ticked: ReadonlySet<string> }>()
const emit = defineEmits<{ pick: [ids: ReadonlySet<string>] }>()

const agents = useAgentsStore()
const stopArmed = ref(false)
const writing = ref(false)
const busy = ref(false)
const refused = ref<string[]>([])

const picked = computed(() => props.runs.filter((run) => props.ticked.has(run.id)))
const all = computed(() => picked.value.length === props.runs.length)
const stoppable = computed(() => picked.value.filter((run) => takesControl(run, 'cancel')))
const detachable = computed(() => picked.value.filter((run) => takesControl(run, 'background')))
const readers = computed(() => picked.value.filter(readsMessages))
/** The ticked ones a message does not go to, each with the reason. */
const silent = computed(() => picked.value.filter((run) => !readsMessages(run)).map((run) => ({
  id: run.id,
  text: t('web.agents.group_silent', { name: run.name, reason: refusalText(run.refusal ?? (run.kind === 'workflow' ? 'workflow' : 'finished')) }),
})))

// Another choice is another question.
watch(() => picked.value.map((run) => run.id).join(' '), () => {
  stopArmed.value = false
})
watch(() => readers.value.length, (count) => {
  if (count === 0) writing.value = false
})
watch(() => props.sessionId, () => {
  refused.value = []
})

/** Do $action on each of $runs in turn, and say which refused. */
async function each(runs: AgentRun[], action: (run: AgentRun) => Promise<string | null>): Promise<string[]> {
  busy.value = true
  const reasons: string[] = []
  for (const run of runs) {
    const reason = await action(run)
    if (reason !== null) reasons.push(`${run.name}: ${reason}`)
  }
  busy.value = false
  refused.value = reasons
  return reasons
}

async function control(runs: AgentRun[], verb: ControlVerb): Promise<void> {
  await each(runs, async (run) => {
    try {
      await agents.control(props.sessionId, run.id, verb)
      return null
    } catch (failure) {
      // It ended meanwhile, by itself or with the run that made it: nothing is left to stop.
      return verb === 'cancel' && failure instanceof ProtocolError && failure.kind === 'agent_finished' ? null : describe(failure)
    }
  })
}

async function stop(event: MouseEvent): Promise<void> {
  // The second half of a double click is no second thought.
  if (event.detail > 1 && stopArmed.value) return
  if (!stopArmed.value) {
    stopArmed.value = true
    return
  }
  stopArmed.value = false
  await control(stoppable.value, 'cancel')
}

async function send(text: string, mode?: MessageMode): Promise<PendingMessage> {
  const runs = readers.value
  const reasons = await each(runs, async (run) => {
    const sent = await agents.message(props.sessionId, run.id, text, mode)
    if (sent.status !== 'failed') return null
    // Said here; a second copy waiting in the run's own view would only be in the way.
    agents.dismissFailed(props.sessionId, run.id, text)
    return sent.error ?? t('web.agents.send_failed')
  })
  // Kept in the box when nobody got it, so that it can be sent again.
  if (reasons.length === runs.length) return { text, status: 'failed', error: t('web.agents.group_none_got_it') }
  writing.value = false
  return { text, status: 'queued' }
}
</script>

<template>
  <div class="group" role="group" :aria-label="t('web.agents.group_aria')" data-testid="agent-group">
    <div class="bar">
      <label class="all">
        <input type="checkbox" :checked="all" :indeterminate="picked.length > 0 && !all" data-testid="agent-tick-all" @change="emit('pick', new Set(all ? [] : runs.map((run) => run.id)))">
        {{ t('web.agents.group_all') }}
      </label>
      <template v-if="picked.length > 0">
        <button v-if="readers.length > 0" type="button" :aria-expanded="writing" :disabled="busy" data-testid="agent-group-message" @click="writing = !writing">{{ t('web.agents.group_message', { n: readers.length }) }}</button>
        <button v-if="detachable.length > 0" type="button" :title="t('web.agents.background_title')" :disabled="busy" data-testid="agent-group-background" @click="control(detachable, 'background')">{{ t('web.agents.group_background', { n: detachable.length }) }}</button>
        <button v-if="stoppable.length > 0" type="button" class="danger" :disabled="busy" data-testid="agent-group-stop" @click="stop">{{ stopArmed ? t('web.agents.group_stop_sure', { n: stoppable.length }) : t('web.agents.group_stop', { n: stoppable.length }) }}</button>
        <button v-if="stopArmed" type="button" class="link" data-testid="agent-group-stop-not" @click="stopArmed = false">{{ t('web.agents.group_stop_not') }}</button>
      </template>
    </div>
    <ul v-if="writing && readers.length > 0 && silent.length > 0" class="silent" role="note" data-testid="agent-group-silent">
      <li v-for="one in silent" :key="one.id">{{ one.text }}</li>
    </ul>
    <RunMessageBox
      v-if="writing && readers.length > 0"
      :draft-key="`agents:${sessionId}`"
      :name="t('web.agents.group_name', { n: readers.length })"
      live
      :refusal="null"
      :messages-as="readers.some((run) => run.messagesAs === 'parent') ? 'parent' : 'user'"
      :pending="[]"
      :send="send"
    />
    <ul v-if="refused.length > 0" class="refused" role="alert" data-testid="agent-group-refused">
      <li v-for="reason in refused" :key="reason">{{ reason }}</li>
    </ul>
  </div>
</template>

<style scoped>
.group {
  display: grid;
  gap: 0.4rem;
  min-width: 0;
}
.bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.4rem;
  font-size: 0.875rem;
}
.all {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  padding-left: 0.5rem;
}
.refused,
.silent {
  margin: 0;
  padding-left: 1rem;
  color: var(--error);
  font-size: 0.875rem;
}
.silent {
  color: var(--muted);
}
</style>
