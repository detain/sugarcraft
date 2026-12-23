<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { getActivePinia } from 'pinia'
import { askArguments, hasSpelled } from '../lib/askContent'
import type { PolicyScope, Refused, Reply } from '../lib/askAnswer'
import { t } from '../lib/i18n'
import { askDiffPreview, diffCounts } from '../lib/lineDiff'
import { useSteadyTarget } from '../lib/steadyTarget'
import { sizeOf } from '../lib/textCut'
import { visibleLine, visibleText } from '../lib/visibleText'
import { useConnectionStore } from '../stores/connection'
import DiffView from './DiffView.vue'
import ExactText from './ExactText.vue'
import MessageMarkdown from './MessageMarkdown.vue'
import { useDraft, useDraftsStore } from '../stores/drafts'
import type { PendingAsk } from '../protocol/generated'
import { ProtocolError } from '../protocol/jsonrpc'

const props = defineProps<{ ask: PendingAsk; canAnswer: boolean }>()
// `save` is the "Always (save)" verdict: it answers `always` and asks the
// server to persist the grant (`remember: "user"`, the terminal's `p`).
// `pattern` is a narrower scope written in place of the offered one.
const emit = defineEmits<{ answer: [reply: Reply, cascade: boolean, note: string, failed: Refused, save: boolean, scope?: PolicyScope, pattern?: string] }>()

/** The verdicts' row: whatever is put above it, or grows there, moves it. */
const actions = ref<HTMLElement | null>(null)
const { steady, admits, sample } = useSteadyTarget(actions)
/** Said when a click was not taken, so that it does not look like a dead button. */
const missed = ref(false)

const busy = ref(false)
/**
 * MA-34: an answer whose RPC never comes back (succeeded while the ask lingered
 * server-side, or a consumer that forgot to call `failed`) used to leave a
 * permanently greyed card — the review's "trains users to click Reject twice".
 * The card therefore keeps its own leash: if it is still busy after this window,
 * it re-arms itself so the reader can try again. Long enough that a healthy
 * round-trip never trips it, short enough that a dead one is not an ordeal.
 */
const BUSY_REARM_MS = 10_000
let busyTimer: ReturnType<typeof setTimeout> | null = null

function clearBusyTimer(): void {
  if (busyTimer !== null) {
    clearTimeout(busyTimer)
    busyTimer = null
  }
}

onBeforeUnmount(() => {
  clearBusyTimer()
  arm(null)
})
/**
 * The note the agent reads: feedback on a rejection, or — on a question the
 * agent put itself (`AskUser`, `PlanExit`: source `tool:<name>`) — the answer
 * in the user's own words, which goes with Allow once as well (roadmap 5.7-2).
 */
const note = useDraft(() => `ask:${props.ask.askId}`)
const question = computed(() => (props.ask.source ?? '').startsWith('tool:'))
/** Who is not shown what is asked does not answer it, whatever else the sign-in may do. */
const locked = computed(() => busy.value || !props.canAnswer || props.ask.withheld === true)
const offers = computed(() => new Set(props.ask.options))
const argsJson = computed(() => JSON.stringify(props.ask.arguments, null, 2))
const spelled = computed(() => hasSpelled(props.ask))

/** A background run's question names its asking. It has no turn here to stop, and waits by a time of its own. */
const relayed = computed(() => props.ask.askToken !== undefined)
/** Only that run remembers an `always`: the conversation that started it is not open, or it works in another directory. */
const runOnly = computed(() => props.ask.runOnly === true)
/** The files and directories a protect-files question is about, when an `always` is given for them. */
const policy = computed(() => (offers.value.has('always') ? props.ask.policyScope : undefined))
const offersAlways = computed(() => offers.value.has('always') && policy.value === undefined)
/** What an `always` covers, in the server's words: a pattern, this exact call, or every call of the tool. */
const alwaysLabel = computed(() => {
  const detail = props.ask.alwaysScope?.pattern ?? ''
  if (runOnly.value) return detail !== '' ? t('web.approvals.always_detail_run', { detail: visibleLine(detail) }) : t('web.approvals.always_run')
  return detail !== '' ? t('web.approvals.always_detail', { detail: visibleLine(detail) }) : t('web.approvals.always_session')
})
/** What would be saved; '' when no rule says it, and then saving is not offered. */
const saves = computed(() => props.ask.alwaysScope?.saves ?? '')

