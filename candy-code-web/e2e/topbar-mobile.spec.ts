import { expect, test } from './fixtures/server'

/**
 * ISS-105: at phone width the top bar must not push the page into horizontal
 * scroll. The bar wraps into two rows (actions under brand and status) once
 * the viewport drops to 480px, and the whole document stays inner-width wide.
 */
test.describe('top bar on a phone', () => {
  test('nothing overflows the viewport at 375px', async ({ page, server }) => {
    await page.setViewportSize({ width: 375, height: 740 })
    await page.goto(server.freshSignInUrl())
    await expect(page.getByTestId('connection-status')).toContainText('connected')
    await expect(page.getByTestId('dashboard')).toBeVisible()

    const widths = await page.evaluate(() => ({
      document: document.documentElement.scrollWidth,
      inner: window.innerWidth,
      bar: (() => {
        const bar = document.querySelector('.topbar')!
        return { scroll: bar.scrollWidth, client: bar.clientWidth }
      })(),
    }))
    expect(widths.document, `document scrollWidth ${widths.document} overflows ${widths.inner}`).toBeLessThanOrEqual(widths.inner)
    expect(widths.bar.scroll, `topbar scrollWidth ${widths.bar.scroll} overflows ${widths.bar.client}`).toBeLessThanOrEqual(widths.bar.client)
  })

  test('the wrapped bar keeps every action reachable', async ({ page, server }) => {
    await page.setViewportSize({ width: 375, height: 740 })
    await page.goto(server.freshSignInUrl())
    await expect(page.getByTestId('connection-status')).toContainText('connected')

    await expect(page.getByTestId('settings-link')).toBeVisible()
    await expect(page.getByRole('button', { name: /sign out/ })).toBeVisible()
    await page.getByTestId('settings-link').click()
    await expect(page).toHaveURL(/#\/settings/)
  })

  test('the closed drawer drops its stops and the ☰ control carries the state (candy-code-web-005)', async ({ page, server }) => {
    await page.setViewportSize({ width: 375, height: 740 })
    await page.goto(server.freshSignInUrl())
    await expect(page.getByTestId('connection-status')).toContainText('connected')

    const menu = page.getByTestId('menu-button')
    const sidebar = page.locator('#session-sidebar')
    // Closed: off-canvas, hidden, inert, and the disclosure says so.
    await expect(menu).toHaveAttribute('aria-expanded', 'false')
    await expect(menu).toHaveAttribute('aria-controls', 'session-sidebar')
    await expect(sidebar).toHaveAttribute('inert', '')
    await expect(sidebar).not.toBeVisible()
    // The search field inside the closed drawer is unreachable by keyboard.
    // Drive focus() inside the page rather than through the locator: the
    // element is visibility:hidden, so a Playwright action would stall on its
    // own actionability check instead of proving the inert refusal.
    await expect.poll(() => page.evaluate(() => {
      const box = document.querySelector<HTMLInputElement>('#session-sidebar input[type="search"]')
      if (box === null) return 'no search box'
      box.focus()
      return document.activeElement === box ? 'focused' : 'refused'
    })).toBe('refused')

    // Open: focus moves into the drawer and inert lifts.
    await menu.click()
    await expect(menu).toHaveAttribute('aria-expanded', 'true')
    await expect(sidebar).toBeVisible()
    await expect(sidebar).not.toHaveAttribute('inert')
    await expect.poll(() => page.evaluate(() => {
      const active = document.activeElement
      return active !== null && document.getElementById('session-sidebar')?.contains(active)
    })).toBe(true)

    // Escape: the drawer closes and focus returns to the ☰ control.
    await page.keyboard.press('Escape')
    await expect(menu).toHaveAttribute('aria-expanded', 'false')
    await expect(sidebar).toHaveAttribute('inert', '')
    await expect(menu).toBeFocused()
  })
})
