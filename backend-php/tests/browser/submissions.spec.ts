import { expect, test } from '@playwright/test'
import { createRequire } from 'node:module'

test('author creates a conference draft and submits it for review', async ({ page }) => {
  const slug = process.env.PHP_SUBMISSION_BROWSER_SLUG ?? ''
  expect(slug).toMatch(/^notif-zp[a-z0-9]{4,15}-open$/)
  const email = `browser-submission-${Date.now()}@example.test`
  const password = 'Str0ng!Pass1'
  const track = 'Browser submission track'
  const title = 'Browser verification abstract'
  const { PDFDocument } = createRequire(new URL('../../../server/package.json', import.meta.url))('pdf-lib')
  const browserPdf = await PDFDocument.create()
  browserPdf.addPage()
  browserPdf.setAuthor('Synthetic browser author')
  const pdfBuffer = Buffer.from(await browserPdf.save())
  await page.goto(`/c/${slug}/login`)
  await page.evaluate(async ({ slug, email, password, track }) => {
    async function request(path: string, status: number, method = 'GET', body?: unknown) {
      const response = await fetch('/api' + path, {
        method, headers: body ? { 'Content-Type': 'application/json' } : undefined,
        body: body ? JSON.stringify(body) : undefined,
      })
      if (response.status !== status) throw new Error(`Fixture request ${method} returned ${response.status}, expected ${status}.`)
      return response.json()
    }
    const { conference } = await request('/conferences/' + slug, 200)
    const base = '/conferences/' + conference.id
    await request('/auth/register', 201, 'POST', {
      conference_id: conference.id, email, password, requested_role: 'author',
      full_name: 'Browser Abstract Author', phone: '9877777777',
    })
    await request('/auth/login', 200, 'POST', { email: 'e2e-convenor@example.com', password, role: 'convenor', conference: slug })
    const { requests } = await request(base + '/role-requests?status=pending', 200)
    const applicant = requests.find((row: { applicant_email: string }) => row.applicant_email === email)
    await request('/role-requests/' + applicant.id + '/approve', 200, 'POST')
    await request(base + '/tracks', 201, 'POST', { name: track })
    const now = Date.now()
    await request(base + '/deadlines', 200, 'PUT', { deadlines: [{
      deadline_type: 'abstract_submission',
      opens_at: new Date(now - 3600000).toISOString(),
      closes_at: new Date(now + 3600000).toISOString(),
    }] })
    await request('/auth/logout', 200, 'POST')
  }, { slug, email, password, track })
  await page.reload()
  await page.locator('#si-email').fill(email)
  await page.locator('#si-password').fill(password)
  await page.locator('#si-role').selectOption('author')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/portal/)
  const authorForm = page.waitForResponse((response) =>
    response.url().includes('/author-form') && response.status() === 200,
  )
  await page.locator('[id$="-sidebar"]').getByRole('link', { name: 'My submissions' }).click()
  await authorForm
  await page.getByRole('tab', { name: 'New abstract' }).click()
  await page.locator('select').first().selectOption({ label: track })
  await page.locator('form').getByRole('textbox').nth(0).fill(title)
  await page.locator('form textarea').first().fill('A synthetic abstract for browser parity verification.')
  await page.getByPlaceholder('Add a keyword and press Enter').fill('synthetic')
  await page.getByRole('button', { name: 'Add', exact: true }).click()
  await page.getByRole('button', { name: 'Create draft' }).click()
  await expect(page.getByText('Draft', { exact: true }).first()).toBeVisible()
  await page.locator('input[type="file"]').first().setInputFiles({
    name: 'Browser-author.pdf', mimeType: 'application/pdf', buffer: pdfBuffer,
  })
  await expect(page.getByText('Browser-author.pdf')).toBeVisible()
  const download = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Download', exact: true }).click()
  expect((await download).suggestedFilename()).toBe('Browser-author.pdf')
  await page.getByRole('button', { name: 'Submit for review', exact: true }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Submit for review' }).click()
  await expect(page.getByText('Submitted.')).toBeVisible()
})