/** The most a written scope may hold (the server's PermissionMethods::PATTERN_BYTES). */
const SCOPE_LIMIT = 2048
/**
 * What an editor for a narrower `always` starts from. '' when the server does
 * not name it: it would then not read what was written and grant all of it.
 */
const editable = computed(() => (!offersAlways.value ? '' : (props.ask.alwaysScope?.edit ?? '')))
const narrowed = useDraft(() => `ask-scope:${props.ask.askId}`, () => editable.value)
const editing = ref(editable.value !== '' && narrowed.value !== editable.value)
/** Why the server did not take the written scope. */
const scopeRefused = ref('')
const scopeField = ref<HTMLInputElement | null>(null)
const scopeButton = ref<HTMLButtonElement | null>(null)

function editScope(): void {
  if (locked.value || editable.value === '') return
  editing.value = true
  void nextTick(() => scopeField.value?.focus())
}

function leaveScope(): void {
  editing.value = false
  scopeRefused.value = ''
  arm(null)
  if (getActivePinia() === undefined) narrowed.value = editable.value
  else useDraftsStore().drop(`ask-scope:${props.ask.askId}`)
  scopeButton.value?.focus()
}

/** Until when an answer counts: the question's own end, or the server's shorter wait. */
const expires = computed(() => {
  const { askedAt, expiresAt } = props.ask
  if (expiresAt === undefined) return ''
  const wait = relayed.value || askedAt === undefined || getActivePinia() == null ? 0 : (useConnectionStore().hello?.limits.askTimeoutSeconds ?? 0)
  const until = new Date(1000 * (wait > 0 && askedAt !== undefined ? Math.min(expiresAt, askedAt + wait) : expiresAt))
  const day = until.toDateString() === new Date().toDateString() ? {} : { month: 'short', day: 'numeric' } as const
  return t('web.approvals.expires', { time: until.toLocaleString([], { ...day, hour: '2-digit', minute: '2-digit' }) })
})

/**
 * WEB-5a-ii: when the ask echoes an Edit/Write tool input, show the change as a
 * unified diff. Fail-soft by construction: anything unrecognisable yields null.
 * C-SEC-2: the raw arguments never hide behind that verdict — the arguments
 * `<details>` renders beside the preview always, so every byte the tool will
 * execute stays inspectable; the card is the security gate.
 * C-SEC-2.b: the server's own diff wins whenever it is there — it was computed
 * against the real file, so its `@@` headers and line counts are the change as
 * it will land, where the client mint below can only speak of the snippet it
 * was given. An absent, empty, or whitespace-only value falls back: the card
 * must always show SOMETHING inspectable for an edit-shaped call.
 */
const preview = computed(() => {
  const server = props.ask.diff
  if (typeof server === 'string' && server.trim() !== '') {
    const path = props.ask.arguments['file_path']
    return { label: t('web.approvals.server_diff', { path: typeof path === 'string' ? path : props.ask.tool }), text: server, ...diffCounts(server) }
  }
  return askDiffPreview(props.ask.tool, props.ask.arguments)
})
/** The server names a change too large to send instead of showing it, and then its text is listed below. */
const showsChange = computed(() => preview.value !== null && /^@@ /m.test(preview.value.text))
/** A change of a few lines is what the question is about, so it is open from the start. */
const SHORT_DIFF_LINES = 40
const opensDiff = computed(() => (preview.value?.text.split('\n').length ?? 0) <= SHORT_DIFF_LINES)

/**
 * `AskUser`'s real choices, typed on the ask by the server, which sends as
 * many as have a button; answering is `once` with the exact option string as
 * the note, which the server matches verbatim. No `choices` means no buttons,
 * and the free-text note stays the "something else" answer path.
 */
