<script setup lang="ts">
import { computed, onScopeDispose, ref, watch } from 'vue'
import { ago, cacheShare, money, spendLabel, tokens } from '../lib/format'
import { provideClientAction } from '../lib/clientActions'
import { t } from '../lib/i18n'
import { PERMISSION_MODES } from '../lib/permissionModes'
import type { MethodResult, PermissionMode, SessionSummary } from '../protocol/generated'
import { useConnectionStore } from '../stores/connection'
import { useContextSourcesStore } from '../stores/contextSources'
import { usePanelsStore } from '../stores/agents/panels'
import { useAgentsStore } from '../stores/agents/agents'
import type { SessionState } from '../stores/reducer'
import ModelPicker from './ModelPicker.vue'
import WorkflowChip from './agents/WorkflowChip.vue'

const props = defineProps<{
  state: SessionState
  summary?: SessionSummary
  contextPct: number | null
  connection: string
  /**
   * ccweb-parity-014: the session store's copy for a standing
   * `permission_mode_refused` refusal (null = none). The pane owns the
   * session store; the chrome renders what it hands down.
   */
  modeNotice?: string | null
}>()
const emit = defineEmits<{ setMode: [mode: PermissionMode]; runCommand: [text: string] }>()

const socket = useConnectionStore()

/**
 * m23: session.setMode is write-scoped server-side (Dispatcher::requireScope).
 * The switcher disappears only when the server has explicitly announced a
 * principal without the write scope (a viewer grant); before the hello
 * handshake nothing is known yet, so the chrome keeps its prior shape.
 */
const canSetMode = computed(() => !socket.hello || socket.scopes.includes('write'))
// C-SEC-4: the trust prompts can arrive before any panel measured; the shelf
// in the context store keeps them, and the badge sends the user to the panel
// that answers them. C-SEC-5.b: the shelf is a list — the badge COUNTS the
// rows still awaiting their answer (one per pending grant door).
const context = useContextSourcesStore()
const panels = usePanelsStore()
const trustAwaiting = computed(() => context.pendingTrusts.filter((row) => row.status === 'asked').length)
/**
 * The levels `/effort` takes, from the server's inventory. An answer that fails
 * leaves the level a plain read-out: what is set is the session summary's to say.
 */
const effortLevels = ref<string[]>([])

// A page opened on a session draws this before the server has answered its
// first handshake, so the question waits for the connection.
watch(() => socket.connected, async (connected) => {
  if (!connected) return
  try {
    const info = await socket.request('server.info', {})
    effortLevels.value = (info as MethodResult<'server.info'>).effortLevels ?? []
  } catch {
    effortLevels.value = []
  }
}, { immediate: true })

/** The dials change the session, so a principal without the write scope reads them. */
const canDial = computed(() => canSetMode.value && props.state.readOnly === null)
const picking = ref(false)

/** `/model <provider>` alone takes the provider's own default model. */
function pickModel(row: { provider: string; model: string; current: boolean }): void {
  picking.value = false
  if (!row.current) emit('runCommand', `/model ${row.provider} ${row.model}`.trimEnd())
}

/**
 * C-WEB-1.b: a pick is a REQUEST the session has not granted yet — while it is
 * pending, or if it is refused, the summary keeps naming the old value. The
 * bound :value did not change, so Vue never repaints the element: pull the DOM
 * back to the summary's entry; the select repaints when the summary moves.
 */
function pickEffort(event: Event): void {
  const select = event.target as HTMLSelectElement
  const current = props.summary?.effort ?? ''
  if (select.value !== current) emit('runCommand', `/effort ${select.value}`)
  select.value = current
}

/**
 * C-AGT-4.c: the session's primary agent. The choice
 * is summary state (`agent`, announced by the switch itself), the offer is
 * the server's own roster filtered by declaring mode — exactly what the TUI's
 * `/agent` cycle presents — and the pick sends `/agent use <name>` through
 * the command lane, never a second source of truth. No roster and no choice:
 * the control is hidden, the default agent the session already runs staying
 * nameless; unlike the model, it has no pair to label.
 */
