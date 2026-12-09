// Firefox and WebKit runs of the same browser tests (same guard, timeouts and isolated test site as
// playwright.config.ts). Needs `npx playwright install firefox webkit`. WebKit is Playwright's build, not every
// Safari version. Example (Docker test copy, one worker):
//   LAB_PW_ARGS="--config playwright.crossbrowser.config.ts --project firefox" bash scripts/test-lab/lab.sh e2e-docker
import { defineConfig, devices } from '@playwright/test'
import base from './playwright.config'

export default defineConfig({
  ...base,
  // The base config points Chromium at an installed build; Firefox and WebKit use their own.
  use: { ...base.use, launchOptions: {} },
  projects: [
    { name: 'firefox', use: { ...devices['Desktop Firefox'] } },
    { name: 'webkit', use: { ...devices['Desktop Safari'] } },
  ],
})
