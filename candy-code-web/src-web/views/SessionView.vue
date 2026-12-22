<script setup lang="ts">
import { askKey } from '../lib/askContent'
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import Composer from '../components/Composer.vue'
import type { McpMention } from '../lib/mentions'
import RunningAgentsLine from '../components/agents/RunningAgentsLine.vue'
import { useAgentsStore } from '../stores/agents/agents'
import { provideClientAction } from '../lib/clientActions'
import { replyToCopy } from '../lib/copyReply'
import { besideError } from '../lib/besideError'
import { unsentText } from '../lib/unsentText'
import { findPlayable, playing } from '../lib/playMedia'
import { usePanelsStore } from '../stores/agents/panels'
import { t } from '../lib/i18n'
import type { PastedDocument, PastedImage } from '../lib/paste'
import LiveReply from '../components/LiveReply.vue'
import PermissionCard from '../components/PermissionCard.vue'
import { answerOptions, type PolicyScope, type Refused, type Reply } from '../lib/askAnswer'
import QueueStrip from '../components/QueueStrip.vue'
import ReasoningFold from '../components/ReasoningFold.vue'
import RewindDialog from '../components/RewindDialog.vue'
import StatusBar from '../components/StatusBar.vue'
import Transcript from '../components/Transcript.vue'
import type { PermissionMode } from '../protocol/generated'
import { useConnectionStore } from '../stores/connection'
import { useLayoutStore } from '../stores/layout'
import type { ToolItem, UserItem } from '../stores/reducer'
import { describe, restoredPrompt, rewound, useSessionStore, type Delivery, type SessionStore } from '../stores/session'
import { useSessionsStore } from '../stores/sessions'

const props = defineProps<{ id: string; runId?: string }>()

const connection = useConnectionStore()
const sessions = useSessionsStore()
const layout = useLayoutStore()
const error = ref<string | null>(null)
// The server's persistence verdict for the last answer attempted here.
const notice = ref<string | null>(null)
const sendNotice = computed(() => besideError(session.value.sendNotice, error.value))
/** The sessions a message sent from here is on its way to. */
const sending = reactive(new Set<string>())

const session = computed<SessionStore>(() => useSessionStore(props.id))
const state = computed(() => session.value.state)
const summary = computed(() => sessions.byId[props.id])
const title = computed(() => summary.value?.name || summary.value?.preview?.slice(0, 80) || props.id)
const canAnswer = computed(() => connection.scopes.includes('approve'))
const liveText = computed(() => state.value.live?.text ?? '')
const liveReasoning = computed(() => state.value.reasoning?.text ?? '')
/**
 * ISS-108: nothing with `aria-live` watches the streaming tail (LiveReply) — a
 * polite region fed every delta spams screen readers. The announcement fires
 * once, when the reply has landed as a completed row.
 */
const finishedReply = computed(() => {
  if (state.value.status !== 'idle' || liveText.value !== '') return ''
  for (let index = state.value.items.length - 1; index >= 0; index = index - 1) {
    const item = state.value.items[index]
    if (item?.kind === 'assistant') return t('web.views.session.reply_complete', { content: item.content })
  }
  return ''
})
const draft = computed({
  get: () => layout.draft(props.id),
  set: (value: string) => layout.setDraft(props.id, value),
})

/**
 * C-MCP-2.c: cache slot for the `@mcp:` popup roster. Declared before the
 * session-id watch because that watch runs immediate and resets it; the
 * launch-frozen rows are fetched once per opened session by
 * `mcpResourceRoster()` below.
 */
let mcpRoster: Promise<McpMention[]> | null = null

watch(() => props.id, (id, previous) => {
  if (previous !== undefined) useSessionStore(previous).release()
  error.value = null
  mcpRoster = null // C-MCP-2.c: the roster is frozen per session root
  layout.lastSessionId = id
  // One that landed while the reader was elsewhere is not theirs to follow now.
  useSessionStore(id).createdSession = null
  useSessionStore(id).retain()
}, { immediate: true })