const agents = useAgentsStore()
watch(() => props.state.sessionId, (id) => void agents.refreshCatalogue(id), { immediate: true })
const currentAgent = computed(() => props.summary?.agent ?? '')
const selectableAgents = computed(() => {
  const names = [...agents.primaryRoster]
  if (currentAgent.value !== '' && !names.includes(currentAgent.value)) names.push(currentAgent.value)
  return names.sort()
})
const agentLabel = computed(() =>
  currentAgent.value === '' ? t('web.chrome.status.agent_default') : t('web.chrome.status.agent_title', { agent: currentAgent.value }),
)
function pickAgent(event: Event): void {
  const select = event.target as HTMLSelectElement
  const value = select.value
  if (value !== '' && value !== currentAgent.value) emit('runCommand', `/agent use ${value}`)
  // The C-WEB-1.b pending-pick law: the element repaints only when the
  // summary actually moves.
  select.value = currentAgent.value
}

/**
 * ccweb-parity-014: the mode select's own pending-pick leg. A
 * `permission_mode_refused` refusal (the server was not launched with
 * --allow-bypass) leaves `state.permissionMode` on the previous mode, and a
 * bound :value that never moved means Vue repaints nothing — the element
 * would advertise the mode the server refused. Pull the DOM back to the
 * state's mode; the select repaints when the state moves (the acceptance,
 * or another client's `session.updated`).
 */
function pickMode(event: Event): void {
  const select = event.target as HTMLSelectElement
  emit('setMode', select.value as PermissionMode)
  select.value = props.state.permissionMode ?? 'default'
}

/** Bare `/model` and `/permissions` mean the controls here: open the one meant. */
const modeSelect = ref<HTMLSelectElement | null>(null)

/** Why the controls that change the session are not offered, for one who asked for them by name. */
function refuseReader(): void {
  if (!canSetMode.value) throw new Error(t('web.actions.needs_write'))
  if (props.state.readOnly !== null) throw new Error(t('web.views.session.read_only'))
}

function openSelect(select: HTMLSelectElement | null): void {
  refuseReader()
  if (select === null || select.disabled) throw new Error(t('web.actions.not_here'))
  select.focus()
  try {
    select.showPicker?.()
  } catch {
    // Not from a click or a key: the list opens on the next one, and has the focus for it.
  }
}
provideClientAction('pick-model', () => {
  refuseReader()
  picking.value = true
})
provideClientAction('pick-mode', () => openSelect(modeSelect.value))

/**
 * C-WEB-4.d (GAP-UI-31): the elapsed read-out for a running turn. The
 * reducer stamps `turnStartedAt` from the `turn.started` envelope or the
 * snapshot; this ref advances on a 1 s interval that exists ONLY while there
 * is something to count — busy and a start known. A server that does not say
 * when the turn started leaves the read-out hidden rather than guessing. The
 * interval is cleared on idle and on unmount.
 */
const tickNow = ref(0)
let tickTimer: ReturnType<typeof setInterval> | null = null
function stopTick(): void {
  if (tickTimer === null) return
  clearInterval(tickTimer)
  tickTimer = null
}
watch(
  () => props.state.status === 'busy' && props.state.turnStartedAt !== null,
  (counting) => {
    stopTick()
    if (!counting) return
    tickNow.value = Date.now()
    tickTimer = setInterval(() => {
      tickNow.value = Date.now()
    }, 1000)
  },
  { immediate: true },
)
onScopeDispose(stopTick)

