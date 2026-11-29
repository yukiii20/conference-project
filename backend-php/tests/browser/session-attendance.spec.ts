import { expect, test } from '@playwright/test'

test('assigned chair checks a fixture attendee into separate sessions by name and QR', async ({ page }) => {
  test.setTimeout(65_000)
  const marker = process.env.PHP_SESSION_ATTENDANCE_RUN ?? ''
  expect(marker).toMatch(/^zpsatt[a-z0-9]{3,10}$/)
  const conference = `notif-${marker}-open`
  const password = 'Str0ng!Pass1'
  const signIn = async (email: string, role: string) => {
    await page.context().clearCookies()
    const response = await page.request.post('/api/auth/login', { data: { email, password, role, conference } })
    expect(response.status()).toBe(200)
    return (await response.json()).user.id as string
  }
  const chairEmail = `contract-chair-${marker}@example.com`
  const chair = await signIn(chairEmail, 'session_chair')
  await signIn('e2e-convenor@example.com', 'convenor')
  const resolved = await page.request.get(`/api/conferences/${conference}`)
  expect(resolved.status()).toBe(200)
  const base = `/api/conferences/${(await resolved.json()).conference.id}`
  const room = await page.request.post(base + '/rooms', { data: { name: 'Synthetic chair attendance room', equipment: [] } })
  expect(room.status()).toBe(201)
  const roomId = (await room.json()).id
  const sessions = []
  const start = Date.now() + 3600_000
  for (const [index, kind] of ['Manual', 'QR'].entries()) {
    const title = `${kind} chair attendance ${marker}`
    const response = await page.request.post(base + '/sessions', { data: {
      title, session_type: 'paper', track_id: null, room_id: roomId, status: 'published',
      starts_at: new Date(start + index * 3600_000).toISOString(),
      ends_at: new Date(start + (index + 1) * 3600_000).toISOString(),
    } })
    expect(response.status()).toBe(201)
    const id = (await response.json()).id
    expect((await page.request.post(base + `/sessions/${id}/chairs`, { data: { user_id: chair } })).status()).toBe(201)
    sessions.push({ title, id })
  }

  await signIn(`contract-attendee-confirmed-${marker}@example.com`, 'attendee')
  const png = await page.request.get(base + '/my-registration/qr.png')
  expect(png.status()).toBe(200)
  const qr = await png.body()
  await signIn(chairEmail, 'session_chair')
  await page.goto('/portal/session-chair')
  const open = async (title: string) => {
    const row = page.getByRole('listitem').filter({ hasText: title })
    await expect(row).toBeVisible({ timeout: 20_000 })
    await row.getByRole('button', { name: 'Mark attendance' }).click()
    await page.getByRole('button', { name: 'Check attendees into this session' }).click()
  }
  await open(sessions[0].title)
  await page.getByRole('tab', { name: 'Enter ticket code' }).click()
  await page.getByPlaceholder('Name, email or ticket code').fill('Contract confirmed Attendee', { timeout: 12_000 })
  await page.getByRole('listitem').filter({ hasText: 'Contract confirmed Attendee' }).getByRole('button', { name: 'Select' }).click()
  await expect(page.getByText('Checked in: Contract confirmed Attendee')).toBeVisible({ timeout: 12_000 })
  await page.getByRole('button', { name: 'Back to my sessions' }).click()
  await open(sessions[1].title)
  await page.getByRole('tab', { name: 'Upload QR image' }).click()
  await page.locator('input[type="file"]').setInputFiles({ name: 'synthetic-ticket.png', mimeType: 'image/png', buffer: qr })
  await expect(page.getByText('Checked in: Contract confirmed Attendee')).toBeVisible({ timeout: 12_000 })
})
