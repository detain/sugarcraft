import type { Page } from '@playwright/test'
import { CandyCodeServer, expect, newSession, openApp, send, test } from './fixtures/server'
import { RpcClient } from './fixtures/rpc'

/**
 * A message runs once, wherever the server is killed while it is under way.
 * Its tool call waits for a permission nobody gives, so that a turn runs for
 * as long as a test needs it to.
 */
const WAITS = '::tool Bash {"command":"echo waits"}'

let server: CandyCodeServer

test.beforeEach(async () => {
  server = await CandyCodeServer.start()
})

test.afterEach(async () => {
  await server.dispose()
})

/** Keep the answers to `session.send` from the page while the returned switch is on. */
async function swallowing(page: Page): Promise<{ on: boolean }> {
  const answers = { on: false }
  await page.routeWebSocket(/\/ws(\?|$)/, (ws) => {
    const upstream = ws.connectToServer()
    const sends = new Set<unknown>()
    ws.onMessage((message) => {
      const frame = JSON.parse(String(message)) as { method?: string; id?: unknown }
      if (frame.method === 'session.send') sends.add(frame.id)
      upstream.send(message)
    })
    upstream.onMessage((message) => {
      const frame = JSON.parse(String(message)) as { id?: unknown }
      if (!answers.on || !sends.has(frame.id)) ws.send(message)
    })
  })
  return answers
}

async function back(page: Page): Promise<void> {
  await server.kill()
  await expect(page.getByTestId('banner-reconnecting')).toBeVisible()
  await server.revive()
  await expect(page.getByTestId('connection-status')).toContainText('connected', { timeout: 60_000 })
  await expect(page.getByTestId('session-view')).toHaveAttribute('data-phase', 'live')
}

/** The user rows the server holds of $sessionId. */
async function stored(sessionId: string): Promise<string[]> {
  const rpc = await RpcClient.connect(server)
  const { messages } = (await rpc.call('session.get', { sessionId })) as { messages: { role: string; content: string }[] }
  rpc.close()
  return messages.filter((message) => message.role === 'user').map((message) => message.content)
}

const said = (page: Page, text: string) => page.locator('[data-kind="user"]').filter({ hasText: text })

test('killed before the message was read: it is still in the box, and goes out once', async ({ page }) => {
  await openApp(page, server)
  const id = await newSession(page)
  server.freeze()
  await send(page, 'never arrived')
  await back(page)
  await expect(page.getByTestId('session-error')).toContainText('never got this message')
  await expect(page.getByTestId('composer-input')).toHaveValue('never arrived')
  expect(await stored(id)).toEqual([])
  await page.getByTestId('composer-input').press('Enter')
  await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('never arrived')
  expect(await stored(id)).toEqual(['never arrived'])
})

test('killed after it was stored and before the answer left, while its turn runs: it is not sent again', async ({ page }) => {
  const answers = await swallowing(page)
  await openApp(page, server)
  const id = await newSession(page)
  answers.on = true
  await send(page, WAITS)
  await expect(page.getByTestId('permission-card')).toBeVisible()
  await back(page)
  await expect(page.getByTestId('session-busy-notice')).toContainText('cut off')
  await expect(page.getByTestId('composer-input')).toHaveValue('')
  await expect(said(page, WAITS)).toHaveCount(1)
  await expect(page.getByTestId('permission-card')).toHaveCount(0)
  expect(await stored(id)).toEqual([WAITS])

  answers.on = false
  await send(page, 'go on')
  await expect(page.locator('[data-kind="assistant"] blockquote').last()).toHaveText('go on')
  expect(await stored(id)).toEqual([WAITS, 'go on'])
})

test('killed after its turn was over and before the answer left: nothing is said to be cut off', async ({ page }) => {
  const answers = await swallowing(page)
  await openApp(page, server)
  const id = await newSession(page)
  answers.on = true
  await send(page, 'all done')
  await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('all done')
  await back(page)
  await expect(page.getByTestId('composer-input')).toHaveValue('')
  await expect(page.getByTestId('session-busy-notice')).toHaveCount(0)
  await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveCount(1)
  expect(await stored(id)).toEqual(['all done'])
})

test('killed with a turn under way and a message waiting: the first is said to be cut off, the second is back in the box', async ({ page }) => {
  await openApp(page, server)
  const id = await newSession(page)
  await send(page, WAITS)
  await expect(page.getByTestId('permission-card')).toBeVisible()
  await send(page, 'and then this')
  await expect(page.getByTestId('queue-entry')).toContainText('and then this')
  await expect(page.getByTestId('composer-input')).toHaveValue('')
  await back(page)
  await expect(page.getByTestId('session-busy-notice')).toContainText('cut off')
  await expect(page.getByTestId('composer-input')).toHaveValue('and then this')
  await expect(page.getByTestId('queue-entry')).toHaveCount(0)
  expect(await stored(id)).toEqual([WAITS])
})