const choices = computed<string[]>(() => (Array.isArray(props.ask.choices) ? props.ask.choices.filter((option) => typeof option === 'string' && option.trim() !== '') : []))
const moreChoices = computed(() => {
  const all = props.ask.arguments['options']
  return choices.value.length > 0 && Array.isArray(all) ? Math.max(0, all.length - choices.value.length) : 0
})
const ownWords = computed(() => note.value.trim() !== '')

/**
 * WEB-5a-iv: a `PlanExit` ask carries the plan document in `arguments.plan`.
 * Render it through the transcript's markdown surface; approval rides the
 * existing `once` verdict (server: reply once → "Plan approved:").
 */
const planText = computed(() => {
  const plan = props.ask.arguments['plan']
  return props.ask.tool === 'PlanExit' && props.ask.source === 'tool:PlanExit' && typeof plan === 'string' ? plan : ''
})
/** Markdown is drawn without link targets, code languages or a table's spare cells: the source has them. */
const planAsWritten = ref(false)
const planSummary = computed(() => {
  const summary = props.ask.arguments['summary']
  return planText.value !== '' && typeof summary === 'string' ? summary : ''
})

/** What is drawn elsewhere on the card is named here with its size, not repeated. */
const listed = computed(() =>
  askArguments(props.ask.arguments)
    .filter(({ name }) => !(name === 'options' && choices.value.length > 0) && !(planText.value !== '' && (name === 'plan' || name === 'summary')))
    .map((argument, index) => ({
      ...argument,
      lead: index === 0 && ['command', 'question'].includes(argument.name),
      inChange: showsChange.value && ['old_string', 'new_string', 'edits', 'content'].includes(argument.name),
      label: argument.name === 'description' && !question.value ? t('web.approvals.agent_note') : '',
    })),
)

/**
 * What the reader has pressed once. "Always (save)" writes a grant into the
 * user's config and "Always this directory" covers files nobody has named, so
 * the first press of either only says what it would do; the second answers, and
 * any other verdict takes the first back.
 */
type Twice = 'save' | 'dir' | 'scope'
const armed = ref<Twice | null>(null)
/** How long a first press waits for its second; later it is forgotten, and so is what it said. */
const ARMED_MS = 6_000
let armedTimer: ReturnType<typeof setTimeout> | null = null

function arm(what: Twice | null): void {
  if (armedTimer !== null) clearTimeout(armedTimer)
  armedTimer = what === null ? null : setTimeout(() => arm(null), ARMED_MS)
  armed.value = what
}
// What was said about the text before is not true of the next one.
watch(narrowed, () => {
  scopeRefused.value = ''
  if (armed.value === 'scope') arm(null)
})

function answer(reply: Reply, extra: { cascade?: boolean; note?: string; save?: boolean; scope?: PolicyScope; pattern?: string } = {}): void {
  if (locked.value) return
  arm(null)
  scopeRefused.value = ''
  missed.value = false
  busy.value = true
  const text = extra.note ?? note.value.trim()
  // The card disables itself on the assumption the answer lands and the ask
  // disappears. It may not (ISS-110): a transport failure or a non-terminal
  // refusal leaves the same question open, and a permanently greyed card is
  // a dead end. The `failed` callback lets the caller re-arm the buttons.
  const failed: Refused = (failure) => {
    clearBusyTimer()
    busy.value = false
    if (extra.pattern === undefined || !(failure instanceof ProtocolError) || failure.kind !== 'scope_refused') return false
    scopeRefused.value = failure.message
    void nextTick(() => scopeField.value?.focus())
    return true
  }
  // The card's own leash (MA-34): whoever takes `failed` may never call it —
  // the RPC resolved while the ask lingered server-side. Re-arm after a beat.
  clearBusyTimer()
  busyTimer = setTimeout(() => {
    busyTimer = null
    failed()
  }, BUSY_REARM_MS)
  const sent = reply === 'reject' || (reply === 'once' && question.value) ? text : ''
  if (extra.pattern !== undefined) emit('answer', 'always', false, '', failed, extra.save ?? false, undefined, extra.pattern)
  else if (extra.scope === undefined) emit('answer', reply, extra.cascade ?? false, sent, failed, extra.save ?? false)
  else emit('answer', reply, false, sent, failed, false, extra.scope)
}

