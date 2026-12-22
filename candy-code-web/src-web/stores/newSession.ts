import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { MethodResult, SessionSummary } from '../protocol/generated'
import { t } from '../lib/i18n'
import { useConnectionStore } from './connection'
import { describe } from './session'
import { useSessionsStore } from './sessions'

export type DirListing = MethodResult<'fs.listDirs'>
export type RecentDirectory = MethodResult<'workspace.recent'>['items'][number]

/**
 * "New session", wherever it is clicked (sidebar, dashboard, grid, palette).
 *
 * Where the server lets this client pick a directory (`server.hello`'s
 * `features.dirBrowse.enabled`: by default on a server only this machine can
 * reach) it first opens the directory picker (DirectoryPicker.vue, mounted
 * once in App.vue) and resolves with the session started in the picked
 * directory — or null when the picker was cancelled. Without the capability
 * it starts a session on the server's own root at once, and `hint` says so.
 */
export const useNewSessionStore = defineStore('newSession', () => {
  const connection = useConnectionStore()
  const sessions = useSessionsStore()
  const pickerOpen = ref(false)
  const starting = ref(false)
  const error = ref<string | null>(null)
  let settle: ((summary: SessionSummary | null) => void) | null = null
  /** C-SES-7.e: the incognito choice made at `start()`, kept until the picker resolves. */
  let pendingIncognito = false

  /** Whether the server lets a client pick the directory a session starts in. */
  const canBrowse = computed(() => connection.hello?.features.dirBrowse?.enabled === true)
  /** The directory picking is confined to. */
  const browseRoot = computed(() => connection.hello?.features.dirBrowse?.root ?? null)
  /** The server's own project root. */
  const serverRoot = computed(() => connection.hello?.server.root ?? null)
  /** The tooltip of a "New" button that will not ask: the directory it uses, and why there is no choice where the server says. */
  const hint = computed(() => {
    if (canBrowse.value || serverRoot.value === null) return undefined
    const reason = connection.hello?.features.dirBrowse?.reason ?? null
    return t('web.chrome.sidebar.new_in', { root: serverRoot.value }) + (reason === null ? '' : `\n\n${reason}`)
  })

  /**
   * Start a session: through the picker when the server offers one.
   * C-SES-7.e: `incognito` rides `session.create {ephemeral:true}` on
   * whichever path resolves — picked directory or the server's own root.
   * The picker resolves later than the call, so the choice waits here.
   */
  function start(incognito = false): Promise<SessionSummary | null> {
    pendingIncognito = incognito
    if (!canBrowse.value) return sessions.create(incognito ? { ephemeral: true } : {})
    settle?.(null)
    error.value = null
    pickerOpen.value = true
    return new Promise((resolve) => {
      settle = resolve
    })
  }

  /** List one directory under the browse root (`fs.listDirs`), or the names in it containing $filter. */
  function list(path: string | null, showHidden: boolean, filter = ''): Promise<DirListing> {
    return connection.request('fs.listDirs', {
      ...(path === null ? {} : { path }),
      showHidden,
      ...(filter === '' ? {} : { filter }),
    })
  }

  /**
   * The directories sessions ran in, newest first (`workspace.recent`). It is
   * a shortcut: when it cannot be had, the picker works without it.
   */
  async function recent(): Promise<RecentDirectory[]> {
    try {
      return (await connection.request('workspace.recent', {})).items
    } catch {
      return []
    }
  }

  /**
   * Start the session in $root: open its workspace (the server re-checks the
   * browse root), then create the session there. The server's own root is
   * its primary workspace, and the session simply the server's own.
   */
  async function startIn(root: string): Promise<SessionSummary> {
    starting.value = true
    error.value = null
    try {
      const opened = await connection.request('workspace.open', { root, browse: true })
      const summary = await sessions.create({
        ...(opened.primary ? {} : { root: opened.root }),
        ...(pendingIncognito ? { ephemeral: true } : {}),
      })
      finish(summary)
      return summary
    } catch (failure) {
      error.value = describe(failure)
      throw failure
    } finally {
      starting.value = false
    }
  }

  function cancel(): void {
    finish(null)
  }

  function finish(summary: SessionSummary | null): void {
    pickerOpen.value = false
    pendingIncognito = false
    const resolve = settle
    settle = null
    resolve?.(summary)
  }

  return { pickerOpen, starting, error, canBrowse, browseRoot, serverRoot, hint, start, list, recent, startIn, cancel }
})
