import { expect, newSession, openApp, press, send, test } from './fixtures/server'

test.describe('a session', () => {
  test('create a session, send a prompt, see the echo stream in', async ({ page, server }) => {
    await openApp(page, server)
    const id = await newSession(page)
    await expect(page.locator(`[data-testid="session-link"][data-session-id="${id}"]`)).toBeVisible()

    await send(page, 'hello from the browser')
    const items = page.getByTestId('transcript-item')
    await expect(items.filter({ hasText: 'hello from the browser' }).first()).toHaveAttribute('data-kind', 'user')
    await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('hello from the browser')
    await expect(page.getByTestId('status-bar')).toHaveAttribute('data-status', 'idle')
    await expect(page.getByTestId('composer-input')).toHaveValue('')
  })

  test('model and tool text cannot inject markup', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, '<img src=x onerror="window.__pwned=1"> [x](javascript:window.__pwned=2) <script>window.__pwned=3</script>')
    await expect(page.locator('[data-kind="assistant"] blockquote')).toContainText('<img src=x')
    await expect(page.getByTestId('transcript').locator('img, script')).toHaveCount(0)
    await expect(page.getByTestId('transcript').locator('a[href^="javascript"]')).toHaveCount(0)
    expect(await page.evaluate(() => (window as unknown as { __pwned?: number }).__pwned)).toBeUndefined()
  })

  test('a tool call asks first, then shows its card and its diff', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, '::tool Write {"file_path":"notes.txt","content":"alpha\\nbeta\\n"}')

    const ask = page.getByTestId('permission-card')
    await expect(ask).toContainText('Write')
    await expect(ask).toContainText('notes.txt')
    await expect(page.getByTestId('status-bar')).toHaveAttribute('data-status', 'waiting_permission')
    await expect(page.locator('[data-testid="ask-badge"]')).toHaveText('1')
    await expect(page).toHaveTitle('(1) CandyCode')

    await press(ask, 'ask-once')
    await expect(ask).toHaveCount(0)
    const card = page.getByTestId('tool-card').filter({ hasText: 'Write' })
    await expect(card).toHaveAttribute('data-status', 'done')
    await expect(card.locator('.stats')).toHaveText('+2 −0')
    await card.locator('button.head').click()
    await expect(card.getByTestId('diff')).toContainText('alpha')
    await expect(page.locator('[data-kind="assistant"]').last()).toContainText('Tool Write returned')
    await expect(page).toHaveTitle('CandyCode')
  })

  test('a rejected call is shown refused', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, '::tool Bash {"command":"echo should-not-run"}')
    await press(page.getByTestId('permission-card'), 'ask-reject')
    const card = page.getByTestId('tool-card').filter({ hasText: 'Bash' })
    await expect(card).toHaveAttribute('data-status', /denied|error/)
    await expect(page.locator('[data-kind="assistant"]').last()).toContainText('Tool Bash failed')
  })

  test('an always can be written narrower than it is offered', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    const ask = page.getByTestId('permission-card')
    const done = page.getByTestId('tool-card').and(page.locator('[data-status="done"], [data-status="error"]'))
    await send(page, '::tool Bash {"command":"git branch feature-one"}')
    await press(ask, 'ask-always-edit')
    const scope = page.getByTestId('ask-scope-text')
    await expect(scope).toHaveValue('git branch *')

    await scope.fill('git *')
    await scope.press('Enter')
    await expect(page.getByTestId('ask-scope-refused')).toContainText('git branch *')
    await expect(scope).toBeFocused()

    await scope.fill('git branch feature-*')
    await scope.press('Enter')
    await expect(ask).toHaveCount(0)
    await expect(page.getByTestId('session-save-notice')).toContainText('git branch feature-*')
    await expect(done).toHaveCount(1)

    await send(page, '::tool Bash {"command":"git branch feature-two"}')
    await expect(done).toHaveCount(2)
    await send(page, '::tool Bash {"command":"git branch other"}')
    await press(ask, 'ask-reject')
  })

  test('a question that comes up while the user types takes none of the keys', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, '::tool Bash {"command":"echo typed \\u202e over"}')
    const input = page.getByTestId('composer-input')
    await expect(input).toHaveValue('')
    await input.pressSequentially('yes, any day now: 1 2 3 ', { delay: 30 })
    const ask = page.getByTestId('permission-card')
    await expect(ask).toBeVisible()
    await input.pressSequentially('yand1')
    await expect(input).toBeFocused()
    await expect(input).toHaveValue('yes, any day now: 1 2 3 yand1')
    await expect(ask.locator('[data-arg="command"]')).toContainText('echo typed <U+202E> over')
    await input.fill('')
    await press(ask, 'ask-reject')
    await expect(ask).toHaveCount(0)
  })

  test('a long argument name leaves its value room, and a change is drawn in the order of its characters', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    const name = 'n'.repeat(400)
    await send(page, `::tool Write {"file_path":"a.txt","content":"\\u05d0 1 2 / 3","${name}":"the value"}`)
    const ask = page.getByTestId('permission-card')
    await expect(ask).toBeVisible()
    const row = ask.locator(`[data-arg="${name}"]`)
    const card = (await ask.boundingBox())!
    const value = (await row.locator('dd').boundingBox())!
    expect(value.width).toBeGreaterThan(card.width / 2)
    expect(value.x + value.width).toBeLessThanOrEqual(card.x + card.width)
    await expect(row.locator('dd')).toHaveText('the value')
    const cell = ask.getByTestId('ask-diff').locator('.add .text, .half.add').first()
    expect(await cell.evaluate((node) => getComputedStyle(node).unicodeBidi)).toBe('bidi-override')
    await press(ask, 'ask-reject')
    await expect(ask).toHaveCount(0)
  })

  test('a prompt sent while a turn waits is queued, and goes out after', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, '::tool Bash {"command":"echo first"}')
    await expect(page.getByTestId('permission-card')).toBeVisible()

    // The composer offers the server's queueMode first — steer, as the TUI's
    // Enter does mid-turn — and queue is one pick away.
    await expect(page.getByTestId('composer-delivery')).toHaveValue('steer')
    await page.getByTestId('composer-delivery').selectOption('queue')
    await send(page, 'and then this')
    await expect(page.getByTestId('queue-entry')).toContainText('and then this')

    await press(page.getByTestId('permission-card'), 'ask-once')
    await expect(page.getByTestId('queue-entry')).toHaveCount(0)
    await expect(page.locator('[data-kind="assistant"] blockquote').last()).toHaveText('and then this')
  })

  test('Stop cancels the running turn', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, '::tool Bash {"command":"echo never"}')
    await expect(page.getByTestId('permission-card')).toBeVisible()
    await page.getByTestId('composer-stop').click()
    await expect(page.getByTestId('permission-card')).toHaveCount(0)
    await expect(page.locator('[data-kind="notice"]').last()).toContainText('Turn cancelled.')
    await expect(page.getByTestId('status-bar')).toHaveAttribute('data-status', 'idle')
  })

  test('Rewind to here takes the prompt out and puts it back in the composer', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, 'keep this')
    await expect(page.locator('[data-kind="assistant"] blockquote').last()).toHaveText('keep this')
    await send(page, 'try this')
    await expect(page.locator('[data-kind="assistant"] blockquote').last()).toHaveText('try this')
    await expect(page.getByTestId('status-bar')).toHaveAttribute('data-status', 'idle')

    await page.getByTestId('composer-input').press('Escape')
    await page.getByTestId('composer-input').press('Escape')
    await expect(page.getByTestId('rewind-point')).toHaveCount(2)
    await page.getByTestId('rewind-confirm').click()
    await expect(page.getByTestId('rewind-dialog')).toHaveCount(0)
    await expect(page.getByTestId('composer-input')).toHaveValue('try this')
    await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText(['keep this'])
  })

  test('/branch goes on in the branch', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, 'common ground')
    await expect(page.locator('[data-kind="assistant"] blockquote').last()).toHaveText('common ground')
    const before = page.url()
    await send(page, '/branch')
    await expect.poll(() => page.url()).not.toBe(before)
    await expect(page.locator('[data-kind="assistant"] blockquote').last()).toHaveText('common ground')
    await send(page, 'only here')
    await expect(page.locator('[data-kind="assistant"] blockquote').last()).toHaveText('only here')
  })

  test('a server built-in runs through command.exec', async ({ page, server }) => {
    await openApp(page, server)
    await newSession(page)
    await send(page, 'remember me')
    await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveText('remember me')
    await page.getByTestId('composer-input').fill('/cle')
    await expect(page.getByTestId('command-suggestions')).toContainText('/clear')
    await page.getByTestId('composer-input').press('Tab')
    await expect(page.getByTestId('composer-input')).toHaveValue('/clear ')
    await page.getByTestId('composer-input').press('Enter')
    await expect(page.locator('[data-kind="assistant"] blockquote')).toHaveCount(0)
    await expect(page.getByTestId('session-error')).toHaveCount(0)
  })

  test('a reply being written looks as it will when it lands, and keeps what is selected in it', async ({ page, server }) => {
    // The echo provider sends no deltas, so they are put into the page's own feed.
    let envelope: Record<string, unknown> | null = null
    let feed: (type: string, data: Record<string, unknown>) => void = () => {}
    await page.routeWebSocket(/\/ws(\?|$)/, (ws) => {
      const upstream = ws.connectToServer()
      ws.onMessage((message) => upstream.send(message))
      upstream.onMessage((message) => {
        const frame = JSON.parse(String(message)) as { method?: string, params?: { type?: string } }
        if (frame.params?.type === 'turn.started') envelope = frame as Record<string, unknown>
        ws.send(message)
      })
      feed = (type, data) => {
        const params: Record<string, unknown> = { ...(envelope?.params as object), type, data }
        delete params.seq
        ws.send(JSON.stringify({ ...envelope, params }))
      }
    })
    await openApp(page, server)
    await newSession(page)
    // The question keeps the turn running.
    await send(page, '::tool Bash {"command":"echo waits"}')
    await expect(page.getByTestId('permission-card')).toBeVisible()

    const text = 'Two **things**:\n\n1. one\n2. two\n\n```js\nconst a = 1\n```\n\n> quoted\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\nSee [the docs][d].\n\n[d]: https://example.com/\n'
    const live = page.getByTestId('live-reply')
    for (let at = 0; at < text.length; at += 9) feed('assistant.delta', { partId: 'p:text', kind: 'text', text: text.slice(at, at + 9), offset: at })
    await expect(live.getByRole('link', { name: 'the docs' })).toBeVisible()

    feed('message.created', { messageId: 'landed', role: 'assistant', kind: 'assistant', content: text })
    const landed = page.locator('.markdown').filter({ hasText: 'the docs' }).first()
    await expect(landed.locator('.block')).toHaveCount(0)
    const look = (root: Element): unknown => {
      const blocks = root.querySelectorAll('.block')
      const box = root.getBoundingClientRect()
      return { html: (blocks.length > 0 ? [...blocks] : [root]).map((part) => part.innerHTML).join(''), height: Math.round(box.height) }
    }
    expect(await live.locator('.markdown').evaluate(look)).toEqual(await landed.evaluate(look))

    await live.locator('pre code').selectText()
    feed('assistant.delta', { partId: 'p:text', kind: 'text', text: '\nAnd so on.', offset: text.length })
    await expect(live).toContainText('And so on.')
    expect(await page.evaluate(() => window.getSelection()?.toString().trim())).toBe('const a = 1')
  })
})