const router = useRouter()

/** `/s/:id/a/:runId` opens that run's view; the address follows the view from there. */
const panels = usePanelsStore()
watch(() => [props.id, props.runId] as const, ([id, runId], before) => {
  if (runId !== undefined) panels.openAgent(runId, id)
  // Back out of the run, or the session itself picked again.
  else if (before?.[1] !== undefined && before[0] === id) panels.closeAgent()
}, { immediate: true })
watch(() => panels.agentId, (agentId) => {
  if (props.runId === undefined || agentId === props.runId || panels.sessionId !== props.id) return
  void router.replace(agentId === null ? { name: 'session', params: { id: props.id } } : { name: 'run', params: { id: props.id, runId: agentId } })
})

/** `/branch` and `/handoff` go on in the session they created. */
watch(() => session.value.createdSession, (created) => {
  if (created === null) return
  session.value.createdSession = null
  void router.push({ name: 'session', params: { id: created } })
})

onBeforeUnmount(() => session.value.release())

// The first connect (or a sign-in) after this view opened.
watch(() => connection.connected, (connected) => {
  if (connected && session.value.phase === 'idle') void session.value.subscribe()
})

const composer = ref<InstanceType<typeof Composer> | null>(null)

async function send(text: string, delivery: Delivery, images: PastedImage[] = [], documents: PastedDocument[] = []): Promise<void> {
  // The page may show another session by the time the answer comes.
  const id = props.id
  const typed = layout.draft(id)
  sending.add(id)
  error.value = null
  try {
    const result = await session.value.send(text, delivery, images, documents, typed)
    // `/undo` and `/rewind` hand back the prompt they took out, to edit and
    // send again, as in the terminal.
    layout.setDraft(id, unsentText(layout.draft(id), typed, restoredPrompt(result)))
    layout.persistDrafts()
    composer.value?.accepted(id, images, documents)
  } catch (failure) {
    error.value = describe(failure)
  } finally {
    sending.delete(id)
  }
}

/** The composer's @ popup (WEB-5b): `fs.search` over this session's store. */
const searchFiles = (query: string): Promise<string[]> => session.value.searchFiles(query)

/**
 * C-MCP-2.c: the `@mcp:` popup roster. `mcp.resources` reports the
 * launch-frozen rows without starting any server, so the answer is fetched
 * once per opened session and cached here; the popup query filters
 * server/uri/name. A failed or `not-started` answer caches empty rows, and
 * the composer falls back to files.
 */
function mcpResourceRoster(): Promise<McpMention[]> {
  mcpRoster ??= connection
    .request('mcp.resources', { sessionId: props.id })
    .then((answer) =>
      answer.servers.flatMap((entry) =>
        entry.resources.map((resource) => ({
          server: entry.server,
          uri: resource.uri,
          name: resource.name,
        })),
      ),
    )
    .catch(() => [] as McpMention[])
  return mcpRoster
}

/**
 * C-AGT-4.d (client-only): the composer's `@agent:` popup reads the launch
 * roster straight off the agents store — the same `agents.list` catalogue the
 * StatusBar already fetches, never a second request. Names not in the roster
 * are refused by the server's scanner too, so the popup offers only what the
 * run can honour.
 */
const agentsStore = useAgentsStore()
const agentRosterNames = (): string[] => Object.keys(agentsStore.roster)

const searchMcpResources = (query: string): Promise<McpMention[]> => {
  const needle = query.toLowerCase()
  return mcpResourceRoster().then((rows) =>
    rows
      .filter(
        (row) =>
          row.server.toLowerCase().includes(needle) ||
          row.uri.toLowerCase().includes(needle) ||
          row.name.toLowerCase().includes(needle),
      )
      .slice(0, 8),
  )
}

async function stop(mode: 'hard' | 'soft' = 'hard', clearQueue = false): Promise<void> {
  error.value = null
  try {
    await session.value.cancel(mode, clearQueue)
  } catch (failure) {
    error.value = describe(failure)
  }
}

