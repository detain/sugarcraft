<script setup lang="ts">
import { askKey } from '../../lib/askContent'
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import LiveReply from '../LiveReply.vue'
import PermissionCard from '../PermissionCard.vue'
import { answerOptions, type PolicyScope, type Refused, type Reply } from '../../lib/askAnswer'
import { keyArgument, oneLine, sessionLabel, sessionStatus, spendLabel } from '../../lib/format'
import { besideError } from '../../lib/besideError'
import { unsentText } from '../../lib/unsentText'
import { useApprovalsStore } from '../../stores/approvals'
import { useConnectionStore } from '../../stores/connection'
import { useDraft, useDraftsStore } from '../../stores/drafts'
import type { TranscriptItem } from '../../stores/reducer'
import { describe, useSessionStore, type SessionStore } from '../../stores/session'
import { useSessionsStore } from '../../stores/sessions'

/**
 * One session in the grid (Appendix O §7.4): its status, step and spend, the
 * last few things that happened, the reply so far — a narrated tail unless
 * this tile is in focus — its open questions, answerable here, and a line to
 * type into: a prompt when the session is idle, a steer while a turn runs.
 */
const props = defineProps<{ id: string; focused: boolean }>()
const emit = defineEmits<{ focus: []; maximize: []; close: [] }>()

const RECENT = 4
const TAIL_CHARS = 600

const connection = useConnectionStore()
const sessions = useSessionsStore()
const approvals = useApprovalsStore()
const drafts = useDraftsStore()
const text = useDraft(() => `tile:${props.id}`)
const sending = ref(false)
const error = ref<string | null>(null)
// The server's persistence verdict for the last answer attempted here.
const notice = ref<string | null>(null)
const sendNotice = computed(() => besideError(session.value.sendNotice, error.value))

const session = computed<SessionStore>(() => useSessionStore(props.id))
const state = computed(() => session.value.state)
const summary = computed(() => sessions.byId[props.id])
const title = computed(() => sessionLabel(summary.value, props.id))
const canAnswer = computed(() => connection.scopes.includes('approve'))
const asks = computed(() => approvals.countFor(props.id))
const status = computed(() => state.value.status)
const statusText = computed(() => {
  if (status.value === 'busy' && state.value.maxSteps > 0) return t('web.chrome.status.step', { step: state.value.step, max: state.value.maxSteps })
  if (status.value === 'idle' && state.value.queue.length > 0) return t('web.composer.queue_count', { n: state.value.queue.length })
  return sessionStatus(status.value)
})
const spent = computed(() => state.value.spentUsd + (state.value.turnId !== null ? state.value.turnUsage?.costUsd ?? 0 : 0))
const live = computed(() => state.value.live?.text ?? '')

function line(item: TranscriptItem): string {
  switch (item.kind) {
    case 'user':
      return `${t('web.grid.tile_you')} ▸ ${oneLine(item.content, 140)}`
    case 'assistant':
      return oneLine(item.content, 160)
    case 'notice':
      return oneLine(item.content, 140)
    case 'tool': {
      const mark = item.status === 'done' ? '✔' : item.status === 'running' ? '◌' : '✖'
      return `${mark} ${item.name} ${keyArgument(item.arguments)}`.trim()
    }
  }
}

const recent = computed(() => state.value.items.slice(-RECENT).map((item) => ({ key: item.key, kind: item.kind, text: line(item) })))

watch(() => props.id, (id, previous) => {
  if (previous !== undefined) useSessionStore(previous).release()
  error.value = null
  useSessionStore(id).retain()
}, { immediate: true })

onBeforeUnmount(() => session.value.release())

// The first connect (or a reconnect after a sign-in) after this tile opened.
watch(() => connection.connected, (connected) => {
  if (connected && session.value.phase === 'idle') void session.value.subscribe()
})

async function send(): Promise<void> {
  const key = `tile:${props.id}`
  const typed = text.value
  const prompt = typed.trim()
  if (prompt === '' || sending.value || !connection.connected) return
  sending.value = true
  error.value = null
  try {
    await session.value.send(prompt, 'steer')
    const since = unsentText(drafts.texts[key] ?? '', typed)
    if (since === '') drafts.drop(key)
    else drafts.put(key, since)
  } catch (failure) {
    error.value = describe(failure)
  } finally {
    sending.value = false
  }
}

async function answer(askId: string, reply: Reply, cascade: boolean, note: string, failed: Refused, save = false, scope?: PolicyScope, pattern?: string): Promise<void> {
  notice.value = null
  // candy-code-web-033: the refusal row must not outlive the card it names.
  // A terminal refusal (already_resolved/ask_not_found) is swallowed into the
  // store's roster drop and unmounts the tile's card; clearing on every
  // attempt (the drawer's semantics) retires the row with it, while a
  // non-terminal refusal re-sets it in the catch (MA-34 posture, unchanged).
  error.value = null
  try {
    notice.value = await session.value.respond(askId, reply, answerOptions(cascade, note, save, scope, pattern))
  } catch (failure) {
    // The question is still open: its buttons are the user's again.
    if (!failed(failure)) error.value = describe(failure)
  }
}
</script>

