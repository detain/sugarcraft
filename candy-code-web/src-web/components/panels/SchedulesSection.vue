<script setup lang="ts">
import { computed, onUnmounted, reactive, ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import type { Schedule } from '../../protocol/generated'
import { everyLabel, useSchedulesStore } from '../../stores/agents/schedules'
import { useConnectionStore } from '../../stores/connection'
import { describe } from '../../stores/session'

/**
 * The project's repeating prompts, inside the Background panel: each with its
 * cadence, when it runs next, what became of the last time, and the buttons
 * `/schedules` has as words. Rows of other projects share the file but are
 * only counted here; `/schedules` lists them.
 */
const props = defineProps<{ sessionId: string | null }>()

const schedules = useSchedulesStore()
const connection = useConnectionStore()
const canWrite = computed(() => connection.scopes.includes('write'))
const failure = ref<string | null>(null)
const busy = ref(false)
const adding = ref(false)
const draft = reactive({ name: '', interval: '', prompt: '', heartbeat: false })
const complete = computed(() => [draft.name, draft.interval, draft.prompt].every((field) => field.trim() !== ''))

watch(() => props.sessionId, (id) => {
  failure.value = null
  void schedules.show(id)
}, { immediate: true })
onUnmounted(() => schedules.hide())

const at = (seconds: number): string => new Date(seconds * 1000).toLocaleString()

function timing(row: Schedule): string {
  const every = everyLabel(row.everySeconds)
  return row.enabled ? t('web.panels.sched_next', { every, next: at(row.nextDue) }) : t('web.panels.sched_off', { every })
}

function outcome(row: Schedule): string | null {
  if (row.busy) return row.busy.since ? t('web.panels.sched_busy', { at: at(row.busy.since) }) : null
  if (!row.last) return null
  const when = { at: at(row.last.at) }
  if (row.last.action === 'fired') return t('web.panels.sched_fired', when)
  return row.last.action === 'error' ? t('web.panels.sched_failed', when) : t('web.panels.sched_skipped', when)
}

async function change(action: () => Promise<void>): Promise<boolean> {
  if (busy.value) return false
  busy.value = true
  failure.value = null
  try {
    await action()
    return true
  } catch (refused) {
    failure.value = describe(refused)
    return false
  } finally {
    busy.value = false
  }
}

async function add(): Promise<void> {
  const { name, interval, prompt, heartbeat } = draft
  if (await change(() => schedules.add({ name: name.trim(), interval: interval.trim(), prompt: prompt.trim(), heartbeat }))) {
    Object.assign(draft, { name: '', interval: '', prompt: '', heartbeat: false })
    adding.value = false
  }
}
</script>

<template>
  <section class="schedules" data-testid="bg-schedules">
    <div class="head">
      <h3>{{ t('web.panels.bg_schedules') }}</h3>
      <button type="button" data-testid="bg-schedules-refresh" :disabled="schedules.loading" @click="schedules.load()">{{ t('web.panels.refresh') }}</button>
      <button v-if="canWrite" type="button" data-testid="bg-schedules-add" :aria-expanded="adding" @click="adding = !adding">{{ t('web.panels.sched_add') }}</button>
    </div>
    <p v-if="failure || schedules.error" class="error" role="alert">{{ failure || schedules.error }}</p>
    <form v-if="adding && canWrite" class="add" data-testid="bg-schedule-form" @submit.prevent="add">
      <input v-model="draft.name" type="text" maxlength="64" :placeholder="t('web.panels.sched_name')" :aria-label="t('web.panels.sched_name')" data-testid="bg-schedule-name">
      <input v-model="draft.interval" type="text" maxlength="32" :placeholder="t('web.panels.sched_interval')" :aria-label="t('web.panels.sched_interval')" data-testid="bg-schedule-interval">
      <textarea v-model="draft.prompt" rows="2" :placeholder="t('web.panels.sched_prompt')" :aria-label="t('web.panels.sched_prompt')" data-testid="bg-schedule-prompt" />
      <label><input v-model="draft.heartbeat" type="checkbox"> {{ t('web.panels.sched_quiet') }}</label>
      <button type="submit" class="primary" :disabled="busy || !complete">{{ t('web.panels.sched_add') }}</button>
    </form>
    <p v-if="schedules.items.length === 0" class="empty" data-testid="bg-schedules-empty">{{ schedules.loading ? t('web.panels.bg_loading') : t('web.panels.bg_no_schedules') }}</p>
    <ul v-else>
      <li v-for="row in schedules.items" :key="row.name" :class="{ off: !row.enabled }" :data-name="row.name" data-testid="bg-schedule">
        <p class="title">
          <strong>{{ row.name }}</strong>
          <span v-if="row.kind !== 'task'" class="kind">{{ row.kind === 'loop' ? t('web.panels.sched_loop') : t('web.panels.sched_heartbeat') }}</span>
          <span class="meta">{{ timing(row) }}</span>
        </p>
        <p v-if="row.bound" class="prompt" :title="row.prompt">{{ row.prompt }}</p>
        <p v-else class="warn">{{ t('web.panels.sched_unbound') }}</p>
        <p v-if="outcome(row)" class="meta" :class="{ warn: row.last?.action === 'error' && !row.busy }" data-testid="bg-schedule-outcome">{{ outcome(row) }}</p>
        <div v-if="canWrite" class="actions">
          <button type="button" :disabled="busy" :data-testid="`bg-schedule-toggle-${row.name}`" @click="change(() => schedules.set(row.enabled ? 'disable' : 'enable', row.name))">{{ row.enabled ? t('web.panels.sched_disable') : t('web.panels.sched_enable') }}</button>
          <button type="button" class="danger" :disabled="busy" :data-testid="`bg-schedule-delete-${row.name}`" @click="change(() => schedules.set('delete', row.name))">{{ t('web.panels.delete') }}</button>
        </div>
      </li>
    </ul>
    <p v-if="schedules.elsewhere > 0" class="meta" data-testid="bg-schedules-elsewhere">{{ t('web.panels.sched_elsewhere', { n: schedules.elsewhere }) }}</p>
    <p v-if="schedules.problems > 0" class="warn" data-testid="bg-schedules-problems">{{ t('web.panels.sched_problems', { n: schedules.problems }) }}</p>
  </section>
</template>

<style scoped>
.schedules {
  display: grid;
  gap: 0.4rem;
  min-width: 0;
  border-top: 1px solid var(--line);
  padding-top: 0.5rem;
}
.head {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}
h3,
p {
  margin: 0;
}
h3 {
  flex: 1;
}
.add {
  display: grid;
  gap: 0.35rem;
}
input[type='text'],
textarea {
  min-width: 0;
  font: inherit;
  padding: 0.3rem 0.5rem;
  color: var(--text);
  background: var(--bg);
  border: 1px solid var(--line);
  border-radius: 6px;
}
ul {
  margin: 0;
  padding: 0;
  list-style: none;
  display: grid;
  gap: 0.6rem;
}
li {
  display: grid;
  gap: 0.2rem;
  min-width: 0;
}
.off .title,
.off .prompt {
  opacity: 0.65;
}
.title {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0.2rem 0.5rem;
  overflow-wrap: anywhere;
}
.kind {
  font-size: 0.6875rem;
  padding: 0 0.35rem;
  color: var(--muted);
  border: 1px solid var(--line);
  border-radius: 999px;
}
.prompt {
  display: -webkit-box;
  overflow: hidden;
  font-size: 0.875rem;
  overflow-wrap: anywhere;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}
.meta,
.empty {
  font-size: 0.8125rem;
  color: var(--muted);
}
.warn {
  font-size: 0.8125rem;
  color: var(--warn);
}
.error {
  color: var(--error);
  font-size: 0.875rem;
}
.actions {
  display: flex;
  gap: 0.4rem;
}
</style>