async function answer(askId: string, reply: Reply, cascade: boolean, note: string, failed: Refused, save = false, scope?: PolicyScope, pattern?: string): Promise<void> {
  notice.value = null
  // candy-code-web-033: the refusal line describes the answer attempted here,
  // so it clears on the next attempt — the drawer's semantics, matched for
  // parity. A terminal refusal (already_resolved/ask_not_found) is swallowed
  // into the store's roster drop and unmounts the card: without this clear
  // the stale refusal outlives the card it names, surviving until some
  // later failure overwrites it. A non-terminal refusal re-sets it in the
  // catch below — today's MA-34 re-arm posture, unchanged.
  error.value = null
  try {
    notice.value = await session.value.respond(askId, reply, answerOptions(cascade, note, save, scope, pattern))
  } catch (failure) {
    // ISS-110: the question is still open — hand the card back to the user.
    if (!failed(failure)) error.value = describe(failure)
  }
}

async function dequeue(queueId: string): Promise<void> {
  try {
    await session.value.dequeue(queueId)
  } catch (failure) {
    error.value = describe(failure)
  }
}

/** WEB-1a: manual reconcile of the queue against `session.queue` on the server. */
async function refreshQueue(): Promise<void> {
  try {
    await session.value.refreshQueue()
  } catch (failure) {
    error.value = describe(failure)
  }
}

/**
 * WEB-2: status-bar commands (/compact, /model …) enter through the same slash
 * router the composer uses. What is being typed there is not part of them and
 * stays.
 */
async function runCommand(text: string): Promise<void> {
  error.value = null
  try {
    await session.value.send(text)
  } catch (failure) {
    error.value = describe(failure)
  }
}

async function setMode(mode: PermissionMode): Promise<void> {
  try {
    await session.value.setMode(mode)
  } catch (failure) {
    error.value = describe(failure)
  }
}

async function loadFull(item: ToolItem): Promise<void> {
  try {
    await session.value.loadFullOutput(item)
  } catch (failure) {
    error.value = describe(failure)
  }
}

/**
 * "Rewind to here" opens the dialog on its row, which asks what to restore.
 * "Edit & resend" has one meaning, so it runs `/rewind --to <the row> --chat`
 * behind a plain confirm. Either way the prompt goes back into the composer
 * once the rewind lands, as in the terminal, and is never sent from here;
 * replacing a non-empty draft is named first. While a turn runs the server
 * refuses commands — the client says so on the spot instead of exec'ing into
 * a refused row.
 */
/**
 * Review F2: single-flight guard for the rewind path. Without it, two rapid
 * confirms (double dialog-ok, or a second row's button pressed while the
 * first exec is still in flight) fire TWO `command.exec rewind` calls, and
 * the second runs against a transcript the user has not seen yet. Recoverable
 * via /redo, but silent; a destructive affordance must not interleave.
 */
let rewinding = false

async function editAndResend(item: UserItem): Promise<void> {
  if (rewinding || session.value.readOnly !== null) return
  error.value = null
  if (session.value.busy) {
    error.value = t('web.views.session.rewind_busy')
    return
  }
  const messageId = item.messageId
  if (messageId === undefined || !state.value.items.some((row) => row.kind === 'user' && row.messageId === messageId)) {
    error.value = t('web.views.session.rewind_gone')
    return
  }
  const preview = item.content.replace(/\s+/g, ' ').trim().slice(0, 60)
  const question = t('web.views.session.rewind_confirm', { preview })
    + (draft.value !== '' ? t('web.views.session.rewind_confirm_draft') : '')
  if (typeof window !== 'undefined' && !window.confirm(question)) return
  // Everything from the exec to its full settle (the rows-answer refetch)
  // is the protected window; nothing between confirm() and this assignment
  // yields to the event loop, so no second confirm can slip inside it.
  rewinding = true
  const id = props.id
  try {
    // The row's own text rather than the answer's draft: it is what was
    // clicked, and a checkpoint may have kept another spelling of it.
    if (rewound(await session.value.rewindTo(messageId))) layout.setDraft(id, item.content)
  } catch (failure) {
    error.value = describe(failure)
  } finally {
    rewinding = false
  }
}

