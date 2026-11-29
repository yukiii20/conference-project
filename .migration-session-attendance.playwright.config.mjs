import { defineConfig } from '@playwright/test'
import root from './playwright.config.ts'
export default defineConfig({ ...root, testDir: './backend-php/tests/browser', reporter: 'list', outputDir: process.env.MIGRATION_BROWSER_OUTPUT, use: { ...root.use, baseURL: 'http://127.0.0.1:5280', screenshot: 'off', trace: 'off' } })
