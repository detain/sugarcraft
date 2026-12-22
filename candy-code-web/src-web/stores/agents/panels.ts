import { defineStore } from 'pinia'
import { ref, watch } from 'vue'
import { t } from '../../lib/i18n'
import { readJson, writeJson } from '../storage'

export const PANELS = ['agents', 'todo', 'background', 'workflows', 'memory', 'rules', 'catalog', 'changes', 'files', 'context', 'generate', 'usage'] as const
export type PanelName = (typeof PANELS)[number]

const LABELS: Record<PanelName, () => string> = {
  agents: () => t('web.chrome.panels.name_agents'),
  todo: () => t('web.chrome.panels.name_todo'),
  background: () => t('web.chrome.panels.name_background'),
  workflows: () => t('web.chrome.panels.name_workflows'),
  memory: () => t('web.chrome.panels.name_memory'),
  rules: () => t('web.chrome.panels.name_rules'),
  catalog: () => t('web.chrome.panels.name_catalog'),
  changes: () => t('web.chrome.panels.name_changes'),
  files: () => t('web.chrome.panels.name_files'),
  context: () => t('web.chrome.panels.name_context'),
  generate: () => t('web.chrome.panels.name_generate'),
  usage: () => t('web.chrome.panels.name_usage'),
}

export function panelLabel(panel: PanelName): string {
  return LABELS[panel]()
}

/**
 * Which of the session's side panels is showing (roadmap O-6c): the drawer
 * open or shut, its tab, the agent view open in it, and the command palette.
 * The drawer and its tab are per-viewer conveniences kept in localStorage;
 * the session they show is the one on screen.
 */
export const usePanelsStore = defineStore('panels', () => {
  const open = ref<boolean>(readJson<boolean>('panels.open', false))
  const stored = readJson<string>('panels.active', 'agents')
  const active = ref<PanelName>((PANELS as readonly string[]).includes(stored) ? (stored as PanelName) : 'agents')
  /** The session the panels show (the one on screen), set by the drawer. */
  const sessionId = ref<string | null>(null)
  /** The run whose agent view is open in the Agents panel. */
  const agentId = ref<string | null>(null)
  const paletteOpen = ref(false)

  watch(open, (value) => writeJson('panels.open', value))
  watch(active, (value) => writeJson('panels.active', value))
  watch(sessionId, (next, previous) => {
    // A run belongs to its session: another session closes its view.
    if (previous !== null && next !== previous) agentId.value = null
    // At once: openAgent() may name the session and its run in one go.
  }, { flush: 'sync' })

  function toggle(value?: boolean): void {
    open.value = value ?? !open.value
  }

  function show(panel: PanelName): void {
    active.value = panel
    open.value = true
  }

  /** Open run $id's agent view, in the session on screen or in the one coming on screen. */
  function openAgent(id: string, session?: string): void {
    if (session !== undefined) sessionId.value = session
    agentId.value = id
    show('agents')
  }

  function closeAgent(): void {
    agentId.value = null
  }

  function togglePalette(value?: boolean): void {
    paletteOpen.value = value ?? !paletteOpen.value
  }

  return { open, active, sessionId, agentId, paletteOpen, toggle, show, openAgent, closeAgent, togglePalette }
})
