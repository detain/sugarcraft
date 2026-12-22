/**
 * The browser half of the sign-in (SERVER.md "Authentication"): the one-time
 * code from the sign-in URL's fragment — or the owner token, pasted — is
 * traded at `POST /api/login` for an HttpOnly session cookie AND a login
 * secret the server echoes back in the JSON body; before every WebSocket
 * connect, `POST /api/ticket` trades the cookie for a single-use ticket valid
 * 30 s. The page never holds the token after the login call.
 *
 * The login secret is the cookie's companion (ISS-007/ISS-056 server half):
 * every `/api/*` POST that rides the cookie must also carry it as
 * `X-Candy-Code-Auth`, so a cross-site form post with the cookie alone can no
 * longer mint tickets. It lives in localStorage — origin-scoped, shared
 * across the tab — never in a place another origin can read. The server keeps
 * its hash with the cookie session, so the pair outlives a server restart. A
 * 401 clears it: the user must sign in again.
 *
 * URLs resolve against the document's base, so the UI also works mounted
 * under a path behind a reverse proxy.
 */
import { clearPromptHistory } from '../stores/promptHistory'
import { dropCacheScope, rotateCacheScope } from '../stores/storage'

export class AuthError extends Error {
  readonly status: number
  readonly kind: string

  constructor(status: number, kind: string, message: string) {
    super(message)
    this.name = 'AuthError'
    this.status = status
    this.kind = kind
  }

  /** The credential is missing, wrong or signed out: the user must sign in. */
  get signedOut(): boolean {
    return this.status === 401
  }
}

export type Fetch = (input: string, init?: RequestInit) => Promise<Response>

function base(): string {
  return typeof document !== 'undefined' ? document.baseURI : 'http://127.0.0.1/'
}

export function apiUrl(path: string, baseUrl: string = base()): string {
  return new URL(`api/${path}`, baseUrl).toString()
}

export function wsUrl(ticket: string, baseUrl: string = base()): string {
  const url = new URL('ws', baseUrl)
  url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:'
  url.search = `?ticket=${encodeURIComponent(ticket)}`
  url.hash = ''
  return url.toString()
}

/** The header the srvsec lane enforces on cookie-authenticated `/api/*` POSTs. */
export const LOGIN_SECRET_HEADER = 'X-Candy-Code-Auth'

/** localStorage key of the login secret (origin-scoped, shared across tabs). */
export const SECRET_KEY = 'candy-code-web:login-secret'

export function storedLoginSecret(): string | null {
  try {
    return globalThis.localStorage?.getItem(SECRET_KEY) ?? null
  } catch {
    return null
  }
}

export function storeLoginSecret(secret: string): void {
  try {
    globalThis.localStorage?.setItem(SECRET_KEY, secret)
  } catch {
    // storage blocked: the ticket call goes without the header and the
    // server's 401 path sends the viewer to sign in, where it belongs.
  }
}

export function clearLoginSecret(): void {
  try {
    globalThis.localStorage?.removeItem(SECRET_KEY)
  } catch {
    // nothing to clear if storage is blocked
  }
}

async function post(fetchImpl: Fetch, path: string, body: unknown): Promise<Record<string, unknown>> {
  const secret = storedLoginSecret()
  let response: Response
  try {
    response = await fetchImpl(apiUrl(path), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', ...(secret !== null ? { [LOGIN_SECRET_HEADER]: secret } : {}) },
      body: JSON.stringify(body),
    })
  } catch {
    throw new AuthError(0, 'unreachable', 'the server cannot be reached')
  }

  let json: Record<string, unknown> = {}
  try {
    json = (await response.json()) as Record<string, unknown>
  } catch {
    // a non-JSON answer: judged on its status alone
  }
  if (!response.ok) {
    // A refused request means the cookie/secret pair is no longer trusted:
    // drop the secret so the retry path is a clean sign-in, not a stale header.
    // A refused sign-in says nothing about that pair: a sign-in link opened a
    // second time must not sign the browser out that the first one signed in.
    // Nor does a request that still carried the secret before the stored one.
    if (response.status === 401 && path !== 'login' && storedLoginSecret() === secret) clearLoginSecret()
    const error = (json.error ?? {}) as { kind?: string; message?: string }
    throw new AuthError(response.status, error.kind ?? 'http_error', error.message ?? `HTTP ${response.status}`)
  }
  return json
}

/** Who the server let in: the same name until its owner token changes; null from a server that names nobody. */
function accountOf(json: Record<string, unknown>): string | null {
  return typeof json.account === 'string' && json.account !== '' ? json.account : null
}

/**
 * Trade a one-time code (or the owner token) for the session cookie and login
 * secret; answers the account. $here is the account this page was let in as
 * before, if it was: the same one coming back finds what it left. Anybody else,
 * and a page that knows of nobody, starts from nothing.
 */
