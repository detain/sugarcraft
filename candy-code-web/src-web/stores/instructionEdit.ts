import { defineStore } from 'pinia'
import { ref } from 'vue'
import { onKeyErased } from './storage'

/** An instruction file as the Context panel listed it, and the session it was listed for. */
export interface InstructionTarget {
  sessionId: string
  entry: string
  path: string
  tier: 'project' | 'personal'
}

/**
 * The instruction file open for editing. Kept beside the panel that opens it
 * and not in it: the drawer can close, show another tab or another session
 * while the edit goes on.
 */
export const useInstructionEditStore = defineStore('instructionEdit', () => {
  const target = ref<InstructionTarget | null>(null)

  /** One file at a time: another is not opened over an edit that is going on. */
  function open(file: InstructionTarget): void {
    target.value ??= file
  }

  function close(): void {
    target.value = null
  }

  onKeyErased('drafts', close)

  return { target, open, close }
})