/** First press of a wide grant: say what it covers. Second: answer. */
function press(what: Twice): void {
  if (locked.value) return
  if (armed.value !== what) arm(what)
  else if (what === 'save') answer('always', { save: true })
  else if (what === 'scope') allowNarrowed(true)
  else answer('always', { scope: 'dir' })
}

/** An `always` for what was written. Nothing written is no scope: the server would take it for the whole offer. */
function allowNarrowed(save = false): void {
  const pattern = narrowed.value.trim()
  if (pattern !== '') answer('always', { pattern, save })
}

/** Enter allows, Escape goes back to the question; neither reaches the drawer around it. */
function onScopeKey(event: KeyboardEvent): void {
  if (event.isComposing || event.ctrlKey || event.metaKey || event.altKey) return
  if (event.key !== 'Enter' && event.key !== 'Escape') return
  event.preventDefault()
  event.stopPropagation()
  if (event.repeat) return
  if (event.key === 'Enter') allowNarrowed()
  else leaveScope()
}

/** Runs $verdict for a click that was meant for it. */
function click(event: MouseEvent, verdict: () => void): void {
  if (locked.value) return
  missed.value = !admits(event)
  if (!missed.value) verdict()
}

/** As {@link click}, for a button that asks twice: the second half of a double-click is no second thought. */
function clickTwice(event: MouseEvent, what: Twice): void {
  if (event.detail > 1 && armed.value === what) return
  click(event, () => press(what))
}

/**
 * The terminal's keys, on the focused card: y / a / e / d / n, and the number
 * of a choice. On the card itself: whoever stands on "Show all", on a folded part
 * or on a button is reading or about to press that, and types nothing there.
 */
function onKey(event: KeyboardEvent): void {
  // candy-code-web-002: a modified key is somebody else's shortcut — Cmd/Ctrl+A
  // over a focused card must not commit a session-wide `always` grant. And a key
  // still under IME composition is not yet a decision — the door closes before
  // any verdict is read.
  if (event.ctrlKey || event.metaKey || event.altKey) return
  if (event.isComposing) return
  if (event.target instanceof HTMLButtonElement && (event.key === 'Enter' || event.key === ' ')) {
    // A key held down presses its button again and again: one press is one answer.
    if (event.repeat) event.preventDefault()
    return
  }
  if (event.target !== event.currentTarget || event.repeat) return
  const choice = /^[1-9]$/.test(event.key) ? choices.value[Number(event.key) - 1] : undefined
  if (choice !== undefined) answer('once', { note: choice })
  else if (event.key === 'y' && choices.value.length === 0) answer('once')
  else if (event.key === 'a' && offersAlways.value && choices.value.length === 0) answer('always')
  else if (event.key === 'e' && editable.value !== '' && choices.value.length === 0) {
    event.preventDefault() // or the field it opens holds an e
    editScope()
  } else if (event.key === 'a' && policy.value?.files.length) answer('always', { scope: 'file' })
  else if (event.key === 'd' && policy.value?.dirs.length) press('dir')
  else if (event.key === 'n') answer('reject')
  else if (event.key.length === 1) arm(null)
}
</script>

