import { defineStore } from 'pinia'
import { useLayoutStore } from './layout'
import { computed, ref, watch } from 'vue'
import type { Events, MethodResult, PermissionMode, SessionSummary } from '../protocol/generated'
import { ProtocolError } from '../protocol/jsonrpc'
import { useConnectionStore } from './connection'
import { markIncognito } from './incognito'
import { useSessionTreeStore } from './sessionTree'

const PAGE = 200
const MAX_PAGES = 10
/** C-SES-2.c: keystrokes inside this window collapse into one server round trip. */
const SEARCH_DEBOUNCE_MS = 250
/** C-WEB-7.c: the biggest export page the server will cut (its own maximum). */
const EXPORT_PAGE_BYTES = 1_048_576

/** A `session.export` answer: the unpaged pair, or a page with its coordinates. */
type ExportPage = MethodResult<'session.export'> & {
  offset?: number
  nextOffset?: number
  total?: number
  more?: boolean
  revision?: string
}

/** One live share page, as `session.shares` lists it (C-WEB-3.e). */
export type SessionShareRow = MethodResult<'session.shares'>['items'][number]

/** Where $summary's session runs, when that is not $own (the server's root). */
export function directoryOf(summary: SessionSummary | undefined, own: string | null | undefined): string | undefined {
  const directory = summary?.root ?? summary?.cwd
  return directory === undefined || directory === null || directory === own ? undefined : directory
}

function stamp(summary: SessionSummary): string {
  return summary.updatedAt ?? summary.createdAt ?? ''
}

/**
 * The sessions index the sidebar lists: `session.list` on every handshake,
 * then kept current by the server-scope `session.created` / `updated` /
 * `deleted` events and by the status of the sessions this tab follows.
 */
