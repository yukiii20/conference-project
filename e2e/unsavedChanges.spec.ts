import { expect, test, type Page } from '@playwright/test'

// The unsaved-changes guard beyond the convenor area (convenorPortal.spec.ts covers that one): the Super Admin
// sections, the account pages, and the browser's own question when the tab is closed or reloaded.
const FIXTURE = {
  conferenceSlug: 'e2e-conf',
  adminEmail: 'e2e-admin@example.com',
  authorEmail: 'e2e-author@example.com',
  password: 'Str0ng!Pass1',
}

async function signIn(page: Page, email: string, role: string) {
  await page.goto(`/c/${FIXTURE.conferenceSlug}/login`)
  await page.locator('#si-email').fill(email)
  await page.locator('#si-password').fill(FIXTURE.password)
  await page.locator('#si-role').selectOption(role)
  await Promise.all([
    page.waitForResponse((res) => res.url().includes('/api/auth/login')),
    page.getByRole('button', { name: 'Sign in' }).click(),
  ])
}

const discardDialog = (page: Page) => page.getByRole('dialog', { name: 'Discard changes?' })

test('profile: leaving with an unsaved edit asks first; nothing changed, nothing asked', async ({ page }) => {
  await signIn(page, FIXTURE.authorEmail, 'author')
  await page.goto('/profile')
  const name = page.locator('#full_name')
  await expect(name).not.toHaveValue('')
  const original = await name.inputValue()

  // Typing and changing back is not an unsaved change.
  await name.fill(`${original} x`)
  await name.fill(original)
  await page.getByRole('link', { name: 'My portal' }).click()
  await expect(page).toHaveURL(/\/portal/)
  await expect(discardDialog(page)).toHaveCount(0)

  await page.goto('/profile')
  await expect(name).not.toHaveValue('')
  await name.fill(`${original} unsaved`)
  await page.getByRole('link', { name: 'My portal' }).click()
  await expect(discardDialog(page)).toBeVisible()
  await discardDialog(page).getByRole('button', { name: 'Keep editing' }).click()
  await expect(page).toHaveURL(/\/profile$/)
  await expect(name).toHaveValue(`${original} unsaved`)

  await page.getByRole('link', { name: 'My portal' }).click()
  await discardDialog(page).getByRole('button', { name: 'Discard changes' }).click()
  await expect(page).toHaveURL(/\/portal/)
})

test('super admin: switching section with an unsaved setting asks first', async ({ page }) => {
  await page.goto('/super-admin/login')
  await page.locator('#sa-email').fill(FIXTURE.adminEmail)
  await page.locator('#sa-password').fill(FIXTURE.password)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/super-admin$/)

  await page.getByRole('tab', { name: 'Platform settings', exact: true }).first().click()
  const platformName = page.locator('#ps-name')
  await expect(platformName).not.toHaveValue('')
  await platformName.fill(`${await platformName.inputValue()} unsaved`)
  await page.getByRole('tab', { name: 'Users', exact: true }).first().click()
  await expect(discardDialog(page)).toBeVisible()
  await discardDialog(page).getByRole('button', { name: 'Keep editing' }).click()
  await expect(platformName).toHaveValue(/ unsaved$/)

  await page.getByRole('tab', { name: 'Users', exact: true }).first().click()
  await discardDialog(page).getByRole('button', { name: 'Discard changes' }).click()
  await expect(platformName).toHaveCount(0)
})

test('closing or reloading the tab with an unsaved edit gets the browser question; without one it does not', async ({ page }) => {
  await signIn(page, FIXTURE.authorEmail, 'author')
  await page.goto('/profile')
  const name = page.locator('#full_name')
  await expect(name).not.toHaveValue('')

  const dialogs: string[] = []
  page.on('dialog', async (dialog) => {
    dialogs.push(dialog.type())
    await dialog.dismiss()   // stay on the page
  })

  // Nothing changed yet: the page closes without a question.
  const second = await page.context().newPage()
  await second.goto('/profile')
  await expect(second.locator('#full_name')).not.toHaveValue('')
  const secondDialogs: string[] = []
  second.on('dialog', async (dialog) => { secondDialogs.push(dialog.type()); await dialog.accept() })
  await second.close({ runBeforeUnload: true })
  await expect.poll(() => second.isClosed()).toBe(true)
  expect(secondDialogs).toEqual([])

  // An unsaved edit: the browser asks, and dismissing keeps the page and the text.
  await name.fill(`${await name.inputValue()} unsaved`)
  await page.close({ runBeforeUnload: true })
  await expect.poll(() => dialogs).toEqual(['beforeunload'])
  expect(page.isClosed()).toBe(false)
  await expect(name).toHaveValue(/ unsaved$/)
})

test('a dialog with an unsaved edit asks before Escape/backdrop/× close it; untouched or saved, it just closes', async ({ page }) => {
  // A suggestion to open (visitor, as in suggestions.spec.ts).
  const message = `Dialog guard suggestion ${Date.now()}`
  await page.goto('/')
  await page.getByRole('link', { name: 'Feedback' }).click()
  await page.getByRole('button', { name: 'Question' }).click()
  await page.locator('#suggestion-message').fill(message)
  await page.getByRole('button', { name: 'Send', exact: true }).click()
  await expect(page.getByText('Thanks — your suggestion has been sent.')).toBeVisible()

  await page.goto('/super-admin/login')
  await page.locator('#sa-email').fill(FIXTURE.adminEmail)
  await page.locator('#sa-password').fill(FIXTURE.password)
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/super-admin$/)
  await page.getByRole('tab', { name: /^Suggestions/ }).first().click()
  const row = page.locator('tr', { hasText: message })
  const dialog = page.getByRole('dialog', { name: 'Suggestion' })
  const note = page.locator('#suggestion-detail-note')

  // Opened and closed without an edit: no question.
  await row.getByRole('button', { name: 'View full suggestion' }).click()
  await expect(note).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(dialog).toHaveCount(0)
  await expect(discardDialog(page)).toHaveCount(0)

  // An unsaved note: Escape asks; "Keep editing" keeps the dialog and the text.
  await row.getByRole('button', { name: 'View full suggestion' }).click()
  await note.fill('Half-written internal note')
  await page.keyboard.press('Escape')
  await expect(discardDialog(page)).toBeVisible()
  await expect(discardDialog(page)).toContainText('changes in this dialog')
  await discardDialog(page).getByRole('button', { name: 'Keep editing' }).click()
  await expect(note).toHaveValue('Half-written internal note')

  // A click on the backdrop asks too; "Discard changes" closes the dialog.
  await page.mouse.click(5, 5)
  await expect(discardDialog(page)).toBeVisible()
  await discardDialog(page).getByRole('button', { name: 'Discard changes' }).click()
  await expect(dialog).toHaveCount(0)

  // Nothing is left behind: switching section afterwards does not ask either.
  await page.getByRole('tab', { name: 'Users', exact: true }).first().click()
  await expect(discardDialog(page)).toHaveCount(0)
})
