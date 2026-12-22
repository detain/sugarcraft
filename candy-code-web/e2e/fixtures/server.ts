import { spawn, spawnSync, type ChildProcess } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { chmodSync, existsSync, mkdirSync, mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, resolve } from 'node:path'
import { test as base, expect, type BrowserContext, type Locator, type Page } from '@playwright/test'

/**
 * A real `candy-code serve` for the end-to-end suite (Appendix O §7.8): the
 * PHP server from the sibling candy-code package, on a free port, over a
 * throwaway git repository and a throwaway HOME, answering with the offline
 * EchoProvider — deterministic, no network, no keys. A `::tool <Name> <json>`
 * prompt makes EchoProvider call a real tool, which is what drives the
 * permission questions, tool cards and diffs below.
 *
 * Environment: PHP_BINARY (default `php`), CANDY_CODE_BIN (default the
 * monorepo's ../candy-code/bin/candy-code). The server needs ext-pcntl,
 * ext-posix and ext-ffi, as `candy-code serve` always does.
 */
const WEB_ROOT = resolve(import.meta.dirname, '../..')
const BIN = process.env.CANDY_CODE_BIN ?? resolve(WEB_ROOT, '../candy-code/bin/candy-code')
const PHP = process.env.PHP_BINARY ?? 'php'

export class CandyCodeServer {
  /** The owner token of the next start; `restart()` after giving it another value is a token change. */
  token = randomBytes(32).toString('hex')
  private child: ChildProcess | null = null
  private stderr = ''
  port = 0
  signInUrl = ''

  private constructor(
    /** A short directory: unix-socket paths are capped at 108 bytes. */
    readonly scratch: string,
    readonly home: string,
    readonly repo: string,
    /** Extra `serve` flags this server starts with. */
    readonly serveArgs: string[] = [],
  ) {}

  /**
   * $prepare runs on the scratch directory before the server starts, and
   * returns the extra `serve` flags it needs (e.g. `--browse-root`). Unless a
   * spec asks for it, New session starts one at once, without the picker.
   */
  static async start(prepare: (scratch: string) => string[] = () => ['--no-dir-browse']): Promise<CandyCodeServer> {
    const scratch = mkdtempSync(join(process.env.E2E_TMPDIR ?? tmpdir(), 'scw-'))
    chmodSync(scratch, 0o1777)
    const home = join(scratch, 'home')
    const repo = join(scratch, 'repo')
    mkdirSync(home, { mode: 0o700 })
    // The specs drive the permission flow with harmless `echo` calls. Since
    // read-only shell lines run unasked by default, those would never ask, so
    // this HOME turns that off (user-tier settings.json).
    mkdirSync(join(home, '.candy-code'), { mode: 0o700 })
    writeFileSync(join(home, '.candy-code', 'settings.json'), '{"permissions.autoAllowReadOnly": false}\n', { mode: 0o600 })
    mkdirSync(repo)
    writeFileSync(join(repo, 'README.md'), '# e2e\n')
    const git = (...args: string[]) => spawnSync('git', ['-c', 'user.email=e2e@example.com', '-c', 'user.name=e2e', ...args], { cwd: repo })
    git('init', '-q')
    git('add', '.')
    git('commit', '-qm', 'init')

    const server = new CandyCodeServer(scratch, home, repo, prepare(scratch))
    await server.launch(0)
    return server
  }

  get baseURL(): string {
    return `http://127.0.0.1:${this.port}`
  }

  private env(): NodeJS.ProcessEnv {
    const env: NodeJS.ProcessEnv = {}
    for (const [key, value] of Object.entries(process.env)) {
      // No provider, no inherited server settings: the offline EchoProvider.
      // Both spellings of the app prefix: CANDY_CODE_* is canonical post-8A,
      // SUGARCRUSH_* is still read by the legacy env fold.
      if (!key.startsWith('CANDY_CODE_') && !key.startsWith('SUGARCRUSH_') && !key.startsWith('ANTHROPIC_') && !key.startsWith('OPENAI_')) env[key] = value
    }
    return { ...env, HOME: this.home, TMPDIR: this.scratch, CANDY_CODE_SERVER_TOKEN: this.token, CANDY_CODE_DISABLE_MODEL_METADATA: '1', NO_COLOR: '1' }
  }

