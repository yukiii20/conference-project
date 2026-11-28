import { expect, test } from '@playwright/test'

test('home page requests public conference counts and deadlines', async ({ page }) => {
  const endpoints = [
    '/api/conferences/public',
    '/api/conferences/public-track-count',
    '/api/conferences/public-stats',
    '/api/conferences/public-deadlines?deadline_type=abstract_submission',
    '/api/conferences/public-deadlines?deadline_type=registration',
  ]
  const responses = endpoints.map((endpoint) =>
    page.waitForResponse((response) => response.url().endsWith(endpoint)))
  await page.goto('/')
  const [conferences, tracks, stats, abstracts, registration] = await Promise.all(responses)
  expect([conferences, tracks, stats, abstracts, registration].map((response) => response.status()))
    .toEqual([200, 200, 200, 200, 200])
  expect((await conferences.json()).conferences).toEqual(expect.arrayContaining([
    expect.objectContaining({ slug: 'e2e-conf' }),
  ]))
  expect((await tracks.json()).count).toEqual(expect.any(Number))
  expect(await stats.json()).toEqual({
    conferences: expect.any(Number),
    submissions: expect.any(Number),
    registrations: expect.any(Number),
    countries: expect.any(Number),
  })
  expect((await abstracts.json()).deadlines).toEqual(expect.any(Array))
  expect((await registration.json()).deadlines).toEqual(expect.any(Array))
})