<template>
  <article
    class="tile"
    :class="{ focused }"
    data-testid="grid-tile"
    :data-session-id="id"
    :data-focused="focused ? 'true' : 'false'"
    :data-status="status"
    :data-phase="session.phase"
    :aria-label="title"
    @mousedown="emit('focus')"
    @focusin="emit('focus')"
  >
    <header>
      <span class="dot" :class="status" aria-hidden="true" />
      <strong class="name" :title="id">{{ title }}</strong>
      <span class="meta" data-testid="tile-spend">{{ statusText }} · {{ spendLabel(spent, state.unpriced) }}</span>
      <span v-if="asks > 0" class="badge" :title="t('web.grid.tile_asks_title', {n: asks})" data-testid="tile-ask-badge">{{ asks }}</span>
      <button type="button" class="link" :title="t('web.grid.tile_open_tab')" :aria-label="t('web.grid.tile_open_tab')" data-testid="tile-maximize" @click.stop="emit('maximize')">&#10530;</button>
      <button type="button" class="link" :title="t('web.grid.tile_close_tile')" :aria-label="t('web.grid.tile_close_tile')" data-testid="tile-close" @click.stop="emit('close')">&#10005;</button>
    </header>
    <div class="body">
      <p v-if="session.error" class="error">{{ session.error }}</p>
      <p v-if="recent.length === 0 && !live" class="empty">{{ t('web.grid.tile_empty') }}</p>
      <ul class="recent">
        <li v-for="item in recent" :key="item.key" :class="item.kind">{{ item.text }}</li>
      </ul>
      <!-- The transcript law (ISS-108): a polite region fed every streaming
           delta spams a screen reader, so only what the user is watching is
           announced. A tile no one has focused is background noise — its
           narrated tail stays visible but silent. -->
      <div v-if="live" class="live" data-testid="tile-live" :aria-live="focused ? 'polite' : 'off'">
        <LiveReply :text="live" :tail="TAIL_CHARS" />
      </div>
      <PermissionCard
        v-for="ask in state.asks"
        :key="askKey(ask)"
        :ask="ask"
        :can-answer="canAnswer"
        @answer="(...given) => answer(ask.askId, ...given)"
      />
    </div>
    <form class="composer" @submit.prevent="send">
      <input
        v-model="text"
        type="text"
        :placeholder="session.busy ? t('web.grid.tile_steer_ph') : t('web.grid.tile_prompt_ph')"
        :disabled="session.readOnly !== null"
        :aria-label="t('web.grid.tile_prompt_aria', {name: title})"
        data-testid="tile-input"
      >
    </form>
    <p v-if="session.readOnly" class="save-notice" role="status" data-testid="tile-read-only">{{ session.readOnly }}</p>
    <p v-if="error" class="error" role="alert" data-testid="tile-error">{{ error }}</p>
    <!-- ccweb-parity-004: the same deferred-retry sentence the pane shows; a tile
         sends prompts too, and must not look dead while it waits out the server. -->
    <p v-if="sendNotice" class="save-notice" role="status" data-testid="tile-busy-notice">{{ sendNotice }}</p>
    <p v-if="notice" class="save-notice" role="status" data-testid="tile-save-notice">{{ notice }}</p>
  </article>
</template>

<style scoped>
.tile {
  display: flex;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
  border: 1px solid var(--line);
  border-radius: 8px;
  background: var(--panel);
  overflow: hidden;
}
.tile.focused {
  border-color: var(--accent);
  box-shadow: 0 0 0 1px var(--accent);
}
header {
  display: flex;
  align-items: center;
  gap: 0.4rem;
  padding: 0.35rem 0.6rem;
  border-bottom: 1px solid var(--line);
  min-width: 0;
}
.name {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
  flex: 0 1 auto;
}
.meta {
  flex: 1;
  color: var(--muted);
  font-size: 0.75rem;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.dot {
  flex: none;
  width: 0.55rem;
  height: 0.55rem;
  border-radius: 50%;
  border: 1px solid var(--muted);
  background: var(--muted);
}
.dot.busy {
  background: var(--accent);
  border-color: var(--accent);
}
.dot.waiting_permission {
  background: var(--warn);
  border-color: var(--warn);
}
.badge {
  background: var(--warn);
  color: var(--bg);
  border-radius: 999px;
  padding: 0 0.4rem;
  font-size: 0.75rem;
  font-weight: 700;
}
.link {
  padding: 0 0.25rem;
}
.body {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: 0.4rem 0.6rem;
  font-size: 0.8125rem;
}
.recent {
  list-style: none;
  margin: 0 0 0.3rem;
  padding: 0;
}
.recent li {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--muted);
}
.recent li.user {
  color: var(--text);
}
.recent li.tool {
  font-family: var(--mono);
  font-size: 0.75rem;
}
.live {
  /* Its end is what is new, so a tail taller than this loses its beginning. */
  display: flex;
  flex-direction: column-reverse;
  max-height: 16rem;
  margin: 0 0 0.4rem;
  overflow: hidden;
}
.empty {
  margin: 0;
  color: var(--muted);
}
.composer {
  padding: 0.35rem 0.6rem 0.5rem;
  border-top: 1px solid var(--line);
}
.composer input {
  width: 100%;
  font: inherit;
  font-size: 0.8125rem;
  padding: 0.3rem 0.5rem;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 6px;
}
.error {
  margin: 0;
  padding: 0 0.6rem 0.4rem;
  color: var(--error);
  font-size: 0.8125rem;
}
.save-notice {
  margin: 0;
  padding: 0 0.6rem 0.4rem;
  color: var(--warn);
  font-size: 0.8125rem;
}
.body .error {
  padding: 0 0 0.3rem;
}
</style>
