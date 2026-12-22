import { CandyCodeServer, expect, newSession, openApp, press, send, test } from './fixtures/server'
import { startStubProvider, type StubProvider } from './fixtures/provider'

/** Workflows with agents in them, over a model of this machine. */
const ASKING = `name: asking
stages:
  - name: build
    prompt: 'ASKS built'
`

const TWICE = `name: twice
stages:
  - name: build
    prompt: 'ASKS built'
  - name: ship
    prompt: 'ASKS shipped'
`

/** Asks nothing, so `/workflow run` and the Run button hand it to the background. */
const SURVEY = `name: survey
stages:
  - name: lint
    prompt: 'FAILS'
    tools: [Read]
    optional: true
  - name: look
    prompt: 'look around'
    tools: [Read]
`

let provider: StubProvider
let server: CandyCodeServer

test.beforeEach(async () => {
  provider = await startStubProvider()
  server = await CandyCodeServer.start((scratch) => {
    provider.configure(scratch, { asking: ASKING, twice: TWICE, survey: SURVEY })
    return ['--no-dir-browse']
  })
})

test.afterEach(async () => {
  await server.dispose()
  await provider.close()
})

test.describe('/workflow run --wait', () => {
  test('puts the question of an agent on the page, and finishes with the answer', async ({ page }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, '/workflow run --wait asking')

    const ask = page.getByTestId('permission-card')
    await expect(ask).toContainText('echo built')
    // The run has the session until it is over.
    await expect(page.getByTestId('composer-stop')).toBeVisible()
    await press(ask, 'ask-once')

    await expect(ask).toHaveCount(0)
    await expect(page.getByTestId('transcript').getByText(/Workflow 'asking' completed/)).toBeVisible()
    await expect(page.getByTestId('composer-stop')).toHaveCount(0)
    expect(provider.prompts.filter((prompt) => prompt.includes('ASKS built'))).toHaveLength(1)
  })

  test('is ended by Stop, which takes the question back', async ({ page }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, '/workflow run --wait asking')

    await expect(page.getByTestId('permission-card')).toBeVisible()
    await page.getByTestId('composer-stop').click()

    await expect(page.getByTestId('permission-card')).toHaveCount(0)
    await expect(page.getByTestId('composer-stop')).toHaveCount(0)
    // The session is free again.
    await send(page, 'Good morning')
    await expect(page.getByTestId('transcript').getByText('The stub is done.')).toBeVisible()
  })

  test('says at once that it stops after this step, and stops saying it once it has', async ({ page }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, '/workflow run --wait twice')

    const ask = page.getByTestId('permission-card')
    await expect(ask).toContainText('echo built')
    await page.getByTestId('composer-stop-step').click()
    await expect(page.getByTestId('status-bar')).toContainText('stopping')
    await expect(page.getByTestId('composer-stop-step')).toBeDisabled()
    await press(ask, 'ask-once')

    await expect(page.getByTestId('transcript').getByText(/You stopped it/)).toBeVisible()
    await expect(page.getByTestId('status-bar')).not.toContainText('stopping')
    expect(provider.prompts.filter((prompt) => prompt.includes('ASKS shipped'))).toHaveLength(0)
  })

  test('is ended by Reject & stop before its next stage asks', async ({ page }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, '/workflow run --wait twice')

    const ask = page.getByTestId('permission-card')
    await expect(ask).toContainText('echo built')
    await press(ask, 'ask-reject-stop')

    await expect(page.getByTestId('transcript').getByText(/Workflow 'twice' cancelled/)).toBeVisible()
    await expect(page.getByTestId('transcript').getByText(/You stopped it/)).toBeVisible()
    await expect(ask).toHaveCount(0)
    await expect(page.getByTestId('composer-stop')).toHaveCount(0)
    expect(provider.prompts.filter((prompt) => prompt.includes('ASKS shipped'))).toHaveLength(0)
  })
})

test('a run of the Run button stays in the list once it is over, after a reload and a restart too', async ({ page }) => {
  await openApp(page, server)
  const sessionId = await newSession(page)
  const openPanel = async () => {
    await page.keyboard.press('Control+k')
    await page.getByTestId('palette-input').fill('workflows panel')
    await page.getByTestId('palette-input').press('Enter')
    await expect(page.getByTestId('workflow-panel')).toBeVisible()
  }
  await openPanel()
  await page.getByTestId('workflow-name').selectOption('survey')
  await page.getByTestId('workflow-run').click()

  const row = page.getByTestId('workflow-runitem')
  const stands = async () => {
    await expect(row).toHaveCount(1)
    await expect(row).toHaveAttribute('data-status', 'completed', { timeout: 60_000 })
    await expect(row).toContainText('survey')
    await expect(row.getByTestId('workflow-without')).toHaveText('1 optional stage failed')
  }
  await stands()
  await expect(page.getByTestId('transcript').getByText('runs in the background as')).toBeVisible()
  await row.getByTestId('workflow-steps').click()
  await expect(page.getByTestId('workflow-stage')).toHaveCount(2)

  await page.reload()
  await expect(page.getByTestId('session-view')).toHaveAttribute('data-session-id', sessionId)
  if (!(await page.getByTestId('workflow-panel').isVisible())) await openPanel()
  await stands()

  await server.restart()
  await expect(page.getByTestId('connection-status')).toContainText('connected', { timeout: 60_000 })
  await page.reload()
  await expect(page.getByTestId('session-view')).toHaveAttribute('data-phase', 'live')
  if (!(await page.getByTestId('workflow-panel').isVisible())) await openPanel()
  await stands()
  await row.getByTestId('workflow-steps').click()
  await expect(page.getByTestId('workflow-stage')).toHaveCount(2)
})