/** The open rewind dialog: the prompt it starts on, if a row opened it. */
const rewindDialog = ref<{ messageId?: string } | null>(null)
watch([() => props.id, () => session.value.readOnly], () => { rewindDialog.value = null })

function openRewind(item?: UserItem): void {
  // Its reason already stands above the composer.
  if (session.value.readOnly !== null) return
  error.value = null
  if (session.value.busy) {
    error.value = t('web.views.session.rewind_busy')
    return
  }
  rewindDialog.value = item?.messageId === undefined ? {} : { messageId: item.messageId }
}

async function rename(): Promise<void> {
  const name = window.prompt(t('web.views.session.rename_prompt'), summary.value?.name ?? '')
  if (name === null || name.trim() === '') return
  try {
    await sessions.rename(props.id, name.trim())
  } catch (failure) {
    error.value = describe(failure)
  }
}

const transcript = ref<InstanceType<typeof Transcript> | null>(null)

provideClientAction('rename-session', rename)
provideClientAction('rewind-session', () => openRewind())
provideClientAction('copy-reply', async ({ args }) => {
  const text = replyToCopy(state.value.items, args)
  if (!navigator.clipboard) throw new Error(t('web.actions.no_clipboard'))
  await navigator.clipboard.writeText(text)
  return args === '' ? t('web.actions.copied') : t('web.actions.copied_block', { which: args })
})
provideClientAction('play-media', async ({ args }) => {
  const found = findPlayable(state.value.items, args)
  if (found === null) throw new Error(args === '' ? t('web.actions.play_nothing') : t('web.actions.play_unknown', { name: args }))
  transcript.value?.reveal(found.item.key)
  playing.value = found.media.artifactId
})

/**
 * MA-29: the Transcript scroller drives infinite scroll-up; it asks the store for one
 * older page and reports back the store's own failure string (null = the page landed or
 * there was simply nothing to fetch). The component needs the outcome to re-anchor the
 * view or show the alert, and the store keeps the single source of truth for olderError.
 */
async function fetchOlderTranscript(): Promise<string | null> {
  await session.value.loadOlder()
  return session.value.olderError
}
</script>

