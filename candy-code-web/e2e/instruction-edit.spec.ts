import { readFileSync, rmSync, statSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import { expect, newSession, openApp, test } from './fixtures/server'

test('an instruction file is edited from its own text, and Escape and a reload ask before they drop the edit', async ({ page, server }) => {
  const file = join(server.repo, 'AGENTS.md')
  writeFileSync(file, 'one\ntwo\r\nthree\r\n', { mode: 0o640 })
  await openApp(page, server)
  await newSession(page)

  await page.getByTestId('panels-toggle').click()
  await page.getByTestId('panel-tab-context').click()
  const text = page.getByTestId('instruction-edit-text')
  await page.locator(`[data-testid^="context-edit-"][data-testid$="/AGENTS.md"]`).first().click()
  await expect(text).toHaveValue('one\ntwo\nthree\n')
  await text.fill('one\ntwo\nTHREE\n')

  // No to the question stays, with the drawer behind it.
  page.once('dialog', (dialog) => void dialog.dismiss())
  await text.press('Escape')
  await expect(text).toHaveValue('one\ntwo\nTHREE\n')
  await expect(page.getByTestId('side-panels')).toBeVisible()

  // Leaving the page asks as well, and staying keeps the text.
  const asked = page.waitForEvent('dialog')
  const reload = page.evaluate(() => location.reload())
  const question = await asked
  expect(question.type()).toBe('beforeunload')
  await question.dismiss()
  await reload
  await expect(text).toHaveValue('one\ntwo\nTHREE\n')

  await page.getByTestId('instruction-edit-save').click()
  await expect(page.getByTestId('instruction-edit-modal')).toHaveCount(0)
  expect(readFileSync(file, 'utf8')).toBe('one\ntwo\r\nTHREE\r\n')
  expect(statSync(file).mode & 0o777).toBe(0o640)
  // The server and its repository are shared with the other specs.
  rmSync(file)
})
