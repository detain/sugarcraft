/**
 * Per-viewer conveniences in localStorage — drafts, layout, theme. Every
 * access is guarded: storage can be absent, full or blocked (private mode,
 * cleared site data), and the UI must work the same without it. The token is
 * never kept here; the one secret that is (the login secret, ISS-007, stored
 * by `protocol/auth.ts` under its own key) is origin-scoped, minted by this
 * very sign-in, and useless without the HttpOnly cookie beside it.
 *
 * What somebody typed — the drafts map, the prompt-history ring and the
 * messages under way — belongs to who typed it: it is stored under the account the server names at a
 * sign-in (`candy-code-web:<account>/drafts`). The same account finds it again
 * after any sign-in, whatever happened to the owner token; another one gets a
 * place of its own, and what is stored for the first stays there, not shown.
 * Signing out deletes what the account that signs out has stored, and no
 * other's. `enterCacheScope()` and `dropCacheScope()` are the two transitions.
 *
 * A page the server has not let in yet reads none of it: what is stored may be
 * somebody else's than who sits here now. A server that names no account gives
 * every sign-in a place of its own, never found again.
 */
const PREFIX = 'candy-code-web:'

/** Whose tab state is stored; gone after a sign-out. */
export const SCOPE_POINTER = PREFIX + 'cacheScope'

/** A minted scope must be path-safe inside a localStorage name. */
const SCOPE_PATTERN = /^[A-Za-z0-9_-]{1,64}$/

/** The logical keys holding text one principal typed; stored under the scope. */
const SCOPED_KEYS = new Set(['drafts', 'promptHistory', 'sends'])

/** Everything one principal left behind that is not a preference. */
const PRINCIPAL_KEYS = ['drafts', 'promptHistory', 'sends', 'tabs', 'lastSession', 'focused']

/** Whose bucket this page uses, from the moment the server let it in: another tab may let in somebody else. */
let pageScope: string | null = null
/** Where a page writes before that. */
let ephemeralScope: string | null = null

/** What a minted name starts with: nobody comes back to such a bucket. */
const NOBODY = 'nobody-'
/** Also the names that were minted for every sign-in before there were accounts. */
const NOBODYS = /^(nobody-.*|[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}|[0-9a-f]{32})$/

function mintScope(): string {
  try {
    const uuid = globalThis.crypto?.randomUUID?.()
    if (typeof uuid === 'string' && SCOPE_PATTERN.test(NOBODY + uuid)) return NOBODY + uuid
  } catch {
    // no WebCrypto: the Math.random fallback below
  }
  let hex = ''
  while (hex.length < 32) hex += Math.floor(Math.random() * 0x10000).toString(16).padStart(4, '0')
  return NOBODY + hex
}

/**
 * The scope segment the cache keys resolve to RIGHT NOW: the account this page
 * was let in as; before that a per-page one that is nobody else's to read.
 */
function currentScope(): string {
  return pageScope ?? (ephemeralScope ??= mintScope())
}

/** The localStorage name a logical key resolves to under the current scope. */
function physical(key: string): string {
  return SCOPED_KEYS.has(key) ? `${PREFIX}${currentScope()}/${key}` : PREFIX + key
}

export function readJson<T>(key: string, fallback: T): T {
  try {
    const raw = globalThis.localStorage?.getItem(physical(key))
    return raw === null || raw === undefined ? fallback : (JSON.parse(raw) as T)
  } catch {
    return fallback
  }
}

export function writeJson(key: string, value: unknown): boolean {
  try {
    globalThis.localStorage?.setItem(physical(key), JSON.stringify(value))
    return true
  } catch {
    // storage full or blocked: a convenience lost, nothing more. The return
    // value lets the holders that persist user-typed text — the drafts map
    // and the prompt history ring (CW-DBA-4) — show that their memory and
    // the disk have diverged.
    return false
  }
}

/** The stored pointer itself, or null when nobody is signed in with storage of their own. */
export function cacheScope(): string | null {
  try {
    return globalThis.localStorage?.getItem(SCOPE_POINTER) ?? null
  } catch {
    return null
  }
}

/** The `localStorage` name for a wrapper key, exactly as the `storage` event reports it. */
export function storageKey(key: string): string {
  return physical(key)
}

/**
 * Whether a `storage` event's key names THIS logical key's stored copy: the
 * name resolving live, or the bare pre-namespacing copy. Cross-tab watchers
 * MUST compare per event, never against a name captured at module or setup
 * time — a sign-in moves the name.
 * What happens in another account's bucket is not this page's.
 */
export function physicalKeyMatches(key: string, eventKey: string): boolean {
  return eventKey === physical(key) || eventKey === PREFIX + key
}

/** Drop a stored key entirely — the way out for anything a viewer recorded. */
export function removeJson(key: string): void {
  try {
    globalThis.localStorage?.removeItem(physical(key))
  } catch {
    // nothing to clear if storage is blocked
  }
}

/**
 * In-tab erasure bus (the `storage` event never fires in the tab that made
 * the change): `eraseKey` drops the stored copy AND tells this tab's live
 * holders, so a pending debounced writer cannot resurrect what sign-out
 * just deleted. Cross-tab removals arrive over the real `storage` event.
 */
