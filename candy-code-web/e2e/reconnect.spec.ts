import { randomBytes } from 'node:crypto'
import { readFileSync, rmSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import type { Page, WebSocketRoute } from '@playwright/test'
import { CandyCodeServer, expect, newSession, openApp, send, test } from './fixtures/server'
import { RpcClient } from './fixtures/rpc'

test('a dropped socket reconnects and resumes from its cursor, missing nothing', async ({ page, server }) => {
  const hellos: Record<string, unknown>[] = []
  const routes: WebSocketRoute[] = []
  let blocked = false

  // Sit between the page and the server: record each handshake, and drop
  // the connection on demand.
  await page.routeWebSocket(/\/ws(\?|$)/, (ws) => {
    if (blocked) {
      ws.close({ code: 1006, reason: 'blocked' })
      return
    }
    routes.push(ws)
    const upstream = ws.connectToServer()
    ws.onMessage((message) => {
      const frame = JSON.parse(String(message)) as { method?: string; params?: Record<string, unknown> }
      if (frame.method === 'server.hello' && frame.params) hellos.push(frame.params)
      upstream.send(message)
    })
  })

  await openApp(page, server)
  const id = await newSession(page)
  await send(page, 'before the drop')
  await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('before the drop')

  blocked = true
  await routes[routes.length - 1]?.close({ code: 1006, reason: 'gone' })
  await expect(page.getByTestId('banner-reconnecting')).toBeVisible()

  // Meanwhile a script drives the same session.
  const script = await RpcClient.connect(server)
  await script.call('session.subscribe', { sessionId: id })
  await script.call('session.send', { sessionId: id, text: 'while you were away' })
  await script.waitFor((e) => e.sessionId === id && e.type === 'turn.completed')
  script.close()

  blocked = false
  await page.getByRole('button', { name: 'Retry now' }).click()
  await expect(page.getByTestId('connection-status')).toContainText('connected')

  const resume = hellos[hellos.length - 1]?.resume as Record<string, number>
  expect(resume[id]).toBeGreaterThan(0)
  await expect(page.locator('[data-kind="user"]').filter({ hasText: 'while you were away' })).toBeVisible()
  await expect(page.locator('[data-kind="assistant"] blockquote').last()).toHaveText('while you were away')
  // Resumed, not reloaded: the earlier rows are there exactly once.
  await expect(page.locator('[data-kind="user"]').filter({ hasText: 'before the drop' })).toHaveCount(1)
})

/** A page with a session, a half-typed prompt with a file, and an instruction file being edited. */
async function atWork(page: Page, server: CandyCodeServer): Promise<{ id: string; still: () => Promise<void> }> {
  writeFileSync(join(server.repo, 'AGENTS.md'), 'one\n')
  await openApp(page, server)
  const id = await newSession(page)
  await send(page, 'survive a restart')
  await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('survive a restart')
  await page.getByTestId('composer-input').fill('half a prompt')
  await page.getByTestId('composer-file-input').setInputFiles({ name: 'plan.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n') })
  await expect(page.getByTestId('document-chips')).toContainText('plan.pdf')
  await page.getByTestId('panels-toggle').click()
  await page.getByTestId('panel-tab-context').click()
  await page.locator('[data-testid^="context-edit-"][data-testid$="/AGENTS.md"]').first().click()
  await page.getByTestId('instruction-edit-text').fill('one\nand a half\n')
  return {
    id,
    still: async () => {
      await expect(page.getByTestId('session-view')).toHaveAttribute('data-session-id', id)
      await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('survive a restart')
      await expect(page.getByTestId('instruction-edit-text')).toHaveValue('one\nand a half\n')
      await page.getByTestId('instruction-edit-save').click()
      await expect(page.getByTestId('instruction-edit-modal')).toHaveCount(0)
      expect(readFileSync(join(server.repo, 'AGENTS.md'), 'utf8')).toBe('one\nand a half\n')
      rmSync(join(server.repo, 'AGENTS.md'))
      await expect(page.getByTestId('composer-input')).toHaveValue('half a prompt')
      await expect(page.getByTestId('document-chips')).toContainText('plan.pdf')
    },
  }
}