  private async launch(port: number): Promise<void> {
    if (!existsSync(BIN)) throw new Error(`no candy-code binary at ${BIN} (set CANDY_CODE_BIN)`)
    this.stderr = ''
    const child = spawn(PHP, [BIN, '--root', this.repo, 'serve', '--port', String(port), '--web-root', join(WEB_ROOT, 'dist'), ...this.serveArgs], {
      env: this.env(),
      stdio: ['ignore', 'ignore', 'pipe'],
    })
    this.child = child
    child.stderr?.setEncoding('utf8')
    child.stderr?.on('data', (chunk: string) => {
      this.stderr += chunk
    })

    const deadline = Date.now() + 30_000
    while (Date.now() < deadline) {
      const signIn = /sign in:\s+(http:\/\/127\.0\.0\.1:(\d+)\/#code=[0-9a-f]+)/.exec(this.stderr)
      if (signIn) {
        this.signInUrl = signIn[1] ?? ''
        this.port = Number(signIn[2])
        return
      }
      if (child.exitCode !== null) break
      await new Promise((r) => setTimeout(r, 50))
    }
    throw new Error(`candy-code serve did not start:\n${this.stderr}`)
  }

  /** A fresh one-time sign-in URL (`candy-code serve url`). */
  freshSignInUrl(): string {
    const result = spawnSync(PHP, [BIN, 'serve', 'url', '--output-format', 'json'], { env: this.env(), encoding: 'utf8' })
    const parsed = JSON.parse(result.stdout) as { result?: { loginUrl?: string } }
    const url = parsed.result?.loginUrl
    if (!url) throw new Error(`serve url failed: ${result.stdout}${result.stderr}`)
    return url
  }

  /** Whether the child is reaped — a SIGKILL leaves `exitCode` null and sets `signalCode`. */
  private get reaped(): boolean {
    return this.child === null || this.child.exitCode !== null || this.child.signalCode !== null
  }

  async stop(): Promise<void> {
    const child = this.child
    if (child === null || this.reaped) return
    const exited = new Promise<void>((r) => child.once('exit', () => r()))
    child.kill('SIGTERM')
    const timer = setTimeout(() => child.kill('SIGKILL'), 20_000)
    await exited
    clearTimeout(timer)
    this.child = null
  }

  /**
   * SIGKILL with no restart (ISS-052): the process dies where it stands, so
   * no `server.shutdown` ever arrives — the browser only sees the socket go
   * dead, and the server never answers again.
   */
  async kill(): Promise<void> {
    const child = this.child
    if (child === null || this.reaped) return
    const exited = new Promise<void>((r) => child.once('exit', () => r()))
    child.kill('SIGKILL')
    await exited
    this.child = null
  }

  /** Freeze the process: what is sent to it from now on arrives and is never read. */
  freeze(): void {
    this.child?.kill('SIGSTOP')
  }

  /** Start again after {@link kill}, on the same port and state. */
  async revive(): Promise<void> {
    await this.launch(this.port)
  }

  /**
   * Stop and start again on the same port and state. Sessions and browser
   * sign-ins persist; with $forgetSignIns the server comes back without the
   * latter, as after a lost or damaged state file.
   */
  async restart(forgetSignIns = false): Promise<void> {
    const port = this.port
    await this.stop()
    if (forgetSignIns) rmSync(join(this.home, '.candy-code', 'server', 'sessions.json'))
    await this.launch(port)
  }

  async dispose(): Promise<void> {
    await this.stop()
    rmSync(this.scratch, { recursive: true, force: true })
  }
}
/** Sign $context in with the owner token (a cookie, as a browser holds it). */
export async function signIn(context: BrowserContext, server: CandyCodeServer): Promise<void> {
  const response = await context.request.post(`${server.baseURL}/api/login`, {
    data: { token: server.token },
    headers: { Origin: server.baseURL },
  })
  expect(response.ok()).toBe(true)
  const body = (await response.json()) as { loginSecret?: string }
  expect(typeof body.loginSecret).toBe('string')
  // ISS-007: the cookie is only half the credential — every protected POST
  // and WS ticket also carries the login secret the app keeps in
  // localStorage. The #code exchange stores it there itself; an out-of-band
  // sign-in must seed it the same way (last-added init script wins, so a
  // re-sign-in after a server restart supersedes the stale secret).
  const secret = body.loginSecret ?? ''
  await context.addInitScript((value) => {
    globalThis.localStorage?.setItem('candy-code-web:login-secret', value)
  }, secret)
}

/** Open the UI signed in, and wait for the socket. */
export async function openApp(page: Page, server: CandyCodeServer, path = '/'): Promise<void> {
  await signIn(page.context(), server)
  await page.goto(`${server.baseURL}/#${path}`)
  await expect(page.getByTestId('connection-status')).toContainText('connected')
}

/** Start a session from the sidebar and wait for its view to follow it. */
export async function newSession(page: Page): Promise<string> {
  await page.getByTestId('new-session').click()
  const view = page.getByTestId('session-view')
  await expect(view).toHaveAttribute('data-phase', 'live')
  return (await view.getAttribute('data-session-id')) ?? ''
}

export async function send(page: Page, text: string): Promise<void> {
  await page.getByTestId('composer-input').fill(text)
  await page.getByTestId('composer-input').press('Enter')
}

/**
 * Click a verdict the way a reader does: once the card has stood still. One
 * that has just appeared takes no click, which may have been meant for what
 * was there before it.
 */
export async function press(within: Page | Locator, testId: string): Promise<void> {
  const button = within.getByTestId(testId)
  await expect(button.locator('xpath=ancestor::*[@data-testid="permission-card"]')).toHaveAttribute('data-steady', 'true')
  await button.click()
}

export const test = base.extend<object, { server: CandyCodeServer }>({
  server: [
    async ({}, use) => {
      const server = await CandyCodeServer.start()
      await use(server)
      await server.dispose()
    },
    { scope: 'worker' },
  ],
})

export { expect }