export const useSessionsStore = defineStore('sessions', () => {
  const connection = useConnectionStore()
  const tree = useSessionTreeStore()
  const byId = ref<Record<string, SessionSummary>>({})
  /**
   * C-WEB-3.e: the cross-session live-share listing, in memory only. The
   * server's `session.shares` is the record — the token is never written to
   * any storage, so a revoke works even for a link this browser never made.
   */
  const sharesBySession = ref<Record<string, SessionShareRow[]>>({})
  const loading = ref(false)
  const error = ref<string | null>(null)
  const loaded = ref(false)
  /**
   * CW-DBA-7: the listing walk stops at PAGE x MAX_PAGES rows whatever the
   * server still has. The cap was silent until now; this ref says so out
   * loud so the UI can offer a real "more" affordance instead of letting a
   * 2001st session simply not exist. (Painting it is the sidebar lane's.)
   */
  const capped = ref(false)
  /**
   * C-SES-7.e: the archived tray is OFF by default — the server's default
   * `session.list` hides archived rows, and so does the sidebar until the
   * toggle asks for them. Toggling re-loads; it never client-side-sweeps a
   * cache the server already filtered.
   */
  const showArchived = ref(false)

  const items = computed(() =>
    Object.values(byId.value).sort((a, b) => stamp(b).localeCompare(stamp(a)) || a.id.localeCompare(b.id)),
  )

  function put(summary: SessionSummary): void {
    if (summary.ephemeral === true) markIncognito(summary.id)
    byId.value = { ...byId.value, [summary.id]: { ...byId.value[summary.id], ...summary } }
  }

  /**
   * $root's workspace host answered for the session, so there is a host to
   * close: the listing comes from the server's own process and cannot say.
   */
  function answeredBy(sessionId: string, root: string): void {
    const row = byId.value[sessionId]
    if (row !== undefined && row.root !== root) put({ ...row, root })
  }

  async function load(): Promise<void> {
    loading.value = true
    error.value = null
    capped.value = false
    try {
      const knownBefore = new Set(Object.keys(byId.value))
      const next: Record<string, SessionSummary> = {}
      await loadPages(next, {})
      if (showArchived.value) await loadPages(next, { archived: true })
      // CW-DBA-2: the walk took as long as it took; anything the events put
      // into the index in the meantime must not vanish under the page. Same
      // before-keys law as the approvals shelf: rows that appeared while the
      // request was in flight survive; a pre-existing row the server omits
      // is retired; a mid-flight update with a newer stamp beats the page's
      // older copy of the same row.
      for (const { id, ephemeral } of Object.values(next)) if (ephemeral === true) markIncognito(id)
      const merged = { ...next }
      for (const [id, summary] of Object.entries(byId.value)) {
        const pageCopy = merged[id]
        if (pageCopy === undefined) {
          if (!knownBefore.has(id)) merged[id] = summary
          continue
        }
        // An event's row does not say what only a listing does (its run counts).
        if (stamp(summary) > stamp(pageCopy)) merged[id] = { ...pageCopy, ...summary }
      }
      byId.value = merged
      loaded.value = true
      // Not awaited: the listing is complete without it, and must not wait on
      // another process to be painted.
      void refreshRunningRoots()
    } catch (failure) {
      error.value = failure instanceof Error ? failure.message : String(failure)
    } finally {
      loading.value = false
    }
  }

  /** Counting runs costs the server a look at every one on disk: asked only for a list that shows them. */
  function counted(): { runs?: true } {
    return tree.showNested ? { runs: true } : {}
  }

  watch(() => tree.showNested, (on) => {
    if (on && connection.connected) void load()
  })

  /**
   * One `session.list` paging walk (C-WEB-7.c's cursor law), merged into
   * $into. $extra carries the tray request (`{ archived: true }`); the
   * default walk is the live listing, exactly as it always was.
   *
   * @param extra additional params for every page of this walk
   */
  async function loadPages(into: Record<string, SessionSummary>, extra: Record<string, unknown>): Promise<void> {
    let cursor: string | null = null
    for (let page = 0; page < MAX_PAGES; page++) {
      const result: { items: SessionSummary[]; nextCursor: string | null } = await connection.request(
        'session.list',
        { limit: PAGE, pinnedFirst: true, ...(cursor === null ? {} : { cursor }), ...counted(), ...extra },
      )
      for (const summary of result.items) into[summary.id] = summary
      cursor = result.nextCursor
      if (cursor === null) break
    }
    // CW-DBA-7: reaching here with a live cursor means the budget ran out,
    // not the listing — the server still has rows we never asked for.
    if (cursor !== null) capped.value = true
  }

  /** C-SES-7.e: show or hide the archived tray; the index follows the server on the reload. */
  async function setShowArchived(on: boolean): Promise<void> {
    if (showArchived.value === on) return
    showArchived.value = on
    await load()
  }

  /**
   * Bring the rows of every other directory with a running workspace host up
   * to date. The server's own listing covers every directory, but only a
   * session's own process knows whether it is open and what its turn is doing
   * — and asking that process is also what subscribes this tab to its session
   * events. Best effort: a host that cannot answer leaves the row as listed.
   */
  async function refreshRunningRoots(): Promise<void> {
    try {
      const workspaces = await connection.request('workspace.list', {})
      const others = workspaces.items.filter((workspace) => !workspace.primary && workspace.running)
      // CW-DBA-11: the roots are independent reads, not a chain — one
      // flight instead of N+1 round trips behind every handshake.
      await Promise.all(others.map(async (workspace) => {
        try {
          const result = await connection.request('session.list', { limit: PAGE, root: workspace.root, ...counted() })
          for (const summary of result.items) put({ ...summary, root: summary.root ?? workspace.root })
        } catch {
          // Best effort: see above.
        }
      }))
    } catch {
      // A viewer may not list workspaces; the server's own listing stands.
    }
  }

  /**
   * The directory a session belongs to, when it is not the server's own —
   * undefined otherwise, so it can be sent as an optional `root` as it is.
   * `root` is the gateway's word (a workspace host answered for the row);
   * `cwd` is the row's own, known before any host runs.
   */
  function rootOf(sessionId: string): string | undefined {
    return directoryOf(byId.value[sessionId], connection.hello?.server.root)
  }

  /**
   * C-SES-7.e: `ephemeral: true` starts an incognito session — the server
   * keeps no row for it, nothing it produces reaches the transcript store,
   * the usage ledger, or the settle passes, and the hub drops it on close.
   * The answering row rides the index for this client until then.
   */
  async function create(options: { name?: string; permissionMode?: PermissionMode; root?: string; ephemeral?: boolean } = {}): Promise<SessionSummary> {
    const summary = await connection.request('session.create', options)
    put(summary)
    return summary
  }

  /**
   * C-SES-7.e: apply an answered or announced summary with the tray law —
   * an archived row while the tray is hidden leaves the index (the server
   * would not list it on the next load either); everything else merges.
   */
  function applyArchived(summary: SessionSummary): void {
    if (summary.archived === true && showArchived.value === false) drop(summary.id)
    else put(summary)
  }

  /** C-SES-7.e: hide the session from the live listing (server-side; the row keeps its transcript). */
  async function archive(sessionId: string): Promise<SessionSummary> {
    const summary = await connection.request('session.archive', { sessionId })
    applyArchived(summary)
    return summary
  }

  /** C-SES-7.e: restore an archived session to the live listing. */
  async function unarchive(sessionId: string): Promise<SessionSummary> {
    const summary = await connection.request('session.unarchive', { sessionId })
    applyArchived(summary)
    return summary
  }

  async function rename(sessionId: string, name: string): Promise<void> {
    await connection.request('session.rename', { sessionId, name })
    const current = byId.value[sessionId]
    if (current) put({ ...current, name })
  }

  /** The state wanted, not a toggle; the answer carries it back. */
  async function pin(sessionId: string, pinned: boolean): Promise<void> {
    put(await connection.request('session.pin', { sessionId, pinned }))
  }

  /** While a turn runs the server refuses with `turn_running`, unless $force stops it first. */
  async function remove(sessionId: string, force = false): Promise<void> {
    await connection.request('session.delete', force ? { sessionId, force } : { sessionId })
    drop(sessionId)
  }

  /**
   * MA-12: everything this browser recorded about a session that is now
   * gone. The layout store is reached at call time (not at module top) so
   * the two stores' import cycle stays runtime-only; instantiating an
   * unregistered store simply means this tab held nothing to forget.
   */
  function forgetSessionRecords(sessionId: string): void {
    try {
      useLayoutStore().forget(sessionId)
    } catch {
      // no pinia in scope: this tab never opened the layout store, so it
      // holds no live draft for the id (a stored row cannot exist without
      // the store having run at some point in this profile).
    }
  }

  /** WEB-1a: fork on the server; the fresh summary joins the index like a created one. */
  async function fork(sessionId: string): Promise<SessionSummary> {
    const summary = await connection.request('session.fork', { sessionId })
    put(summary)
    return summary
  }

  /**
   * WEB-1a: close the session. The server keeps it listed with a closed
   * status (a `session.status` event would say the same; the local stamp is
   * what makes the row honest before the round trip comes back).
   */
  async function close(sessionId: string): Promise<void> {
    await connection.request('session.close', { sessionId })
    const current = byId.value[sessionId]
    if (current) put({ ...current, status: 'closed' })
  }

  /**
   * WEB-1a: the transcript rendered server-side, in the format asked for.
   *
   * C-WEB-7.c (WEB-1-P2): a long transcript no longer rides one frame. The
   * walk asks for `limit`-sized byte pages, advances by the server's
   * `nextOffset` (a client never byte-counts text JSON substitution may
   * rewrite in transit), and echoes the first page's `revision` from page 2
   * on so pages from two renders can never splice: a session that changed
   * mid-walk answers `export_changed`, and the whole walk restarts once from
   * offset 0. A second conflict rethrows — SessionSidebar's existing error
   * line is where it surfaces. An answer without `more` (any pre-paging
   * server, and every test double) joins as the single page it is, so the
   * `{ format, content }` seam this store always offered is unchanged.
   */
  async function exportTranscript(sessionId: string, format: 'markdown' | 'json' | 'text'): Promise<{ format: string; content: string }> {
    const parts: string[] = []
    let offset = 0
    let revision: string | undefined
    let restarted = false
    for (;;) {
      let page: ExportPage
      try {
        page = (await connection.request('session.export', {
          sessionId,
          format,
          offset,
          limit: EXPORT_PAGE_BYTES,
          ...(revision === undefined ? {} : { revision }),
        })) as ExportPage
      } catch (error) {
        if (error instanceof ProtocolError && error.kind === 'export_changed' && !restarted) {
          restarted = true
          parts.length = 0
          offset = 0
          revision = undefined
          continue
        }
        throw error
      }
      parts.push(page.content)
      if (!page.more) {
        return { format, content: parts.join('') }
      }
      const next = page.nextOffset ?? 0
      if (next <= offset) {
        throw new Error('session.export answered `more` without advancing its offset')
      }
      offset = next
      if (page.revision !== undefined) {
        revision = page.revision
      }
    }
  }

  /**
   * C-WEB-3.e: re-read the server's live share pages. Best effort: a refused
   * or unanswered listing keeps the previous map (a fresh connection has
   * nothing to hide); the menu only ever offers revoke for rows the server
   * listed, so it cannot get ahead of the truth on its own.
   */
  async function loadShares(): Promise<void> {
    try {
      const result = await connection.request('session.shares', {})
      const next: Record<string, SessionShareRow[]> = {}
      for (const row of result.items) {
        const rows = next[row.sessionId]
        if (rows) rows.push(row)
        else next[row.sessionId] = [row]
      }
      sharesBySession.value = next
    } catch {
      // Listing is a read: a server that refuses it simply shows no items.
    }
  }

  /**
   * C-WEB-3.e: publish the share snapshot. The full token arrives
   * only in this response and renders straight into the dialog — the listing
   * re-read rides behind it and nothing here touches web storage.
   */
  async function share(sessionId: string, days?: number): Promise<MethodResult<'session.share'>> {
    const result = await connection.request('session.share', days === undefined ? { sessionId } : { sessionId, days })
    void loadShares()
    return result
  }

  /** C-WEB-3.e: revoke one share page by its full token; false means it was already gone. */
  async function unshare(token: string): Promise<boolean> {
    const result = await connection.request('session.unshare', { token })
    void loadShares()
    return result.revoked
  }

  /**
   * C-WEB-3.d: stop a non-primary root's workspace host (`workspace.close`)
   * and reload the index. Its sessions stay listed — the server's own listing
   * covers every directory — and keep their drafts; their tabs close, because
   * an open one would follow its session again and start the host right back
   * up. While one of the host's turns runs the server refuses with
   * `turn_running` — that throws here before anything changes; the sidebar's
   * second confirm retries with `force`.
   */
  async function closeRoot(root: string, force = false): Promise<void> {
    await connection.request('workspace.close', force ? { root, force: true } : { root })
    for (const [id, summary] of Object.entries(byId.value)) {
      if (summary.root === root) useLayoutStore().closeTab(id)
    }
    await load()
  }

  function drop(sessionId: string): void {
    const next = { ...byId.value }
    delete next[sessionId]
    byId.value = next
    if (searchResults.value !== null) searchResults.value = searchResults.value.filter((hit) => hit.id !== sessionId)
    forgetSessionRecords(sessionId)
  }

  /**
   * C-SES-2.c: the sidebar's filter is a SERVER search, not a client-side
   * sweep over whatever the last full page cached — typing routes through
   * `session.list {find}`: the sessions with the words in their name, then the
   * ones that said them, each with the snippet. Keystrokes
   * inside SEARCH_DEBOUNCE_MS collapse to one round trip, and a result that
   * loses the race to a newer query (or a clear) is dropped.
   *
   * `searchResults` is null while no query is active — the sidebar lists the
   * full index then; while one is active it lists exactly what the server
   * ranked. The server's own listing covers every directory, so one query
   * finds the sessions of every open project; the archived ones are a listing
   * of their own and are asked for beside it while the tray is shown, after
   * the live ones. A failed query drops that contract's stale half: the previous
   * ranking is cleared and the refusal lands in `searchError` (m37).
   */
  const searchResults = ref<SessionSummary[] | null>(null)
  /** The last search found more than it lists. */
  const searchCapped = ref(false)
  const searching = ref(false)
  /**
   * m37: a failed search lands its refusal here as a message string — the
   * same idiom as session.ts's `olderError` and load()'s catch above. The
   * store never throws at the component; there is one honest source to read.
   */
  const searchError = ref<string | null>(null)
  let searchTimer: ReturnType<typeof setTimeout> | null = null
  let searchSeq = 0

  /** $nested also finds sub-agent sessions, which name the session they ran for. */
  function search(query: string, nested = false): void {
    if (searchTimer !== null) {
      clearTimeout(searchTimer)
      searchTimer = null
    }
    const term = query.trim()
    if (term === '') {
      searchSeq++
      searchResults.value = null
      searchCapped.value = false
      searchError.value = null
      searching.value = false
      return
    }
    searching.value = true
    searchSeq++
    searchError.value = null
    const seq = searchSeq
    searchTimer = setTimeout(() => {
      searchTimer = null
      void (async () => {
        try {
          const asked = { limit: PAGE, find: term, pinnedFirst: true, ...(nested ? { nested, runs: nested } : {}) }
          const found = await Promise.all([
            connection.request('session.list', asked),
            ...(showArchived.value ? [connection.request('session.list', { ...asked, archived: true })] : []),
          ])
          if (seq !== searchSeq) return
          searchResults.value = found.flatMap((result) => result.items)
          searchCapped.value = found.some((result) => result.nextCursor !== null)
        } catch (failure) {
          if (seq !== searchSeq) return
          // m37: a failed query must not keep the PREVIOUS query's ranking
          // painted under the new term. Clearing lets the sidebar's existing
          // empty affordance take over honestly; the index itself is
          // untouched either way. The refusal lands as a message string per
          // the `olderError` idiom — never thrown at the component.
          searchResults.value = []
          searchCapped.value = false
          searchError.value = failure instanceof Error ? failure.message : String(failure)
        } finally {
          if (seq === searchSeq) searching.value = false
        }
      })()
    }, SEARCH_DEBOUNCE_MS)
  }

  /**
   * STEP-37 (candy-code-web-038): sign-out erasure for the in-memory index —
   * the sessions list, the live-share rows (bearer tokens, never persisted,
   * so this map is the only copy the browser holds), and the search state
   * behind them. The fresh handshake's `session.list` re-reads whatever the
   * next principal is owed; until then this tab lists nobody's sessions.
   * `showArchived` is a view preference, not principal state, and stays.
   */
  function clearIndex(): void {
    byId.value = {}
    sharesBySession.value = {}
    loaded.value = false
    capped.value = false
    error.value = null
    loading.value = false
    // A queued or in-flight search belongs to the dead principal: cancel the
    // debounce and bump the sequence so its answer is stale before it lands.
    searchSeq++
    if (searchTimer !== null) {
      clearTimeout(searchTimer)
      searchTimer = null
    }
    searchResults.value = null
    searchCapped.value = false
    searching.value = false
    searchError.value = null
  }

  connection.onHello(() => {
    void load()
    void loadShares()
  })

  connection.onEvent((envelope) => {
    switch (envelope.type) {
      case 'session.created':
      case 'session.updated': {
        const data = envelope.data as unknown as Events['session.created']
        // The gateway names the relaying host on the envelope, not on the row.
        const summary = envelope.root === undefined ? data : { ...data, root: data.root ?? envelope.root }
        // C-SES-7.e: another client's incognito session rides no server row,
        // so this index must not grow one either — it would vanish on reload.
        // An archived row follows the tray law (applied below).
        if (summary.ephemeral !== true) applyArchived(summary)
        break
      }
      case 'session.deleted':
        drop((envelope.data as unknown as Events['session.deleted']).id)
        // C-SES-3 voids a session's share pages when it is deleted; the
        // listing follows the server rather than guessing locally.
        void loadShares()
        break
      case 'session.status': {
        const current = envelope.sessionId === null ? undefined : byId.value[envelope.sessionId]
        if (current) put({ ...current, status: (envelope.data as unknown as Events['session.status']).status })
        break
      }
      case 'message.created': {
        const current = envelope.sessionId === null ? undefined : byId.value[envelope.sessionId]
        const data = envelope.data as unknown as Events['message.created']
        // Only what was sent as a prompt: not a command's echo, nor what a `!cmd` printed.
        if (current && data.checkpoint === true) {
          put({ ...current, preview: data.content.slice(0, 200), updatedAt: new Date(envelope.ts).toISOString().replace('T', ' ').slice(0, 19) })
        }
        break
      }
    }
  })

  return {
    byId,
    items,
    loading,
    loaded,
    error,
    capped,
    // M-20: publish the walk cap (PAGE x MAX_PAGES) so the sidebar can announce
    // truncation with the real number instead of duplicating the arithmetic.
    listCap: PAGE * MAX_PAGES,
    showArchived,
    searchResults,
    searchCapped,
    searching,
    searchError,
    sharesBySession,
    load,
    setShowArchived,
    search,
    create,
    archive,
    unarchive,
    rename,
    pin,
    remove,
    fork,
    close,
    exportTranscript,
    loadShares,
    share,
    unshare,
    closeRoot,
    clearIndex,
    rootOf,
    answeredBy,
  }
})
