import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { MemoryEntry, MethodResult } from '../../protocol/generated'
import { useConnectionStore } from '../connection'
import { describe } from '../session'

export const MEMORY_SCOPES = ['user', 'project', 'agent'] as const
export type MemoryScope = (typeof MEMORY_SCOPES)[number]

/** What `memory.add` did: where the note landed, and whether a project note had to fall back. */
export type MemoryAddResult = MethodResult<'memory.add'>

/** One `memory.log` row: a home-store commit `memory.undo` can restore. */
export type MemoryRevision = MethodResult<'memory.log'>['items'][number]

/** What `memory.undo` did: the revision restored, and the commit that recorded it. */
export type MemoryUndoResult = MethodResult<'memory.undo'>

/**
 * The notes `/memory` keeps (roadmap O-6c, `memory.*`): one scope's notes at
 * a time, a search across every scope, and add / edit / delete. Notes belong
 * to a project, not a session, so the list is that of the project the session
 * on screen runs in: every request names that session, and the server answers
 * from its directory ({@see show}).
 * Since ISS-020 the server routes through the same MemoryWriter `/memory`
 * uses: a `project` listing carries both the repository store (the repo-local
 * memory directory, shared through the checkout) and the home store, each row
 * badged with its `source`, and an add reports where its note actually landed.
 */
export const useMemoryStore = defineStore('memory', () => {
  const connection = useConnectionStore()
  const scope = ref<MemoryScope>('project')
  const entries = ref<MemoryEntry[]>([])
  /** The scope `entries` holds every note of; null while it does not: a search, or no answer yet. */
  const complete = ref<MemoryScope | null>(null)
  const query = ref('')
  const loading = ref(false)
  const historyLoading = ref(false)
  const revisions = ref<MemoryRevision[]>([])
  const error = ref<string | null>(null)
  /** The session on screen; null asks for the notes of the server's own project. */
  const sessionId = ref<string | null>(null)
  // A slow answer for the project or scope left behind must not land under the
  // one now shown, neither as a list nor as an error.
  let listing = 0
  let logging = 0

  function named(): { sessionId?: string } {
    return sessionId.value === null ? {} : { sessionId: sessionId.value }
  }

  /**
   * Show the notes of $id's project. Another session's are taken off the
   * screen first: a row acted on is always one of the project it is sent to.
   */
  async function show(id: string | null): Promise<void> {
    if (id !== sessionId.value) {
      sessionId.value = id
      entries.value = []
      complete.value = null
      revisions.value = []
      error.value = null
      logging++
      historyLoading.value = false
    }
    await load()
  }

  async function load(next: MemoryScope = scope.value): Promise<void> {
    scope.value = next
    query.value = ''
    await list(async () => (await connection.request('memory.list', { ...named(), scope: next })).items, next)
  }

  async function list(ask: () => Promise<MemoryEntry[]>, all: MemoryScope | null = null): Promise<void> {
    const mine = ++listing
    if (complete.value !== all) complete.value = null
    loading.value = true
    try {
      const items = await ask()
      if (mine !== listing) return
      entries.value = items
      complete.value = all
      error.value = null
    } catch (failure) {
      if (mine === listing) error.value = describe(failure)
    } finally {
      if (mine === listing) loading.value = false
    }
  }

  async function search(text: string): Promise<void> {
    query.value = text.trim()
    if (query.value === '') return load()
    await list(async () => (await connection.request('memory.search', { ...named(), query: query.value, limit: 100 })).items)
  }

  async function reload(): Promise<void> {
    await (query.value === '' ? load() : search(query.value))
  }

  async function add(content: string, tags: string[] = []): Promise<MemoryAddResult> {
    const result = await connection.request('memory.add', { ...named(), content, scope: scope.value, ...(tags.length === 0 ? {} : { tags }) })
    await reload()
    return result
  }

  async function edit(id: string, content: string): Promise<void> {
    await connection.request('memory.edit', { ...named(), id, content })
    await reload()
  }

  async function remove(id: string): Promise<void> {
    await connection.request('memory.delete', { ...named(), id })
    entries.value = entries.value.filter((entry) => entry.id !== id)
  }

  /**
   * The home store's commit history, newest first — the revisions `undo`
   * names. Like `/memory log`, `memory.log` commits pending changes first,
   * so the history ends at what is on disk now; that is also why the panel
   * opens this tab on demand rather than loading it on every mount.
   */
  async function log(limit?: number): Promise<void> {
    const mine = ++logging
    historyLoading.value = true
    try {
      const { items } = await connection.request('memory.log', { ...named(), ...(limit === undefined ? {} : { limit }) })
      if (mine !== logging) return
      revisions.value = items
      error.value = null
    } catch (failure) {
      if (mine === logging) error.value = describe(failure)
    } finally {
      if (mine === logging) historyLoading.value = false
    }
  }

  /**
   * Restore the home store to `revision` (omitted: the state before its
   * newest commit); the restore is itself recorded as a new commit. The
   * notes on disk changed with it, so the current scope list reloads.
   */
  async function undo(revision?: string): Promise<MemoryUndoResult> {
    const result = await connection.request('memory.undo', { ...named(), ...(revision === undefined ? {} : { revision }) })
    await reload()
    return result
  }

  // A change the connection broke under shows here, or does not.
  connection.onHello(() => {
    if (complete.value !== null || query.value !== '') void reload()
  })

  return { sessionId, show, scope, entries, complete, query, loading, error, revisions, historyLoading, load, search, add, edit, remove, log, undo }
})
