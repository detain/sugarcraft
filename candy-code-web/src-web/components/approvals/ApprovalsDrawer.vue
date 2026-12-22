<script setup lang="ts">
import { askKey } from '../../lib/askContent'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { t } from '../../lib/i18n'
import { useDialog } from '../../lib/useDialog'
import { useRouter } from 'vue-router'
import PermissionCard, { type PolicyScope, type Reply } from '../PermissionCard.vue'
import { useApprovalsStore, type SessionAsk } from '../../stores/approvals'
import { useConnectionStore } from '../../stores/connection'
import { useLayoutStore } from '../../stores/layout'
import { describe } from '../../stores/session'
import { useSessionsStore } from '../../stores/sessions'
import { NOTIFICATION_PROBLEM_TEXT, useSettingsStore } from '../../stores/settings'
import { sessionLabel } from '../../lib/format'

/**
 * The cross-session approvals drawer (Appendix O §7.4): every question open
 * in any session of this server, oldest first, grouped by session, each
 * answerable right here — Allow once / Always / Reject / Reject & stop, or
 * `y` / `a` / `n` on a focused card. The first answer from any client wins;
 * a question answered elsewhere leaves the drawer by itself.
 */
const approvals = useApprovalsStore()
const sessions = useSessionsStore()
const connection = useConnectionStore()
const layout = useLayoutStore()
const settings = useSettingsStore()
const router = useRouter()
const panel = ref<HTMLElement | null>(null)
const error = ref<string | null>(null)
// The server's persistence verdict for the last answer attempted here.
const notice = ref<string | null>(null)

const canAnswer = computed(() => connection.scopes.includes('approve'))
const notificationsAvailable = typeof Notification !== 'undefined'

async function answer(ask: SessionAsk, reply: Reply, cascade: boolean, note: string, failed: () => void, save = false, scope?: PolicyScope): Promise<void> {
  error.value = null
  notice.value = null
  try {
    notice.value = await approvals.respond(ask, reply, { ...(cascade ? { cascade: true } : {}), ...(note !== '' ? { note } : {}), ...(save ? { remember: 'user' } : {}), ...(scope !== undefined ? { scope } : {}) })
  } catch (failure) {
    error.value = describe(failure)
    // ISS-110: the question is still open — the card's own failed() re-arms
    // its buttons in place, so the typed note survives (SessionView's catch
    // does exactly this; remounting the card here only wiped the draft).
    failed()
  }
}

function open(sessionId: string): void {
  layout.toggleApprovals(false)
  void router.push({ name: 'session', params: { id: sessionId } })
}

function close(): void {
  layout.toggleApprovals(false)
}

function onKey(event: KeyboardEvent): void {
  if (event.key === 'Escape' && layout.approvalsOpen) close()
}

// CW-UX-07: the drawer shares the dialog spine now. Opening puts the keyboard
// on the first question (the pre-spine rule, kept as the focus target), Tab
// cannot walk out of a dialog that claims aria-modal, and closing hands focus
// back to whatever opened the drawer. Escape stays on the window listener
// above — it must answer even while focus sits outside the aside.
const dialog = useDialog({
  panel,
  open: () => layout.approvalsOpen,
  handleEscape: false,
  focusOn: () => panel.value?.querySelector<HTMLElement>('[data-testid="permission-card"]') ?? panel.value ?? undefined,
})

onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <aside
    v-if="layout.approvalsOpen"
    id="approvals-drawer"
    ref="panel"
    class="drawer"
    role="dialog"
    aria-modal="true"
    :aria-label="t('web.approvals.drawer_title')"
    tabindex="-1"
    data-testid="approvals-drawer"
    @keydown="dialog.onKeydown"
  >
    <header>
      <h2>{{ t('web.approvals.drawer_title') }} <span class="count">{{ approvals.total }}</span></h2>
      <button
        v-if="notificationsAvailable && !settings.notify"
        type="button"
        class="link"
        :title="settings.notifyProblem ? NOTIFICATION_PROBLEM_TEXT[settings.notifyProblem] : t('web.approvals.notify_title')"
        data-testid="approvals-notify"
        @click="settings.enableNotifications()"
      >
        {{ t('web.approvals.notify_btn') }}
      </button>
      <p v-if="settings.notifyProblem" class="notify-problem" role="status" data-testid="approvals-notify-problem">{{ NOTIFICATION_PROBLEM_TEXT[settings.notifyProblem] }}</p>
      <button type="button" class="link" :aria-label="t('web.approvals.close_aria')" data-testid="approvals-close" @click="close">&#10005;</button>
    </header>
    <p v-if="error" class="error" role="alert">{{ error }}</p>
    <p v-if="notice" class="save-notice" role="status" data-testid="approvals-save-notice">{{ notice }}</p>
    <p v-if="approvals.total === 0" class="empty" data-testid="approvals-empty">{{ t('web.approvals.drawer_empty') }}</p>
    <section v-for="group in approvals.bySession" :key="group.sessionId" class="group" data-testid="approvals-group" :data-session-id="group.sessionId">
      <h3>
        <a :href="`#/s/${group.sessionId}`" @click.prevent="open(group.sessionId)">{{ sessionLabel(sessions.byId[group.sessionId], group.sessionId) }}</a>
        <span class="n">{{ group.asks.length }}</span>
      </h3>
      <PermissionCard
        v-for="ask in group.asks"
        :key="askKey(ask)"
        :ask="ask"
        :can-answer="canAnswer"
        @answer="(...given) => answer(ask, ...given)"
      />
    </section>
  </aside>
</template>

<style scoped>
.drawer {
  position: fixed;
  inset: 0 0 0 auto;
  width: min(28rem, 100vw);
  z-index: 30;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.75rem 1rem 1rem;
  overflow-y: auto;
  background: var(--bg);
  border-left: 1px solid var(--line);
  box-shadow: 0 0 1.5rem rgb(0 0 0 / 0.35);
}
.drawer:focus {
  outline: none;
}
header {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  flex-wrap: wrap;
}

.notify-problem {
  color: var(--warn);
  font-size: var(--fs-small);
  margin: 0;
  flex-basis: 100%;
}
h2 {
  flex: 1;
  margin: 0;
  font-size: 1rem;
}
.count,
.n {
  display: inline-block;
  min-width: 1.4rem;
  text-align: center;
  border-radius: 999px;
  padding: 0 0.4rem;
  font-size: 0.75rem;
  background: var(--warn);
  color: var(--bg);
}
h3 {
  display: flex;
  align-items: center;
  gap: 0.5rem;
  margin: 0.5rem 0 0.4rem;
  font-size: 0.875rem;
  min-width: 0;
}
h3 a {
  color: var(--accent);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.empty {
  margin: 1rem 0;
  color: var(--muted);
}
.error {
  margin: 0;
  color: var(--error);
  font-size: 0.875rem;
}
.save-notice {
  margin: 0;
  color: var(--warn);
  font-size: 0.875rem;
}
</style>
