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
