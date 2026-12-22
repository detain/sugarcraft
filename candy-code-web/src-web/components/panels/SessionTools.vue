<script setup lang="ts">
import { useBackgroundStore } from '../../stores/agents/background'
import { useTodosStore } from '../../stores/agents/todos'
import { useWorkflowsStore } from '../../stores/agents/workflows'
import { useContextSourcesStore } from '../../stores/contextSources'
import { useInstructionEditStore } from '../../stores/instructionEdit'
import CommandPalette from './CommandPalette.vue'
import InstructionEditor from './InstructionEditor.vue'
import SidePanels from './SidePanels.vue'

/**
 * Everything roadmap O-6c adds around a session, mounted once by the shell:
 * the side panels, the command palette and the instruction file being edited,
 * which goes on when the panel it was opened from is closed. All are overlays,
 * so the page layout around them is unchanged. The stores that follow server-wide
 * events are created here, up front, so they hear the first handshake.
 */
defineProps<{ activeId: string | null }>()

useBackgroundStore()
useWorkflowsStore()
useTodosStore()
const instruction = useInstructionEditStore()
const context = useContextSourcesStore()

/** The file is another one than was listed: measure again what the panel shows. */
function relist(): void {
  if (context.sessionId !== null) void context.load(context.sessionId)
}
</script>

<template>
  <SidePanels :session-id="activeId" />
  <CommandPalette :session-id="activeId" />
  <InstructionEditor
    v-if="instruction.target !== null"
    :session-id="instruction.target.sessionId"
    :entry="instruction.target.entry"
    :path="instruction.target.path"
    :tier="instruction.target.tier"
    @close="instruction.close()"
    @stale="relist"
  />
</template>
