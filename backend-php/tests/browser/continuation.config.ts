import { defineConfig } from '@playwright/test'
import original from '../../../playwright.config'

export default defineConfig({
  ...original,
  testDir: '.',
  retries: 0,
  reporter: 'list',
  outputDir: '../../storage/framework/testing/continuation-browser-results',
  use: { ...original.use, baseURL: 'http://127.0.0.1:5276', screenshot: 'off', trace: 'off' },
})
