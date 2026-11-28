import { expect, test } from '@playwright/test'

const stamp = process.env.PHP_ME_BROWSER_STAMP ?? ''

test('conference session reaches all nine me routes through the browser', async ({ page }) => {
  expect(stamp).toMatch(/^[a-z0-9]{4,20}$/)
  await page.goto('/c/e2e-conf/login')
  await page.locator('#si-email').fill(`notify-owner-${stamp}@example.test`)
  await page.locator('#si-password').fill('Str0ng!Pass1')
  await page.locator('#si-role').selectOption('staff')
  await page.getByRole('button', { name: 'Sign in' }).click()
  await expect(page).toHaveURL(/\/portal/)

  await page.goto('/profile')
  await expect(page.getByRole('heading', { name: 'My profile' })).toBeVisible()
  await page.getByLabel('Phone number').fill('9877777777')
  await page.getByLabel('Institution').fill('PHP browser contract institute')
  await page.getByRole('button', { name: 'Save', exact: true }).click()
  await expect(page.getByText('Profile saved.')).toBeVisible()
  await page.reload()
  await expect(page.getByLabel('Institution')).toHaveValue('PHP browser contract institute')

  const results = await page.evaluate(async () => {
    async function json(path: string, method = 'GET', body?: FormData) {
      const response = await fetch('/api/me/' + path, { method, body })
      return { status: response.status, body: await response.json() }
    }
    const canvas = document.createElement('canvas')
    canvas.width = 8
    canvas.height = 4
    const blob = await new Promise<Blob>((resolve, reject) => {
      canvas.toBlob((image) => image ? resolve(image) : reject(new Error('Could not generate PNG fixture.')))
    })
    const file = new FormData()
    file.append('file', blob, 'synthetic.png')
    const photo = await json('photo', 'POST', file)
    const profile = await json('profile')
    const image = await fetch('/files/public/' + photo.body.path)
    const dimensions = await createImageBitmap(await image.blob())
    const removed = await json('photo', 'DELETE')
    const removedImage = await fetch('/files/public/' + photo.body.path, { cache: 'no-store' })
    const clearedProfile = await json('profile')
    const notificationsBefore = await json('notifications?unread=true')
    const single = await json('notifications/' + notificationsBefore.body.notifications[0].id + '/read', 'POST')
    const notificationsAfterOne = await json('notifications?unread=true')
    const all = await json('notifications/read-all', 'POST')
    const notificationsAfterAll = await json('notifications?unread=true')
    const sessions = await json('chair-sessions')
    const certificates = await json('certificates')

    return {
      photoStatus: photo.status,
      profilePhotoMatches: profile.body.user.photo_path === photo.body.path,
      image: [image.status, image.headers.get('content-type'), dimensions.width, dimensions.height],
      removedStatus: removed.status,
      removedImageStatus: removedImage.status,
      clearedPhoto: clearedProfile.body.user.photo_path,
      notificationStatuses: [notificationsBefore.status, single.status, notificationsAfterOne.status, all.status, notificationsAfterAll.status],
      unreadCounts: [notificationsBefore, notificationsAfterOne, notificationsAfterAll].map((r) => r.body.notifications.length),
      sessions: [sessions.status, ...sessions.body.sessions.map((row: { title: string }) => row.title)],
      certificates: [certificates.status, ...certificates.body.certificates.map((row: { status: string, certificate_type: string }) => [row.status, row.certificate_type])],
    }
  })
  expect(results).toEqual({
    photoStatus: 200,
    profilePhotoMatches: true,
    image: [200, 'image/png', 512, 512],
    removedStatus: 200,
    removedImageStatus: 404,
    clearedPhoto: null,
    notificationStatuses: [200, 200, 200, 200, 200],
    unreadCounts: [2, 1, 0],
    sessions: [200, 'Visible contract chair session'],
    certificates: [200, ['revoked', 'staff']],
  })
})