const elapsedLabel = computed(() => {
  const start = props.state.turnStartedAt
  if (props.state.status !== 'busy' || start === null) return null
  // Server clock ahead of ours (skew): clamp at 0:00 until real time catches up; behind reads inflated by the skew.
  const seconds = Math.max(0, Math.floor((tickNow.value - start) / 1000))
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`
})

/** What a turn asked to stop at the end of its step says, as in the TUI. */
const stoppingText = computed(() => {
  if (!props.state.stopping) return null
  // A workflow run has no turn; the step is still that of the turn before it.
  return props.state.turnId !== null && props.state.step > 0 ? t('web.chrome.status.stopping_after_step', { step: props.state.step }) : t('web.chrome.status.stopping')
})

const statusText = computed(() => {
  switch (props.state.status) {
    case 'busy': {
      const bits = [stoppingText.value ?? t('web.chrome.status.working')]
      const elapsed = elapsedLabel.value
      if (elapsed !== null) bits.push(elapsed)
      if (stoppingText.value !== null) return bits.join(' · ')
      if (props.state.maxSteps > 0) bits.push(t('web.chrome.status.step', { step: props.state.step, max: props.state.maxSteps }))
      return bits.join(' · ')
    }
    case 'waiting_permission':
      return [t('web.chrome.status.waiting'), stoppingText.value].filter(Boolean).join(' · ')
    default:
      return t('web.chrome.status.idle')
  }
})

/**
 * STEP-31: the turn-state surface announces — as its own sr-only sibling,
 * never by making the visible span live. The busy leg of `statusText`
 * re-renders every second (the elapsed timer), so feeding that element to
 * a screen reader would be a firehose, and the turn-finished beat is
 * already politely announced elsewhere (SessionView's reply-announcement)
 * — the deliberate non-live transcript + polite-elsewhere architecture.
 * This region carries ONLY the curated transitions as plain label text: a
 * turn starting, and the action-required waiting-for-permission. The live
 * attribute on the element below is static markup, never flipped at
 * content time (the 045 re-qualification defect must not be re-imported).
 */
const announcedState = computed(() => {
  switch (props.state.status) {
    case 'busy':
      return stoppingText.value ?? t('web.chrome.status.working')
    case 'waiting_permission':
      return t('web.chrome.status.waiting')
    default:
      return ''
  }
})
const spent = computed(() => props.state.spentUsd + (props.state.turnId !== null ? props.state.turnUsage?.costUsd ?? 0 : 0))
const model = computed(() => {
  const provider = props.summary?.provider || ''
  const name = props.summary?.model || ''
  return [provider, name].filter((part) => part !== '').join(' · ') || t('web.chrome.status.model_default')
})

/** The running turn's cache share, else the newest one a reply reported, with its age. */
const cacheText = computed<string | null>(() => {
  const live = cacheShare(props.state.turnUsage)
  if (live !== null) return t('web.chrome.status.cache', { n: live })
  const cache = props.state.cache
  if (cache === null) return null
  const age = Number.isFinite(cache.at) ? ago(new Date(cache.at).toISOString(), minuteNow.value) : ''
  return age === '' ? t('web.chrome.status.cache', { n: cache.share }) : t('web.chrome.status.cache_age', { n: cache.share, age })
})
/** An age is told in minutes, so once a minute is often enough to look at the clock. */
const minuteNow = ref(Date.now())
const minuteTimer = setInterval(() => {
  minuteNow.value = Date.now()
}, 60_000)
onScopeDispose(() => clearInterval(minuteTimer))

const spendText = computed(() => {
  const spentText = spendLabel(spent.value, props.state.unpriced)
  const cap = props.state.spendCapUsd
  return cap === null ? spentText : t('web.chrome.status.spend_of', { spent: spentText, cap: money(cap) })
})

/**
 * CW-SEC-03 (handoff per rv1103/g4d): the PR url is server-shaped data
 * landing on a live `href`. Only an absolute http(s) target renders as a
 * link — anything else (javascript:, data:, ftp:, a bare relative string)
 * keeps the identical chip as plain text, so no click can hand a
 * script-bearing scheme to the browser.
 */
const prLinkable = computed(() => /^https?:\/\//i.test(props.summary?.pr?.url ?? ''))
</script>

<template>
  <footer class="status" data-testid="status-bar" :data-status="state.status">
    <span class="item state" :class="state.status">{{ statusText }}</span>
    <WorkflowChip :state="state" />
    <button v-if="trustAwaiting" type="button" class="item action" data-testid="trust-badge" :title="trustAwaiting === 1 ? t('web.chrome.status.trust_title') : t('web.chrome.status.trust_title_count', { n: trustAwaiting })" @click="panels.show('context')">{{ trustAwaiting === 1 ? t('web.chrome.status.trust') : t('web.chrome.status.trust_count', { n: trustAwaiting }) }}</button>
    <button type="button" class="item action numbers" data-testid="context-meter" :title="t('web.chrome.status.context_title')" @click="panels.show('context')">
      {{ t('web.chrome.status.tokens', { tok: tokens(state.contextTokens) }) }}<template v-if="contextPct !== null"> · {{ contextPct }}%</template>
      <span v-if="contextPct !== null" class="meter" aria-hidden="true"><span :style="{ width: `${contextPct}%` }" /></span>
      <span v-if="contextPct !== null && state.contextWindowAssumed" data-testid="window-assumed" :title="t('web.chrome.status.window_assumed_title')">{{ t('web.chrome.status.window_assumed') }}</span>
      <span v-if="cacheText !== null" class="cache" data-testid="status-cache">{{ cacheText }}</span>
    </button>
    <span class="item numbers" :title="state.unpriced ? t('web.chrome.status.spend_unpriced') : t('web.chrome.status.spend')" :data-unpriced="state.unpriced ? 'true' : 'false'" data-testid="spend">{{ spendText }}</span>
    <button v-if="canDial" type="button" class="item action model" data-testid="model-button" aria-haspopup="dialog" :title="t('web.models.title')" @click="picking = true">
      <span class="sr-only">{{ t('web.chrome.status.model') }}</span>{{ model }}
    </button>
    <span v-else class="item model" :title="model">{{ model }}</span>
    <ModelPicker v-if="picking" :session-id="state.sessionId" @pick="pickModel" @close="picking = false" />
    <template v-if="summary?.effort">
      <label v-if="canDial && effortLevels.length > 0" class="item">
        <span class="sr-only">{{ t('web.chrome.status.effort_aria') }}</span>
        <select :value="summary.effort" data-testid="effort-select" @change="pickEffort">
          <option v-if="!effortLevels.includes(summary.effort)" :value="summary.effort">{{ t('web.chrome.status.effort', { level: summary.effort }) }}</option>
          <option v-for="level in effortLevels" :key="level" :value="level">{{ t('web.chrome.status.effort', { level }) }}</option>
        </select>
      </label>
      <span v-else class="item" data-testid="effort-state">{{ t('web.chrome.status.effort', { level: summary.effort }) }}</span>
    </template>
    <button
      v-if="canDial && typeof summary?.fast === 'boolean'"
      type="button"
      class="item action"
      data-testid="fast-button"
      :aria-pressed="summary.fast"
      :title="t('web.chrome.status.fast_title')"
      @click="emit('runCommand', summary.fast ? '/fast off' : '/fast on')"
    >{{ t('web.chrome.status.fast') }}</button>
    <span v-else-if="summary?.fast" class="item" data-testid="fast-state">{{ t('web.chrome.status.fast') }}</span>
    <label v-if="selectableAgents.length > 0" class="item" :title="agentLabel">
      <span class="sr-only">{{ t('web.chrome.status.agent') }}</span>
      <select :value="currentAgent" data-testid="agent-select" :disabled="state.readOnly !== null" @change="pickAgent">
        <option v-if="currentAgent === ''" value="">{{ t('web.chrome.status.agent_default') }}</option>
        <option v-for="name in selectableAgents" :key="name" :value="name">{{ name }}</option>
      </select>
    </label>
    <!-- C-WEB-4.f (GAP-GIT-01): the branch the session was OPENED on — the
         summary field is read off the row, never off a live `git`, so the
         tooltip says what it is: a start-state fact an agent's `git checkout`
         cannot silently outdate. Chip only when the server named one. -->
    <span v-if="summary?.branch" class="item branch" data-testid="branch-chip" :title="t('web.chrome.status.branch_title', { branch: summary.branch })">⎇ {{ summary.branch }}</span>
    <!-- C-AGT-6.e (R13): the open PR for that branch with a CI dot, served
         from the server's cached `gh pr view` refresh path — the chip never
         fetches and appears only once the cache holds an answer.
         CW-SEC-03 (handoff per rv1103/g4d): the anchor half requires an
         absolute http(s) url; a non-web scheme renders the same chip as
         plain text so no href ever carries javascript:, data:, or kin. -->
    <a
      v-if="summary?.pr && prLinkable"
      class="item pr"
      data-testid="pr-chip"
      :href="summary.pr.url"
      target="_blank"
      rel="noopener noreferrer"
      :title="t('web.chrome.status.pr_title', { number: summary.pr.number, state: summary.pr.state, checks: summary.pr.checks })"
    >#{{ summary.pr.number }}<span class="pr-dot" :class="`is-${summary.pr.checks}`" data-testid="pr-dot" aria-hidden="true" /><span class="sr-only">{{ summary.pr.state }} · {{ summary.pr.checks }}</span></a>
    <span
      v-else-if="summary?.pr"
      class="item pr"
      data-testid="pr-chip"
      :title="t('web.chrome.status.pr_title', { number: summary.pr.number, state: summary.pr.state, checks: summary.pr.checks })"
    >#{{ summary.pr.number }}<span class="pr-dot" :class="`is-${summary.pr.checks}`" data-testid="pr-dot" aria-hidden="true" /><span class="sr-only">{{ summary.pr.state }} · {{ summary.pr.checks }}</span></span>
    <button
      type="button"
      class="item action"
      data-testid="compact-button"
      :title="t('web.chrome.status.compact_title')"
      :disabled="state.readOnly !== null"
      @click="emit('runCommand', '/compact')"
    >{{ t('web.chrome.status.compact') }}</button>
    <label v-if="canSetMode" class="item">
      <span class="sr-only">{{ t('web.chrome.status.mode_aria') }}</span>
      <select ref="modeSelect" :value="state.permissionMode ?? 'default'" data-testid="mode-select" :disabled="state.readOnly !== null" @change="pickMode">
        <option v-for="mode in PERMISSION_MODES" :key="mode" :value="mode">{{ t('web.chrome.status.mode', { mode }) }}</option>
      </select>
    </label>
    <!-- m23: without the write scope the server honestly refuses the change, so the
         switcher is not offered — a plain read-out of the current mode stands in,
         mirroring the model/provider chrome above. -->
    <span v-else class="item mode" data-testid="mode-state">{{
      t('web.chrome.status.mode', { mode: state.permissionMode ?? 'default' })
    }}</span>
    <!-- ccweb-parity-014: the refusal's copy, a sibling of the select — the
         notice is chrome text (t()-rendered from the host catalogue) and it
         names the launch-time gate, so it belongs beside the control it
         explains, not in the transcript. It rides AFTER the v-else read-out
         on purpose: a v-if between the label and the span would hijack the
         span's v-else pairing. -->
    <span v-if="modeNotice" class="item mode-refused" role="alert" data-testid="mode-refused-notice">{{ modeNotice }}</span>
    <span class="item conn">{{ connection }}</span>
    <!-- STEP-31: the announcement is a sibling of the state span, never the
         visible span itself — the busy leg of statusText re-renders every
         second, and the live attribute on this element is static markup,
         never flipped at content time (the 045 re-qualification defect
         must not be re-imported). -->
    <p class="sr-only" role="status" aria-live="polite" data-testid="state-announcement">{{ announcedState }}</p>
  </footer>
</template>

<style scoped>
.status {
  display: flex;
  flex-wrap: wrap;
  gap: 0.25rem 1rem;
  align-items: center;
  font-size: 0.8125rem;
  color: var(--muted);
  padding: 0.35rem 0;
}
.item {
  display: inline-flex;
  align-items: center;
  gap: 0.35rem;
  white-space: nowrap;
}
.state.busy {
  color: var(--accent);
}
.state.waiting_permission {
  color: var(--warn);
}
.model {
  display: inline-block;
  max-width: 16rem;
  overflow: hidden;
  text-overflow: ellipsis;
}
a.item.pr {
  color: inherit;
  text-decoration: none;
}
a.item.pr:hover {
  text-decoration: underline;
}
.pr-dot {
  display: inline-block;
  width: 0.5em;
  height: 0.5em;
  border-radius: 50%;
}
.pr-dot.is-pass {
  background: var(--ok);
}
.pr-dot.is-fail {
  background: var(--error);
}
.pr-dot.is-pending {
  background: var(--warn);
}
.meter {
  display: inline-block;
  width: 4rem;
  height: 0.4rem;
  border: 1px solid var(--line);
  border-radius: 2px;
  overflow: hidden;
}
.meter span {
  display: block;
  height: 100%;
  background: var(--accent);
}
select {
  font: inherit;
  color: inherit;
  background: transparent;
  border: 1px solid var(--line);
  border-radius: 4px;
  padding: 0.1rem 0.25rem;
  min-height: 1.5rem; /* UX-15: keep the hit target at the 24px floor */
}
button.action {
  font: inherit;
  color: inherit;
  background: transparent;
  border: 1px solid var(--line);
  border-radius: 4px;
  padding: 0.1rem 0.4rem;
  cursor: pointer;
}
button.action[aria-pressed='true'] {
  color: var(--accent);
  border-color: var(--accent);
}
button.action:disabled {
  color: var(--muted);
  cursor: default;
  opacity: 0.55;
}
.conn {
  margin-left: auto;
}
.numbers {
  font-variant-numeric: tabular-nums;
}
</style>
