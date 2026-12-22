<script setup lang="ts">
import { duration, oneLine, stateName } from '../lib/format'
import { t } from '../lib/i18n'
import { runStatus, statusIcon } from '../stores/agents/tree'
import type { SessionRun, TreeRow } from '../stores/sessionTree'

/**
 * What a session of the sidebar started, one line per run, below the
 * session's own line and in the same `role="tree"` list: the depth is on
 * `aria-level`, so the lines are siblings and the list's keys simply walk
 * them. The sidebar owns the keys, the one tab stop and what opening does.
 */
defineProps<{ rows: TreeRow[]; tabStop: string | null; activeKey: string | null; busy: (row: TreeRow) => boolean; now: number }>()
const emit = defineEmits<{ open: [row: TreeRow]; toggle: [row: TreeRow]; load: [row: TreeRow] }>()

/** Levels that move a line to the right; deeper ones would leave no room for it. */
const MAX_INDENT = 3

function indent(row: TreeRow): Record<string, string> {
  return { paddingLeft: `${Math.min(row.level - 1, MAX_INDENT) * 0.75}rem` }
}

function href(run: SessionRun, sessionId: string): string {
  return run.kind === 'workflow' ? `#/s/${sessionId}` : `#/s/${sessionId}/a/${run.runId}`
}

function elapsed(run: SessionRun, now: number): string {
  if (run.startedAt === null) return ''
  if (run.status === 'running') return duration(Math.max(0, Math.floor((now - run.startedAt) / 1000) * 1000))
  return run.finishedAt === null ? '' : duration(Math.max(0, run.finishedAt - run.startedAt))
}

function childCount(run: SessionRun): string {
  return run.children === 1 ? t('web.agents.runs_one', { n: 1 }) : t('web.agents.runs_other', { n: run.children })
}
</script>

<template>
  <li
    v-for="row in rows"
    :key="row.key"
    class="line"
    role="treeitem"
    :aria-level="row.level"
    :aria-expanded="row.expanded"
    :aria-current="row.key === activeKey ? 'page' : undefined"
    :aria-busy="busy(row) || undefined"
    :tabindex="row.key === tabStop ? 0 : -1"
    :data-tree-key="row.key"
    data-testid="tree-row"
    :data-kind="row.kind"
    :style="indent(row)"
  >
    <template v-if="row.run">
      <button v-if="row.expanded !== undefined" type="button" class="expander" tabindex="-1" :aria-label="childCount(row.run)" :title="childCount(row.run)" data-testid="tree-toggle" @click="emit('toggle', row)"><span aria-hidden="true">{{ row.expanded ? '▾' : '▸' }}</span></button>
      <span v-else class="expander" aria-hidden="true" />
      <a class="run" :class="{ active: row.key === activeKey }" :href="href(row.run, row.sessionId)" tabindex="-1" :title="row.run.description || row.run.agent" @click.prevent="emit('open', row)">
        <span class="icon" :class="runStatus(row.run.status)" aria-hidden="true">{{ row.run.kind === 'workflow' && row.run.status !== 'running' ? '⛭' : statusIcon(runStatus(row.run.status)) }}</span>
        <span class="what"><span v-if="row.run.agent" class="agent">{{ row.run.agent }}</span> {{ oneLine(row.run.description, 120) }}</span>
        <span class="meta"><span class="sr-only">{{ stateName(row.run.status) }}</span> {{ elapsed(row.run, now) }}</span>
      </a>
    </template>
    <button v-else type="button" class="load" :class="row.kind" tabindex="-1" @click="emit('load', row)">{{ row.kind === 'more' ? t('web.chrome.sidebar.nested_more', { n: row.left ?? 0 }) : t('web.chrome.sidebar.nested_failed') }}</button>
  </li>
</template>

<style scoped>
.line {
  display: flex;
  align-items: stretch;
  font-size: 0.8125rem;
}
.expander {
  flex: 0 0 1.5rem;
  padding: 0;
  border: 0;
  background: none;
  color: var(--muted);
}
button.expander {
  cursor: pointer;
}
.run {
  flex: 1;
  min-width: 0;
  display: grid;
  grid-template-columns: 1.1em 1fr auto;
  column-gap: 0.35rem;
  align-items: center;
  padding: 0.2rem 0.5rem 0.2rem 0.25rem;
  border-radius: 6px;
  color: var(--text);
  text-decoration: none;
}
.run:hover,
.run.active {
  background: var(--line);
}
.run.active {
  outline: 1px solid var(--accent);
}
.icon {
  color: var(--muted);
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
.what {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.agent {
  font-weight: 600;
}
.meta {
  color: var(--muted);
  font-size: 0.75rem;
  white-space: nowrap;
}
.load {
  margin: 0.1rem 0 0.1rem 1.5rem;
  padding: 0.15rem 0.5rem;
  text-align: left;
}
.load.failed {
  color: var(--error);
}
@media (max-width: 760px), (pointer: coarse) {
  .expander {
    flex-basis: 2.75rem;
  }
  .line {
    min-height: 2.75rem;
  }
  .load {
    margin-left: 2.75rem;
  }
}
</style>
