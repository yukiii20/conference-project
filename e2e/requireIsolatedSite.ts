import type { FullConfig } from '@playwright/test'

/**
 * Runs once before any browser test. These tests sign people up, send suggestions and change
 * conferences, so they may only run against a seeded test site. The seeded conference "e2e-conf"
 * exists there and never in the working database; without it the whole run is refused.
 */
export default async function requireIsolatedSite(config: FullConfig): Promise<void> {
  const baseURL = config.projects[0]?.use.baseURL
  let status = 0
  if (baseURL) status = await fetch(new URL('/api/conferences/e2e-conf', baseURL)).then((r) => r.status, () => 0)
  if (status !== 200) {
    throw new Error(
      `Refusing to run browser tests: ${baseURL} is not a seeded test site (no "e2e-conf" conference). ` +
        'Never point these tests at the working database.',
    )
  }
}
