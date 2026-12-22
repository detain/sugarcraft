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

/** Keep the answers to `session.send` from the page while the returned switch is on, and with `lookUps` those to `session.received`. */
async function swallowing(page: Page): Promise<{ on: boolean; lookUps: boolean }> {
  const answers = { on: false, lookUps: false }
  await page.routeWebSocket(/\/ws(\?|$)/, (ws) => {
    const upstream = ws.connectToServer()
    const sends = new Set<unknown>()
    const lookUps = new Set<unknown>()
    ws.onMessage((message) => {
      const frame = JSON.parse(String(message)) as { method?: string; id?: unknown }
      if (frame.method === 'session.send') sends.add(frame.id)
      if (frame.method === 'session.received') lookUps.add(frame.id)
      upstream.send(message)
    })
    upstream.onMessage((message) => {
      const frame = JSON.parse(String(message)) as { id?: unknown }
      if (!(answers.on && sends.has(frame.id)) && !(answers.lookUps && lookUps.has(frame.id))) ws.send(message)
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

test('killed before the message was read, with something else in the box by then: both are in there', async ({ page }) => {
  await openApp(page, server)
  const id = await newSession(page)
  server.freeze()
  await send(page, 'never arrived')
  await page.getByTestId('composer-input').fill('another text')
  await back(page)
  await expect(page.getByTestId('session-error')).toContainText('never got this message')
  await expect(page.getByTestId('composer-input')).toHaveValue('another text\n\nnever arrived')
  expect(await stored(id)).toEqual([])
})

test('sent again by hand with a file added, when it had arrived: the file stays and is said not to be sent', async ({ page }) => {
  const answers = await swallowing(page)
  await openApp(page, server)
  const id = await newSession(page)
  answers.on = answers.lookUps = true
  await send(page, WAITS)
  await expect(page.getByTestId('permission-card')).toBeVisible()
  await page.reload()
  await expect(page.getByTestId('session-view')).toHaveAttribute('data-phase', 'live')
  await expect(page.getByTestId('composer-input')).toHaveValue(WAITS)
  await page.getByTestId('composer-file-input').setInputFiles({ name: 'plan.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n') })
  await expect(page.getByTestId('document-chips')).toContainText('plan.pdf')
  await page.getByTestId('composer-input').press('Enter')
  answers.lookUps = false
  await back(page)
  await expect(page.getByTestId('session-error')).toContainText('still here')
  await expect(page.getByTestId('session-busy-notice')).toContainText('already has the message')
  await expect(page.getByTestId('document-chips')).toContainText('plan.pdf')
  await expect(page.getByTestId('composer-input')).toHaveValue('')
  expect(await stored(id)).toEqual([WAITS])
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

/** Load the page anew, before it could hear what became of what it sent. */
async function reload(page: Page, answers: { on: boolean; lookUps: boolean }): Promise<void> {
  answers.on = answers.lookUps = false
  await page.reload()
  await expect(page.getByTestId('session-view')).toHaveAttribute('data-phase', 'live')
}

test('loaded anew before the look-up: what arrived leaves the box, what was typed after it stays', async ({ page }) => {
  const answers = await swallowing(page)
  await openApp(page, server)
  const id = await newSession(page)
  const input = page.getByTestId('composer-input')
  answers.on = answers.lookUps = true
  await send(page, WAITS)
  await expect(page.getByTestId('permission-card')).toBeVisible()
  await input.press('End')
  await input.pressSequentially(' and then this')
  await back(page)
  await expect(input).toHaveValue(`${WAITS} and then this`)
  await reload(page, answers)
  await expect(input).toHaveValue(/^ ?and then this$/)
  await expect(page.getByTestId('session-busy-notice')).toContainText('cut off')
  expect(await stored(id)).toEqual([WAITS])

  await input.press('Enter')
  await expect(page.locator('[data-kind="assistant"] blockquote').last()).toHaveText('and then this')
  expect(await stored(id)).toEqual([WAITS, 'and then this'])
})

test('loaded anew before the look-up: a shell command that ran is not in the box again', async ({ page }) => {
  const answers = await swallowing(page)
  await openApp(page, server)
  const id = await newSession(page)
  answers.on = answers.lookUps = true
  await send(page, '!echo ran once')
  await expect(page.locator('[data-kind]').filter({ hasText: 'Exit code: 0' })).toHaveCount(1)
  await back(page)
  await reload(page, answers)
  await expect(page.getByTestId('composer-input')).toHaveValue('')
  await page.getByTestId('composer-input').press('Enter')
  await send(page, 'go on')
  await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('go on')
  expect((await stored(id)).filter((row) => row.includes('ran once'))).toHaveLength(1)
})

test('loaded anew before the look-up: what never arrived stays in the box and is said to', async ({ page }) => {
  const answers = await swallowing(page)
  await openApp(page, server)
  const id = await newSession(page)
  const input = page.getByTestId('composer-input')
  answers.on = answers.lookUps = true
  server.freeze()
  await send(page, 'never arrived')
  await input.pressSequentially(' nor did this')
  await back(page)
  await reload(page, answers)
  await expect(page.getByTestId('session-busy-notice')).toContainText('never got this message')
  await expect(input).toHaveValue('never arrived nor did this')
  expect(await stored(id)).toEqual([])
  await input.press('Enter')
  await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('never arrived nor did this')
  expect(await stored(id)).toEqual(['never arrived nor did this'])
})

test('a second tab says what became of a message once the first was closed on it, and does not send it again', async ({ page }) => {
  const answers = await swallowing(page)
  await openApp(page, server)
  const id = await newSession(page)
  answers.on = answers.lookUps = true
  await send(page, 'from the first tab')
  await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('from the first tab')
  await expect(page.getByTestId('composer-input')).toHaveValue('from the first tab')
  const second = await page.context().newPage()
  await second.goto(`${server.baseURL}/#/s/${id}`)
  await expect(second.getByTestId('composer-input')).toHaveValue('from the first tab')
  // The draft stands there before the page is connected, and takes no Enter until then.
  await expect(second.getByTestId('session-view')).toHaveAttribute('data-phase', 'live')
  await second.getByTestId('composer-input').press('Enter')
  await expect(second.getByTestId('session-error')).toContainText('Another tab is sending this message')
  await page.close()
  await second.getByTestId('composer-input').press('Enter')
  await expect(second.getByTestId('session-busy-notice')).toContainText('already has the message')
  await expect(second.getByTestId('composer-input')).toHaveValue('')
  expect(await stored(id)).toEqual(['from the first tab'])
})

test('killed while a shell command runs: it is said to be cut off, there and in the conversation, and runs once', async ({ page }) => {
  await openApp(page, server)
  const id = await newSession(page)
  await send(page, '!sleep 60')
  await expect(page.locator('[data-kind]').filter({ hasText: 'sleep 60' })).toHaveCount(1)
  await expect(page.getByTestId('composer-input')).toHaveValue('')
  await back(page)
  await expect(page.getByTestId('session-busy-notice')).toContainText('cut off')
  const named = page.locator('[data-kind="notice"]').filter({ hasText: 'The command above was cut off' })
  await expect(named).toHaveCount(1)
  expect(await stored(id)).toEqual([])

  await send(page, 'go on')
  await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('go on')
  await page.reload()
  await expect(page.getByTestId('session-view')).toHaveAttribute('data-phase', 'live')
  await expect(named).toHaveCount(1)
})
