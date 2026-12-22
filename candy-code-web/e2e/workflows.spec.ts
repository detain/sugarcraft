import { CandyCodeServer, expect, newSession, openApp, press, send, test } from './fixtures/server'
import { startStubProvider, type StubProvider } from './fixtures/provider'

/** Workflows with agents in them, over a model of this machine. */
const ASKING = `name: asking
stages:
  - name: build
    prompt: 'ASKS built'
`

let provider: StubProvider
let server: CandyCodeServer

test.beforeEach(async () => {
  provider = await startStubProvider()
  server = await CandyCodeServer.start((scratch) => {
    provider.configure(scratch, { asking: ASKING })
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
})