test('a restarted server is joined again by itself, with everything open and typed still there', async ({ page, server }) => {
  const { still } = await atWork(page, server)
  await server.restart()
  await expect(page.getByTestId('connection-status')).toContainText('connected', { timeout: 60_000 })
  await expect(page.getByTestId('login')).toHaveCount(0)
  await still()
  await page.getByTestId('composer-input').fill('and work goes on')
  await page.getByTestId('document-chip-remove').click()
  await page.getByTestId('composer-input').press('Enter')
  await expect(page.locator('[data-kind="assistant"] blockquote').last()).toHaveText('and work goes on')
})

test('a server that lost its sign-ins asks on the spot, and the page goes on where it was', async ({ page, server }) => {
  const { still } = await atWork(page, server)
  await server.restart(true)
  const again = page.getByTestId('sign-in-again')
  await expect(again).toBeVisible({ timeout: 60_000 })
  await expect(again).toContainText('still in this page')
  await expect(page.getByTestId('login-secret')).toBeFocused()
  await expect(page.getByTestId('session-view')).toBeHidden()

  // The whole link `serve url` prints does, pasted.
  await page.getByTestId('login-secret').fill(server.freshSignInUrl())
  await page.getByTestId('login-submit').click()
  await expect(page.getByTestId('connection-status')).toContainText('connected')
  await expect(again).toHaveCount(0)
  await still()
})

test('after a change of the owner token a sign-in link in a new tab finds the unsent text, and takes the old tab along', async ({ page, server }) => {
  await page.goto(server.freshSignInUrl())
  const id = await newSession(page)
  await page.getByTestId('composer-input').fill('half a prompt')
  const before = server.token
  server.token = randomBytes(32).toString('hex')
  await server.restart()
  await expect(page.getByTestId('sign-in-again')).toBeVisible({ timeout: 60_000 })

  const second = await page.context().newPage()
  await second.goto(server.freshSignInUrl())
  await expect(second.getByTestId('connection-status')).toContainText('connected')
  await second.goto(`${server.baseURL}/#/s/${id}`)
  await expect(second.getByTestId('composer-input')).toHaveValue('half a prompt')
  await second.reload()
  await expect(second.getByTestId('composer-input')).toHaveValue('half a prompt')

  await expect(page.getByTestId('sign-in-again')).toHaveCount(0)
  await expect(page.getByTestId('connection-status')).toContainText('connected')
  await expect(page.getByTestId('composer-input')).toHaveValue('half a prompt')
  const stored = await page.evaluate(() => JSON.stringify(localStorage))
  expect(stored).not.toContain(before)
  expect(stored).not.toContain(server.token)
})

/**
 * ISS-052's deferred leg: the server is SIGKILLed and never comes back. No
 * `server.shutdown` can arrive for a killed process, so the only thing the
 * tab has is a dead socket and a port that no longer answers. The documented
 * verdict for that (SERVER.md, "an exhausted ladder") is the terminal
 * banner — not a "reconnecting… Retrying in 15 s" that lies forever.
 */
test('a server killed for good ends at the terminal verdict, and never retries past it', async ({ page }) => {
  // This arm waits the real ladder out on purpose: six waits — 0.5 + 1 + 2 +
  // 4 + 8 + 15 s, each ±30 % — so it costs about half a minute plus slack.
  test.setTimeout(180_000)
  // Its own server: this one dies for real, so it must not be the worker's,
  // which the specs above still drive.
  const doomed = await CandyCodeServer.start()
  try {
    await openApp(page, doomed)
    await newSession(page)
    await send(page, 'before the kill')
    await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('before the kill')

    await doomed.kill()
    await expect(page.getByTestId('banner-reconnecting')).toBeVisible()

    await expect(page.getByTestId('banner-offline')).toBeVisible({ timeout: 120_000 })
    await expect(page.getByTestId('banner-offline')).toContainText('did not answer after 6 tries')
    await expect(page.getByTestId('banner-offline')).toContainText('Retries have stopped')
    await expect(page.getByTestId('banner-reconnecting')).toHaveCount(0)
    await expect(page.getByTestId('connection-status')).toContainText('disconnected')

    // The banner's own way back re-runs a fresh ladder against a port that is
    // still dead: the tab goes back to trying, and lands at the same verdict.
    await page.getByRole('button', { name: 'Try again' }).click()
    await expect(page.getByTestId('banner-reconnecting')).toBeVisible()
    await expect(page.getByTestId('banner-offline')).toHaveCount(0)
  } finally {
    await doomed.dispose()
  }
})
