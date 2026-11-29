import { expect, test } from '@playwright/test'

test('confirmed synthetic attendee can load their owner registration QR in the portal', async ({ page }) => {
  const marker = process.env.PHP_REGISTRATION_RUN ?? ''
  expect(marker).toMatch(/^zp[a-z0-9]{4,15}$/)
  const conference = `notif-${marker}-open`
  const login = await page.request.post('/api/auth/login', {
    data: { email: `contract-attendee-confirmed-${marker}@example.com`, password: 'Str0ng!Pass1', role: 'attendee', conference },
  })
  expect(login.status()).toBe(200)
  const ownerQr = page.waitForResponse(response => new URL(response.url()).pathname.endsWith('/my-registration/qr.png'))
  await page.goto(`/c/${conference}`)
  const qr = page.getByAltText('Your check-in QR code')
  // The single-worker Windows PHP server queues the conference page's parallel reads.
  await expect(qr).toBeVisible({ timeout: 20_000 })
  await expect.poll(() => qr.evaluate((image: HTMLImageElement) => image.naturalWidth)).toBe(320)
  expect((await ownerQr).status()).toBe(200)
})

test('convenor can filter the synthetic registration directory and download CSV', async ({ page }) => {
  const marker = process.env.PHP_REGISTRATION_RUN ?? ''
  expect(marker).toMatch(/^zp[a-z0-9]{4,15}$/)
  const conference = `notif-${marker}-open`
  const login = await page.request.post('/api/auth/login', {
    data: { email: 'e2e-convenor@example.com', password: 'Str0ng!Pass1', role: 'convenor', conference },
  })
  expect(login.status()).toBe(200)
  await page.goto('/convenor')
  await page.locator('[id$="-sidebar"]').getByRole('link', { name: 'Event' }).click()
  await page.getByRole('link', { name: 'Attendance', exact: true }).click()
  const pending = page.getByRole('row', { name: /Contract pending Attendee/ })
  const confirmed = page.getByRole('row', { name: /Contract confirmed Attendee/ })
  await expect(pending).toBeVisible({ timeout: 20_000 })
  await expect(confirmed).toBeVisible()
  await page.getByLabel('Receipt filter').selectOption('awaiting_receipt')
  await expect(confirmed).toHaveCount(0, { timeout: 12_000 })
  await expect(pending).toBeVisible()
  const downloaded = page.waitForEvent('download')
  await page.getByRole('link', { name: 'Export CSV' }).click()
  const csv = await downloaded
  expect(csv.suggestedFilename()).toBe('registrations.csv')
  const stream = await csv.createReadStream()
  const chunks: Buffer[] = []
  for await (const chunk of stream) chunks.push(chunk)
  const text = Buffer.concat(chunks).toString('utf8')
  expect(text).toContain('"Registration number","Name","Email"')
  expect(text).toContain(`"contract-attendee-confirmed-${marker}@example.com"`)
  expect(text).toContain(`"contract-attendee-pending-${marker}@example.com"`)
  expect(text).not.toContain('qr-fixture-')
})
