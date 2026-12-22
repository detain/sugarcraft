<script setup lang="ts">
import { money, oneLine, tokens } from '../../lib/format'
import { useAgentsStore } from '../../stores/agents/agents'
import { isLive, statusIcon, type AgentNode, type AgentRun } from '../../stores/agents/tree'
import { t } from '../../lib/i18n'

/**
 * Delegated runs as a tree (roadmap O-6c, Appendix O §7.4 "sub-agent tree"):
 * one row per run with its live activity — status, what it was asked, its
 * step, tokens and spend, the tool call it is on — and the runs it delegated
 * to below it. Recursive. A row opens the run's agent view. Each run wears a
 * color dot (P-AGENT.d): the server's contrast-checked preset hex when it
 * has one, the status color otherwise — the TUI strip's vocabulary.
 */
defineProps<{ nodes: AgentNode[]; selected?: string | null; compact?: boolean; /** The runs ticked for one action on several; without it no row has a box. */ ticked?: ReadonlySet<string> }>()
const emit = defineEmits<{ open: [agentId: string]; tick: [agentId: string] }>()

const agents = useAgentsStore()

function dotColor(run: AgentRun): string | null {
  return agents.colorFor(run.id, run.name)
}

function what(run: AgentRun): string {
  return oneLine(run.description || run.task, 140)
}

function activity(run: AgentRun): string {
  const call = run.calls[run.calls.length - 1]
  if (run.status === 'running' && call) return oneLine(call.label, 100)
  if (run.error) return oneLine(run.error, 140)
  return oneLine(run.tail.split('\n').filter((line) => line.trim() !== '').pop() ?? '', 100)
}
</script>

<template>
  <ul class="tree" role="tree" data-testid="agent-tree">
    <li v-for="node in nodes" :key="node.run.id" role="treeitem" :aria-expanded="node.children.length > 0 ? true : undefined" :class="{ boxed: ticked !== undefined && isLive(node.run) }">
      <input
        v-if="ticked !== undefined && isLive(node.run)"
        type="checkbox"
        class="tick"
        :checked="ticked.has(node.run.id)"
        :aria-label="t('web.agents.tick_aria', { name: node.run.name })"
        data-testid="agent-tick"
        :data-tick-id="node.run.id"
        @change="emit('tick', node.run.id)"
      >
      <button
        type="button"
        class="row"
        :class="[node.run.status, { on: node.run.id === selected }]"
        data-testid="agent-node"
        :data-agent-id="node.run.id"
        :data-status="node.run.status"
        :title="node.run.task || node.run.name"
        @click="emit('open', node.run.id)"
      >
        <span class="icon" aria-hidden="true">{{ statusIcon(node.run.status) }}</span>
        <span
          class="dot"
          :class="node.run.status"
          :style="dotColor(node.run) ? { color: dotColor(node.run) as string } : undefined"
          aria-hidden="true"
          data-testid="agent-dot"
          :data-agent-id="node.run.id"
        >●</span>
        <span class="name">{{ node.run.name }}<span v-if="node.run.kind !== 'agent'" class="kind" data-testid="agent-kind">{{ node.run.kind === 'workflow' ? t('web.agents.kind_workflow') : t('web.agents.kind_session') }}</span></span>
        <span class="what">{{ what(node.run) }}</span>
        <span v-if="!compact" class="figures">
          <template v-if="node.run.maxSteps > 0">{{ t('web.agents.step_count', {step: node.run.step, max: node.run.maxSteps}) }} · </template>{{ tokens(node.run.tokens) }} tok<template v-if="node.run.cost > 0"> · {{ money(node.run.cost) }}</template>
        </span>
        <span v-if="activity(node.run)" class="activity" data-testid="agent-activity">{{ activity(node.run) }}</span>
      </button>
      <SubAgentTree v-if="node.children.length > 0" class="nested" :nodes="node.children" :selected="selected" :compact="compact" :ticked="ticked" @open="(id: string) => emit('open', id)" @tick="(id: string) => emit('tick', id)" />
    </li>
  </ul>
</template>

<style scoped>
.tree {
  list-style: none;
  margin: 0;
  padding: 0;
  display: grid;
  gap: 0.25rem;
  min-width: 0;
}
.boxed {
  position: relative;
}
.boxed > .row {
  padding-left: 1.9rem;
}
.tick {
  position: absolute;
  top: 0.45rem;
  left: 0.5rem;
  margin: 0;
}
.nested {
  margin: 0.25rem 0 0 0.9rem;
  padding-left: 0.6rem;
  border-left: 1px solid var(--line);
}
.row {
  display: grid;
  grid-template-columns: 1.2em 0.9em auto 1fr;
  column-gap: 0.4rem;
  row-gap: 0.1rem;
  width: 100%;
  text-align: left;
  padding: 0.3rem 0.5rem;
  background: var(--bg);
  min-width: 0;
}
.row.on {
  border-color: var(--accent);
}
.icon,
.dot {
  grid-row: span 2;
}
.dot {
  font-size: 0.75rem;
  line-height: 1.6;
}
.running .icon,
.running .dot {
  color: var(--accent);
}
.done .icon,
.done .dot {
  color: var(--ok);
}
.failed .icon,
.failed .dot,
.cancelled .icon,
.cancelled .dot {
  color: var(--error);
}
.queued .icon,
.queued .dot,
.empty .icon,
.empty .dot {
  color: var(--muted);
}
.name {
  font-weight: 600;
  white-space: nowrap;
}
.kind {
  margin-left: 0.4rem;
  font-size: 0.75rem;
  font-weight: 400;
  color: var(--muted);
}
.what {
  color: var(--muted);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}
.figures,
.activity {
  grid-column: 2 / 5;
  font-size: 0.8125rem;
  color: var(--muted);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
}
.activity {
  font-family: var(--mono);
}
</style>
