import { defineConfig } from '@playwright/test'
import root from './playwright.config.ts'
export default defineConfig({ ...root, reporter: 'list', outputDir: process.env.MIGRATION_BROWSER_OUTPUT, use: { ...root.use, baseURL: 'http://127.0.0.1:5276', screenshot: 'off', trace: 'off' } })
