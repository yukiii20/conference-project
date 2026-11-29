import { defineConfig } from '@playwright/test'
import shared from '../../../playwright.config'

export default defineConfig({
  ...shared,
  testDir: '.',
  reporter: 'list',
  use: { ...shared.use, baseURL: 'http://localhost:5173' },
})
