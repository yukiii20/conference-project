import { expect, test, type Page } from '@playwright/test'

const KATHMANDU_OFFSET_MS = (5 * 60 + 45) * 60 * 1000
const password = 'Str0ng!Pass1'
const slug = process.env.PHP_FEEDBACK_BROWSER_SLUG ?? ''
const chairEmail = process.env.PHP_FEEDBACK_BROWSER_CHAIR_EMAIL ?? ''

function ktmInput(date: Date): string {
  return new Date(date.getTime() + KATHMANDU_OFFSET_MS).toISOString().slice(0, 16)
}

async function signIn(page: Page, email: string, role: string) {
  await page.goto(`/c/${slug}/login`)
  await page.locator('#si-email').fill(email)
  await page.locator('#si-password').fill(password)
  await page.locator('#si-role').selectOption(role)
  await page.getByRole('button', { name: 'Sign in' }).click()
}

test('fresh synthetic conference feedback survey journey through the PHP API', async ({ page }) => {
  expect(slug).toMatch(/^notif-zp[a-z0-9]{4,15}-open$/)
  expect(chairEmail).toContain(slug.replace('notif-', '').replace('-open', ''))
  const consoleErrors: string[] = []
  page.on('console', (msg) => { if (msg.type() === 'error') consoleErrors.push(msg.text()) })
  const stamp = Date.now()

  await signIn(page, 'e2e-convenor@example.com', 'convenor')
  await expect(page).toHaveURL(/\/convenor/)
  const conferenceId = (await (await page.request.get(`/api/conferences/${slug}`)).json()).conference.id as string
  const room = await page.request.post(`/api/conferences/${conferenceId}/rooms`, { data: { name: `Feedback Browser Hall ${stamp}`, equipment: [] } })
  expect(room.status()).toBe(201)
  const startsAt = new Date(Date.now() - 2 * 60 * 60 * 1000)
  startsAt.setUTCMinutes(0, 0, 0)
  const session = await page.request.post(`/api/conferences/${conferenceId}/sessions`, {
    data: { title: `Feedback Browser Session ${stamp}`, session_type: 'paper', track_id: null, room_id: (await room.json()).id,
      starts_at: startsAt.toISOString(), ends_at: new Date(startsAt.getTime() + 60 * 60 * 1000).toISOString(), status: 'draft' },
  })
  expect(session.status()).toBe(201)
  const candidates = (await (await page.request.get(`/api/conferences/${conferenceId}/sessions/chair-candidates`)).json()).candidates as Array<{ user_id: string; full_name: string }>
  const chair = candidates.find((candidate) => candidate.full_name === 'E2E Chair')
  expect(chair).toBeTruthy()
  expect((await page.request.post(`/api/conferences/${conferenceId}/sessions/${(await session.json()).id}/chairs`, { data: { user_id: chair!.user_id } })).status()).toBe(201)

  await page.locator('[id$="-sidebar"]').getByRole('link', { name: 'Event' }).click()
  await page.getByRole('link', { name: 'Feedback', exact: true }).click()
  await page.getByRole('tab', { name: 'Feedback survey' }).click()
  await expect(page.getByRole('heading', { name: 'Feedback survey' })).toBeVisible()
  await page.getByRole('button', { name: 'Create the survey' }).click()
  await page.getByLabel('Title').fill('Synthetic browser feedback')
  await page.getByLabel('Opens (Nepal time)').fill(ktmInput(new Date(Date.now() - 60 * 60 * 1000)))
  await page.getByLabel('Closes (Nepal time)').fill(ktmInput(new Date(Date.now() + 7 * 24 * 60 * 60 * 1000)))
  await page.getByRole('button', { name: 'Add question' }).click()
  await page.getByLabel('Question 1').fill('Would you attend another conference?')
  await page.getByRole('button', { name: 'Save survey' }).click()
  await expect(page.getByText('Survey saved.')).toBeVisible()
  await page.getByRole('button', { name: 'Open survey' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Open' }).click()
  await expect(page.getByText('The survey is open.')).toBeVisible()

  await page.context().clearCookies()
  await signIn(page, chairEmail, 'session_chair')
  await expect(page).toHaveURL(/\/portal/)
  await page.getByRole('link', { name: 'Give feedback' }).first().click()
  await expect(page.getByRole('heading', { name: 'Synthetic browser feedback' })).toBeVisible()
  await page.getByRole('radio', { name: '4 out of 5' }).first().check({ force: true })
  await page.getByLabel('Any other comments or suggestions?').fill(`Anonymous PHP browser comment ${stamp}`)
  await page.getByLabel("Answer anonymously (the organisers won't see your name)").check()
  await page.getByRole('button', { name: 'Send feedback' }).click()
  await expect(page.getByText('Thank you - your feedback is in.')).toBeVisible()

  await page.context().clearCookies()
  await signIn(page, 'e2e-convenor@example.com', 'convenor')
  await expect(page).toHaveURL(/\/convenor/)
  await page.goto('/convenor/event/feedback')
  await page.getByRole('tab', { name: 'Feedback survey' }).click()
  const comment = page.getByText(`Anonymous PHP browser comment ${stamp}`)
  await expect(comment).toBeVisible()
  await expect(comment.locator('xpath=..')).toContainText('Anonymous')
  await expect(comment.locator('xpath=..')).not.toContainText('E2E Chair')
  await expect(page.getByRole('link', { name: 'Download Excel' })).toBeVisible()
  expect(consoleErrors).toEqual([])
})