<template>
  <section class="ask" :class="{ 'is-busy': busy }" :aria-busy="busy" tabindex="0" data-testid="permission-card" :data-ask-id="ask.askId" :data-steady="steady" @keydown="onKey" @pointerdown.capture="sample">
    <header>
      <span class="label">{{ t('web.approvals.label') }}</span>
      <strong><ExactText :text="ask.tool" inline /></strong>
      <span v-if="ask.origin?.agentName" class="agent" data-testid="ask-agent">{{ t('web.approvals.asked_by', { agent: visibleLine(ask.origin.agentName) }) }}</span>
    </header>
    <p v-if="ask.withheld" class="note" data-testid="ask-withheld">{{ t('web.approvals.withheld') }}</p>
    <template v-else>
      <ExactText v-if="ask.reason" class="reason" :text="ask.reason" kind="prose" />
      <template v-if="planText">
        <button type="button" class="link" data-testid="ask-plan-source" :aria-pressed="planAsWritten" @click="planAsWritten = !planAsWritten">{{ planAsWritten ? t('web.approvals.plan_drawn') : t('web.approvals.plan_source') }}</button>
        <div class="plan-body" data-testid="ask-plan" tabindex="0">
          <p v-if="planSummary" class="plan-summary">{{ visibleText(planSummary, 'prose') }}</p>
          <pre v-if="planAsWritten" class="plan-written">{{ visibleText(planText, 'prose') }}</pre>
          <MessageMarkdown v-else :text="visibleText(planText, 'prose')" />
        </div>
      </template>
      <dl v-if="listed.length" class="args" data-testid="ask-listed">
        <div v-for="argument in listed" :key="argument.name" class="arg" :class="{ lead: argument.lead }" :data-arg="argument.name">
          <dt :class="{ 'sr-only': argument.lead }"><template v-if="argument.label">{{ argument.label }}</template><ExactText v-else :text="argument.name" inline /></dt>
          <dd>
            <span v-if="argument.inChange" class="in-change">{{ t('web.approvals.in_diff', { size: sizeOf(argument.text) }) }}</span>
            <ExactText v-else :text="argument.text" :kind="argument.kind" />
          </dd>
        </div>
      </dl>
      <details v-if="preview" class="diff-box" :open="opensDiff" data-testid="ask-diff">
        <summary><ExactText :text="preview.label" inline /> (+{{ preview.added }} −{{ preview.removed }})</summary>
        <DiffView :diff="preview.text" exact />
      </details>
      <!-- C-SEC-2 (WEB-5-P1): the raw arguments ride along beside the preview,
           never behind it — a preview the tool could out-run is exactly the
           partial consent a security gate must not ask for. Collapsed, and
           named with their size. -->
      <details data-testid="ask-arguments">
        <summary>{{ t('web.transcript.args_summary') }} ({{ sizeOf(argsJson) }})</summary>
        <ExactText :text="argsJson" />
      </details>
      <p v-if="spelled" class="note" data-testid="ask-spelled">{{ t('web.approvals.spelled', { example: '<U+202E>' }) }}</p>
    </template>
    <template v-if="!ask.withheld">
      <input
        v-model="note"
        type="text"
        class="note-field"
        maxlength="2048"
        :disabled="locked"
        :placeholder="question ? t('web.approvals.answer_placeholder') : t('web.approvals.note_placeholder')"
        :aria-label="question ? t('web.approvals.answer_aria') : t('web.approvals.note_aria')"
        data-testid="ask-note"
      />
      <div v-if="choices.length" class="choices" data-testid="ask-choices">
        <button
          v-for="(option, index) in choices"
          :key="index"
          type="button"
          class="choice"
          :disabled="locked"
          data-testid="ask-choice"
          @click="click($event, () => answer('once', { note: option }))"
        >{{ index + 1 }}. {{ visibleText(option, 'prose') }}<span v-if="index === 0" class="recommended">{{ t('web.approvals.recommended') }}</span></button>
        <p v-if="moreChoices" class="note" data-testid="ask-more-choices">{{ t('web.approvals.more_choices', { n: moreChoices }) }}</p>
      </div>
      <div v-if="policy" class="policy" data-testid="ask-policy">
        <template v-if="policy.files.length">
          <span>{{ t('web.approvals.covers_file') }}</span>
          <ul data-testid="ask-policy-files"><li v-for="path in policy.files" :key="path"><ExactText :text="path" /></li></ul>
        </template>
        <template v-if="policy.dirs.length">
          <span>{{ t('web.approvals.covers_dir') }}</span>
          <ul data-testid="ask-policy-dirs"><li v-for="path in policy.dirs" :key="path"><ExactText :text="path" /></li></ul>
        </template>
      </div>
      <div ref="actions" class="actions">
        <button v-if="choices.length === 0 || ownWords" type="button" class="primary" :disabled="locked" data-testid="ask-once" @click="click($event, () => answer('once'))">{{ planText ? t('web.approvals.approve_plan') : choices.length ? t('web.approvals.send_answer') : t('web.approvals.allow_once') }}</button>
        <template v-if="offersAlways && choices.length === 0">
          <button type="button" :disabled="locked" data-testid="ask-always" @click="click($event, () => answer('always'))">{{ alwaysLabel }}</button>
          <button v-if="editable" ref="scopeButton" type="button" :disabled="locked" :aria-expanded="editing" data-testid="ask-always-edit" @click="click($event, () => (editing ? leaveScope() : editScope()))">{{ t('web.approvals.always_edit') }}</button>
          <button v-if="saves" type="button" :disabled="locked" data-testid="ask-always-save" :aria-describedby="armed === 'save' ? `ask-confirm-${ask.askId}` : undefined" @click="clickTwice($event, 'save')">{{ t('web.approvals.always_save') }}</button>
        </template>
        <button v-if="policy?.files.length" type="button" :disabled="locked" data-testid="ask-always-file" @click="click($event, () => answer('always', { scope: 'file' }))">{{ runOnly ? t('web.approvals.always_file_run') : t('web.approvals.always_file') }}</button>
        <button v-if="policy?.dirs.length" type="button" :disabled="locked" data-testid="ask-always-dir" :aria-describedby="armed === 'dir' ? `ask-confirm-${ask.askId}` : undefined" @click="clickTwice($event, 'dir')">{{ runOnly ? t('web.approvals.always_dir_run') : t('web.approvals.always_dir') }}</button>
        <button type="button" :disabled="locked" data-testid="ask-reject" @click="click($event, () => answer('reject'))">{{ t('web.approvals.reject') }}</button>
        <button v-if="!relayed" type="button" class="danger" :disabled="locked" data-testid="ask-reject-stop" @click="click($event, () => answer('reject', { cascade: true }))">{{ t('web.approvals.reject_stop') }}</button>
      </div>
      <div v-if="editing && editable" class="scope" data-testid="ask-scope">
        <label :for="`ask-scope-${ask.askId}`">{{ t('web.approvals.scope_label') }}</label>
        <input
          :id="`ask-scope-${ask.askId}`"
          ref="scopeField"
          v-model="narrowed"
          type="text"
          class="note-field exact"
          :maxlength="SCOPE_LIMIT"
          :readonly="busy"
          autocapitalize="off"
          autocomplete="off"
          spellcheck="false"
          :aria-invalid="scopeRefused !== ''"
          :aria-describedby="`ask-scope-hint-${ask.askId}`"
          data-testid="ask-scope-text"
          @keydown="onScopeKey"
        />
        <p v-if="scopeRefused" class="refused" role="alert" data-testid="ask-scope-refused">{{ scopeRefused }}</p>
        <p :id="`ask-scope-hint-${ask.askId}`" class="note">{{ t('web.approvals.scope_hint') }}</p>
        <div class="actions">
          <button type="button" class="primary" :disabled="locked || narrowed.trim() === ''" data-testid="ask-scope-allow" @click="click($event, () => allowNarrowed())">{{ t('web.approvals.scope_allow') }}</button>
          <button v-if="saves" type="button" :disabled="locked || narrowed.trim() === ''" data-testid="ask-scope-save" :aria-describedby="armed === 'scope' ? `ask-confirm-${ask.askId}` : undefined" @click="clickTwice($event, 'scope')">{{ t('web.approvals.scope_save') }}</button>
          <button type="button" data-testid="ask-scope-back" @click="leaveScope">{{ t('web.panels.cancel') }}</button>
        </div>
      </div>
      <p v-if="armed" :id="`ask-confirm-${ask.askId}`" class="save-confirm" role="status" :data-testid="`ask-${armed}-confirm`">{{ armed === 'dir' ? (runOnly ? t('web.approvals.dir_confirm_run') : t('web.approvals.dir_confirm')) : t('web.approvals.save_confirm', { detail: visibleLine(armed === 'scope' ? narrowed.trim() : saves) }) }}</p>
      <p v-if="missed" class="save-confirm" role="status" data-testid="ask-missed">{{ t('web.approvals.unsteady') }}</p>
      <p v-if="relayed" class="note" data-testid="ask-relayed">{{ t('web.approvals.relayed') }}</p>
      <p v-else-if="ask.alwaysAsks" class="note" data-testid="ask-no-always">{{ t('web.approvals.no_always', { reason: visibleText(ask.alwaysAsks, 'prose') }) }}</p>
      <p v-if="!canAnswer" class="note">{{ t('web.approvals.no_scope') }}</p>
    </template>
    <p v-if="expires" class="note" data-testid="ask-expires">{{ expires }}</p>
  </section>