export async function login(credential: { code: string } | { token: string }, fetchImpl: Fetch = fetch, here: string | null = null): Promise<string | null> {
  const json = await post(fetchImpl, 'login', credential)
  const account = accountOf(json)
  // CW-DBA-9 (OD-28): the sweep is ordered before the secret lands — the
  // previous principal's caches and tab state are gone the moment this
  // session's credentials begin to exist, never after.
  if (here === null || account !== here) rotateCacheScope()
  const secret = json.loginSecret
  if (typeof secret === 'string' && secret !== '') storeLoginSecret(secret)
  return account
}

/** A single-use WebSocket ticket for the cookie session, and the account it is for. */
export async function ticket(fetchImpl: Fetch = fetch): Promise<{ ticket: string; account: string | null }> {
  const json = await post(fetchImpl, 'ticket', {})
  if (typeof json.ticket !== 'string' || json.ticket === '') {
    throw new AuthError(500, 'bad_ticket', 'the server answered no ticket')
  }
  return { ticket: json.ticket, account: accountOf(json) }
}

/**
 * A single-use link to the sandboxed page for one canvas artifact
 * (`POST /api/canvas`, docs/MEDIA.md "Canvas artifacts"). The answer is the
 * path only — `/canvas/<64-hex>` — and it dies on first sight, so every
 * frame load needs a fresh mint; refusals arrive as `AuthError`s with the
 * server's kind (`bad_request`, `not_found`) already mapped by `post()`.
 */
export async function canvasLink(sessionId: string, artifactId: string, fetchImpl: Fetch = fetch): Promise<string> {
  const json = await post(fetchImpl, 'canvas', { sessionId, artifactId })
  if (typeof json.url !== 'string' || json.url === '') {
    throw new AuthError(500, 'bad_canvas_link', 'the server answered no canvas link')
  }
  return json.url
}

/**
 * End the session: the server revokes the cookie, and this browser keeps
 * nothing one principal left. The login secret goes, the prompt-history ring
 * goes (`stores/promptHistory.ts`), the draft map goes, and the tab-restore
 * state goes too — the tab strip, the last-opened session and the focus
 * pointer (OD-28 ruled the old keep-tabs stance a leak: those name sessions,
 * and a session is not a layout). What stays is preference only: theme,
 * notification toggles, diff style, grid/tabs display mode, keymap, panel
 * and transcript-view settings, push consent.
 *
 * `dropCacheScope()` is the sweep that makes this provably complete: every
 * key under this login's cache scope, every bare or versioned pre-namespacing
 * copy of a principal key, and the scope pointer itself go together
 * (`stores/storage.ts`). The same sweep runs at the next login, so a session
 * that ended without an explicit sign-out never hands its caches to the
 * following principal either.
 *
 * `closeNotificationInbox()` sweeps the one store logout cannot reach from
 * localStorage: cards the service worker already queued to the OS inbox
 * carry session bodies in their notification text, and they survive the tab
 * (`stores/push.ts`). It is fail-soft by contract — a refusing push surface
 * never blocks the rest of sign-out. candy-code-web-STEP-33 adds the second
 * push leg to the same chain: the store's `disable()`, which rides the
 * existing two-leg unwind (browser `pushManager.getSubscription()` →
 * `unsubscribe()`, then the server-side `push.unsubscribe` row delete) —
 * reused from the settings-toggle path, not re-implemented, so logout and
 * the toggle can never drift apart. It is fail-soft the same way, and it
 * deliberately does NOT touch the persisted consent flag: push consent is a
 * preference the logout contract keeps, and the next login's `reconcile()`
 * re-validates or rolls it back. A store that cannot even be created (no
 * active pinia) throws into the catch and is swallowed for the same reason.
 * The module is imported lazily on
 * purpose: a static auth → push edge would close an import cycle (push's
 * connection store calls back into this file's logout) and would re-order
 * the SettingsView graph that the push suite pins its connection
 * interception through.
 */
export async function logout(fetchImpl: Fetch = fetch): Promise<void> {
  try {
    await post(fetchImpl, 'logout', {})
  } finally {
    clearLoginSecret()
    clearPromptHistory()
    dropCacheScope()
    const { closeNotificationInbox, usePushStore } = await import('../stores/push')
    await closeNotificationInbox()
    try {
      await usePushStore().disable()
    } catch {
      // Fail-soft: a refusing push surface (or no active pinia to build the
      // store against) never strands sign-out — the server row self-heals at
      // the core's next 404/410 drop, exactly as on the toggle-off path.
    }
  }
}

/**
 * The one-time code in a sign-in URL's fragment (`#code=<hex>`), or null.
 * Read before the hash router sees the fragment, which it would otherwise
 * take for a route.
 */
export function codeFromHash(hash: string): string | null {
  const match = /^#\/?code=([A-Za-z0-9_-]{8,256})$/.exec(hash)
  return match ? (match[1] ?? null) : null
}
