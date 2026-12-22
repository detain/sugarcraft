import { expect, newSession, openApp, send, test } from './fixtures/server'

/** "Show sub-agents": the sidebar unfolds a session into its runs, and a run opens in the Agents panel. */
for (const [name, viewport] of [['desktop', { width: 1280, height: 800 }], ['a phone', { width: 400, height: 800 }]] as const) {
  test(`a finished sub-agent is found in the sidebar and opened, on ${name}`, async ({ page, server }) => {
    await page.setViewportSize(viewport)
    const phone = viewport.width <= 760
    await openApp(page, server)
    if (phone) await page.getByTestId('menu-button').click()
    const id = await newSession(page)
    await send(page, '::tool Task {"description":"echo a greeting","prompt":"hello from the parent","agent":"reviewer"}')
    const ask = page.getByTestId('permission-card')
    const node = page.getByTestId('tool-card').filter({ hasText: 'Task' }).getByTestId('agent-node')
    await expect(ask.or(node).first()).toBeVisible()
    if (await ask.count() > 0) await ask.getByTestId('ask-once').click()
    await expect(node.first()).toHaveAttribute('data-status', /done|failed|empty/)
    await expect(page.getByTestId('status-bar')).toHaveAttribute('data-status', 'idle')

    if (phone) await page.getByTestId('menu-button').click()
    await expect(page.getByTestId('tree-row')).toHaveCount(0)
    await page.getByTestId('show-nested').check()
    // The listing of this tab is older than the run: a reload reads it anew.
    await page.reload()
    if (phone) await page.getByTestId('menu-button').click()
    await expect(page.getByTestId('show-nested')).toBeChecked()
    const expander = page.getByTestId(`expand-${id}`)
    await expect(expander).toContainText('1')
    if (phone) {
      const box = await expander.boundingBox()
      expect(Math.min(box?.width ?? 0, box?.height ?? 0)).toBeGreaterThanOrEqual(44)
    }
    await expander.click()
    const row = page.getByTestId('tree-row')
    await expect(row).toHaveCount(1)
    await expect(row).toContainText('echo a greeting')
    if (process.env.SHOTS) await page.screenshot({ path: `${process.env.SHOTS}/tree-${viewport.width}.png` })

    await row.locator('a').click()
    await expect(page).toHaveURL(new RegExp(`#/s/${id}/a/`))
    await expect(page.getByTestId('agent-view').getByTestId('agent-transcript')).toContainText('hello from the parent')
    if (phone) await expect(page.getByTestId('sidebar')).not.toBeInViewport()
    if (process.env.SHOTS) await page.screenshot({ path: `${process.env.SHOTS}/run-${viewport.width}.png` })

    // The address alone brings it back.
    await page.reload()
    await expect(page.getByTestId('agent-view')).toContainText('reviewer')
  })
}