<template>
  <section class="session-view" data-testid="session-view" :data-session-id="id" :data-phase="session.phase">
    <header class="head">
      <h1 :title="id">{{ title }}</h1>
      <button type="button" class="link" @click="rename">{{ t('web.views.session.rename') }}</button>
    </header>
    <p v-if="session.error" class="error" role="alert">{{ session.error }}</p>
    <!-- m38: the stale window painted on the pane — the drop the server
         declared, in fixed chrome above the frozen transcript (the audit row
         inside the scroller can be off-screen when the fall-behind happens). -->
    <p v-if="session.staleNotice" class="stale-notice" role="status" aria-live="polite" data-testid="session-stale">{{ session.staleNotice }}</p>
    <Transcript
      ref="transcript"
      :items="state.items"
      :subagents="state.subagents"
      :tick="liveText.length + liveReasoning.length + state.asks.length"
      :session-id="id"
      :can-load-older="state.hasMoreOlder"
      :loading-older="session.loadingOlder"
      :fetch-older="fetchOlderTranscript"
      :subscribing="session.phase === 'subscribing'"
      :failed="session.error !== null"
      :read-only="session.readOnly"
      @load-full="loadFull"
      @rewind="openRewind"
      @edit-resend="editAndResend"
    >
      <template #after>
        <ReasoningFold v-if="liveReasoning" :text="liveReasoning" live />
        <LiveReply v-if="liveText" :text="liveText" :gap="state.live?.gap" />
        <PermissionCard
          v-for="ask in state.asks"
          :key="askKey(ask)"
          :ask="ask"
          :can-answer="canAnswer"
          @answer="(...given) => answer(ask.askId, ...given)"
        />
        <RunningAgentsLine :session-id="id" />
      </template>
    </Transcript>
    <p class="sr-only" role="status" aria-live="polite" data-testid="reply-announcement">{{ finishedReply }}</p>
    <div class="dock">
      <QueueStrip :queue="state.queue" :flash-key="state.lastSteerId" @remove="dequeue" @refresh="refreshQueue" />
      <p v-if="error" class="error" role="alert" data-testid="session-error">{{ error }}</p>
      <!-- ccweb-parity-004: the server's own "re-send later" instruction, honored
           rather than discarded — the wait it names is painted while the deferred
           re-send is pending, and for a call the client may not repeat it stands
           as the instruction to send the prompt again by hand. -->
      <p v-if="sendNotice" class="save-notice" role="status" data-testid="session-busy-notice">{{ sendNotice }}</p>
      <p v-if="notice" class="save-notice" role="status" data-testid="session-save-notice">{{ notice }}</p>
      <p v-if="session.readOnly" class="save-notice" role="status" data-testid="session-read-only">{{ session.readOnly }}</p>
      <Composer
        ref="composer"
        v-model="draft"
        :session-id="id"
        :busy="session.busy"
        :stopping="state.stopping"
        :queued="state.queue.length"
        :disabled="session.readOnly !== null"
        :waiting="sending.has(id) || !connection.connected"
        :commands="session.commands"
        :default-delivery="connection.defaultDelivery"
        :search-files="searchFiles"
        :search-mcp-resources="searchMcpResources"
        :agent-roster="agentRosterNames"
        @send="send"
        @stop="stop"
        @rewind="openRewind()"
      />
      <StatusBar :state="state" :summary="summary" :context-pct="session.contextPct" :connection="connection.statusLabel" :mode-notice="session.modeNotice" @set-mode="setMode" @run-command="runCommand" />
    </div>
    <RewindDialog
      v-if="rewindDialog"
      :session-id="id"
      :message-id="rewindDialog.messageId"
      :replaces-draft="draft !== ''"
      @close="rewindDialog = null"
    />
  </section>
</template>

<style scoped>
.session-view {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
}
.head {
  display: flex;
  align-items: baseline;
  gap: 0.75rem;
  padding: 0.5rem 1rem;
  border-bottom: 1px solid var(--line);
  min-width: 0;
}
h1 {
  margin: 0;
  font-size: 1rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.dock {
  padding: 0.5rem 1rem 0.25rem;
  border-top: 1px solid var(--line);
  background: var(--bg);
}
.error {
  margin: 0 0 0.4rem;
  color: var(--error);
  font-size: 0.875rem;
  padding: 0 1rem;
}
.save-notice {
  margin: 0 0 0.4rem;
  color: var(--warn);
  font-size: 0.875rem;
  padding: 0 1rem;
}
/* m38: the stale-window notice rides the same warn chrome as the save
   notice — it sits outside the scroller so a frozen transcript is never
   mistaken for a live one. */
.stale-notice {
  margin: 0 0 0.4rem;
  color: var(--warn);
  font-size: 0.875rem;
  padding: 0 1rem;
}
.dock .error {
  padding: 0;
}
/* CW-UX-08: on short viewports the chrome stack (queue strip, error line, composer,
   status bar) is the loudest consumer — compact its paddings, cap the dock at a
   scrollable fraction of the viewport, and floor the transcript's flex area so the
   conversation keeps visible rows. happy-dom measures nothing, so the geometry is
   pinned by source scan in sessionViewShortViewport.spec.ts. The overlay files of
   this register row were capped by lane G5-UXB. */
@media (max-height: 600px) {
  .head {
    padding: 0.25rem 1rem;
  }
  .dock {
    padding: 0.25rem 0.75rem 0.15rem;
    max-height: 55vh;
    overflow-y: auto;
  }
  .scroller {
    min-height: 6rem;
  }
}
</style>