</template>

<style scoped>
.ask {
  border: 1px solid var(--warn);
  border-radius: 6px;
  padding: 0.6rem 0.75rem;
  margin: 0 0 0.5rem;
  background: var(--panel);
}
.ask:focus-visible {
  outline: 2px solid var(--accent);
}
/* MA-34: busy used to be invisible beyond the greyed buttons. The border moves to
   the accent and the action row dims — the card says "one answer is in flight"
   without minting a string the 12-locale catalog does not have. */
.ask.is-busy {
  border-color: var(--accent);
}
.ask.is-busy .actions {
  opacity: 0.6;
}
.save-confirm {
  margin: 0.25rem 0;
  color: var(--accent);
  font-size: 0.8125rem;
}
header {
  display: flex;
  gap: 0.5rem;
  align-items: baseline;
  flex-wrap: wrap;
  min-width: 0;
}
.label {
  color: var(--warn);
  font-size: 0.75rem;
  text-transform: uppercase;
  letter-spacing: 0.05em;
}
.agent {
  color: var(--muted);
  font-size: 0.8125rem;
  overflow-wrap: anywhere;
}
.args {
  margin: 0.4rem 0;
}
.arg {
  display: grid;
  /* The model picks the names, so a long one wraps and leaves the value its room. */
  grid-template-columns: fit-content(35%) minmax(0, 1fr);
  gap: 0 0.6rem;
}
.arg.lead {
  grid-template-columns: minmax(0, 1fr);
  margin-bottom: 0.3rem;
}
.arg dt,
.in-change,
.policy {
  color: var(--muted);
  font-size: 0.8125rem;
}
.arg dt {
  min-width: 0;
}
.arg dd {
  margin: 0;
  min-width: 0;
}
.policy ul {
  margin: 0.1rem 0 0.3rem;
  padding-left: 1rem;
  color: var(--text);
}
.policy {
  margin-top: 0.5rem;
}
.reason {
  margin: 0.4rem 0;
  color: var(--muted);
  font-size: 0.875rem;
}
details summary {
  cursor: pointer;
  color: var(--muted);
  font-size: 0.8125rem;
}
.diff-box summary {
  font-family: var(--mono);
}
.plan-body {
  margin: 0.5rem 0;
  padding: 0.5rem 0.75rem;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: var(--panel);
  max-height: 24rem;
  overflow-y: auto;
}
.plan-written {
  margin: 0;
  font-family: var(--mono);
  font-size: 0.8125rem;
  white-space: break-spaces;
  overflow-wrap: anywhere;
}
.plan-summary {
  margin: 0 0 0.5rem;
  color: var(--muted);
  font-size: 0.875rem;
}
.choices {
  display: flex;
  flex-direction: column;
  gap: 0.3rem;
  margin-top: 0.5rem;
}
.choice {
  text-align: left;
  font: inherit;
  font-size: 0.875rem;
  padding: 0.35rem 0.6rem;
  border: 1px solid var(--line);
  border-radius: 6px;
  background: var(--panel);
  cursor: pointer;
  overflow-wrap: anywhere;
}
.choice:hover:not(:disabled) {
  border-color: var(--accent);
}
.recommended {
  color: var(--muted);
  font-size: 0.8125rem;
}
.note-field {
  display: block;
  box-sizing: border-box;
  width: 100%;
  margin-top: 0.5rem;
  font: inherit;
  font-size: 0.875rem;
}
.note-field.exact {
  margin-top: 0.25rem;
  font-family: var(--mono);
  direction: ltr;
}
.scope {
  margin-top: 0.5rem;
  font-size: 0.875rem;
}
.refused {
  margin: 0.25rem 0 0;
  color: var(--error);
  font-size: 0.8125rem;
}
.actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.4rem;
  margin-top: 0.5rem;
}
.note {
  margin: 0.4rem 0 0;
  font-size: 0.8125rem;
  color: var(--muted);
}
</style>