const eraseWatchers = new Map<string, Set<() => void>>()

export function onKeyErased(key: string, listener: () => void): () => void {
  const set = eraseWatchers.get(key) ?? new Set<() => void>()
  set.add(listener)
  eraseWatchers.set(key, set)
  return () => {
    set.delete(listener)
  }
}

export function eraseKey(key: string): void {
  removeJson(key)
  fireErase(key)
}

/** Tell this tab's live holders that a key is gone (the disk sweep is theirs to skip). */
function fireErase(key: string): void {
  for (const listener of [...(eraseWatchers.get(key) ?? [])]) listener()
}

/** What a holder of an account's text does when this page changes hands; both name the account's bucket. */
export interface ScopeHolder {
  /** The page is still $scope's: store what is not stored yet. */
  leave?: (scope: string) => void
  /**
   * The page is $scope's now: take up what is stored. What the last account
   * held in memory is forgotten by then; what is still there was typed on this
   * page before the server let it in.
   */
  enter?: (scope: string) => void
}

const scopeHolders = new Set<ScopeHolder>()

export function onScopeChange(holder: ScopeHolder): void {
  scopeHolders.add(holder)
}

/** Delete the buckets $goes picks by their name. */
function sweepBuckets(goes: (scope: string) => boolean): void {
  try {
    const store = globalThis.localStorage
    if (!store) return
    for (let i = store.length - 1; i >= 0; i -= 1) {
      const name = store.key(i)
      if (name === null || !name.startsWith(PREFIX)) continue
      const slash = name.indexOf('/')
      if (slash !== -1 && goes(name.slice(PREFIX.length, slash))) store.removeItem(name)
    }
  } catch {
    // storage blocked: the scope is a memory-only luxury in that browser anyway
  }
}

/** The tab state, which is stored for whoever the pointer names, and the copies from before there were buckets. */
function sweepBare(): void {
  try {
    for (const key of PRINCIPAL_KEYS) globalThis.localStorage?.removeItem(PREFIX + key)
  } catch {
    // ditto
  }
}

/**
 * The server let this page in as $account (null: it names nobody). The same
 * account goes on with everything it left; another one finds what is stored for
 * it, and nothing of the one before, whose text stays stored. $known: with the
 * sign-in this browser already had, so what is stored without an account's name
 * is of the same operator, and gets the name. Called before a new sign-in's
 * secret is stored.
 */
export function enterCacheScope(account: string | null, known = false): void {
  const stored = cacheScope()
  const unnamed = known ? [pageScope, stored].find((scope) => scope !== null && NOBODYS.test(scope)) ?? null : null
  const named = account !== null && SCOPE_PATTERN.test(account) && !NOBODYS.test(account)
  const next = named ? account : unnamed ?? mintScope()
  if (pageScope !== next) {
    for (const holder of scopeHolders) if (pageScope !== null) holder.leave?.(pageScope)
    if (unnamed !== null && unnamed !== next) adoptBucket(unnamed, next)
    sweepBuckets((scope) => scope !== next && NOBODYS.test(scope))
    const same = stored === next || (stored !== null && stored === unnamed)
    if (!same) sweepBare()
    const before = pageScope
    pageScope = next
    if (before !== null) forgetPrincipalMemory()
    else if (!same) for (const key of PRINCIPAL_KEYS) if (!SCOPED_KEYS.has(key)) fireErase(key)
    for (const holder of scopeHolders) holder.enter?.(next)
  }
  if (stored === next) return
  try {
    globalThis.localStorage?.setItem(SCOPE_POINTER, next)
  } catch {
    // storage blocked: this page alone knows whose it is
  }
}

/** What is stored under $from belongs to $to; its own newer text is not overwritten. */
function adoptBucket(from: string, to: string): void {
  try {
    const store = globalThis.localStorage
    for (const key of SCOPED_KEYS) {
      const text = store?.getItem(`${PREFIX}${from}/${key}`) ?? null
      if (text !== null && store?.getItem(`${PREFIX}${to}/${key}`) === null) store.setItem(`${PREFIX}${to}/${key}`, text)
    }
  } catch {
    // storage blocked or full
  }
}

/** Tell this tab's live holders to forget what one principal left, and touch nothing stored. */
function forgetPrincipalMemory(): void {
  for (const key of PRINCIPAL_KEYS) fireErase(key)
}

/**
 * Sign-out (OD-28), here or in another tab, and "clear this page": delete what
 * this page's account has stored, the tab-restore state and the pointer, and
 * empty this tab's memory. Where the pointer names somebody else by now, theirs
 * is left alone. Preferences — theme, notifications, diff style, layout mode,
 * keymap, panel and transcript-view settings, push consent — are untouched.
 */
export function dropCacheScope(): void {
  const own = currentScope()
  const stored = cacheScope()
  sweepBuckets((scope) => scope === own || NOBODYS.test(scope))
  if (stored === null || stored === own) {
    sweepBare()
    try {
      globalThis.localStorage?.removeItem(SCOPE_POINTER)
    } catch {
      // nothing to clear if storage is blocked
    }
  }
  pageScope = null
  ephemeralScope = null
  forgetPrincipalMemory()
}
