import { expect, newSession, openApp, press, send, signIn, test } from './fixtures/server'

test('two tabs on one session: both stream, the first answer wins, the other card closes', async ({ page, server }) => {
  await openApp(page, server)
  const id = await newSession(page)

  const other = await page.context().newPage()
  await other.goto(`${server.baseURL}/#/s/${id}`)
  await expect(other.getByTestId('session-view')).toHaveAttribute('data-phase', 'live')

  await send(page, '::tool Bash {"command":"echo two-tabs"}')
  const mine = page.getByTestId('permission-card')
  const theirs = other.getByTestId('permission-card')
  await expect(mine).toBeVisible()
  await expect(theirs).toBeVisible()
  expect(await mine.getAttribute('data-ask-id')).toBe(await theirs.getAttribute('data-ask-id'))

  await press(theirs, 'ask-once')
  await expect(mine).toHaveCount(0)
  await expect(theirs).toHaveCount(0)

  for (const tab of [page, other]) {
    await expect(tab.getByTestId('tool-card').filter({ hasText: 'Bash' })).toHaveAttribute('data-status', 'done')
    await expect(tab.locator('[data-kind="assistant"]').last()).toContainText('two-tabs')
  }
})

test('a question in a session this tab is not viewing still shows in the sidebar', async ({ page, server, browser }) => {
  await openApp(page, server)
  const watched = await newSession(page)
  const background = await newSession(page)
  await page.locator(`[data-testid="session-link"][data-session-id="${watched}"]`).click()
  await expect(page.getByTestId('session-view')).toHaveAttribute('data-session-id', watched)

  const elsewhere = await browser.newContext()
  await signIn(elsewhere, server)
  const tab = await elsewhere.newPage()
  await tab.goto(`${server.baseURL}/#/s/${background}`)
  await expect(tab.getByTestId('session-view')).toHaveAttribute('data-phase', 'live')
  await send(tab, '::tool Bash {"command":"echo background"}')
  await expect(tab.getByTestId('permission-card')).toBeVisible()

  // The server-scope permission.asked reaches every client at once — no
  // waiting for the next 15 s server.tick.
  await expect(page.locator(`[data-testid="session-link"][data-session-id="${background}"] [data-testid="ask-badge"]`)).toHaveText('1', { timeout: 10_000 })
  await press(tab, 'ask-reject')
  await elsewhere.close()
})

test('a tab that opens mid-turn sees the running call and its open question', async ({ page, server }) => {
  await openApp(page, server)
  const id = await newSession(page)
  await send(page, '::tool Bash {"command":"echo mid-turn"}')
  await expect(page.getByTestId('permission-card')).toBeVisible()

  const late = await page.context().newPage()
  await late.goto(`${server.baseURL}/#/s/${id}`)
  await expect(late.getByTestId('tool-card').filter({ hasText: 'Bash' })).toHaveAttribute('data-status', 'running')
  await expect(late.getByTestId('permission-card')).toBeVisible()
  await expect(late.getByTestId('status-bar')).toHaveAttribute('data-status', 'waiting_permission')

  await press(late, 'ask-once')
  await expect(late.getByTestId('tool-card').filter({ hasText: 'Bash' })).toHaveAttribute('data-status', 'done')
  await expect(page.getByTestId('tool-card').filter({ hasText: 'Bash' })).toHaveAttribute('data-status', 'done')
})

test('two windows answering in the same moment give one answer, and both see which', async ({ page, server }) => {
  await openApp(page, server)
  const id = await newSession(page)
  const other = await page.context().newPage()
  await other.goto(`${server.baseURL}/#/s/${id}`)
  await expect(other.getByTestId('session-view')).toHaveAttribute('data-phase', 'live')
  await send(page, '::tool Bash {"command":"echo one-answer"}')
  const cards = [page.getByTestId('permission-card'), other.getByTestId('permission-card')] as const
  for (const card of cards) await expect(card).toHaveAttribute('data-steady', 'true')

  // Whichever comes second may find its card gone already: that is the point.
  await Promise.all([
    cards[0].getByTestId('ask-once').click({ timeout: 5_000 }).catch(() => undefined),
    cards[1].getByTestId('ask-reject').click({ timeout: 5_000 }).catch(() => undefined),
  ])
  for (const card of cards) await expect(card).toHaveCount(0)
  const mine = page.getByTestId('tool-card').filter({ hasText: 'Bash' })
  await expect(mine).toHaveAttribute('data-status', /done|denied|error/)
  const status = await mine.getAttribute('data-status')
  await expect(other.getByTestId('tool-card').filter({ hasText: 'Bash' })).toHaveAttribute('data-status', status ?? '')
})
