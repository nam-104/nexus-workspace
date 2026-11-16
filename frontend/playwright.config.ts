import { defineConfig } from '@playwright/test'

// Browser tests of the component playground. Four viewports (ui-guidelines, mục 10); the spec decides which of them
// take screenshots in which colour mode.
export const VIEWPORTS = {
  mobile: { width: 375, height: 667 },
  tablet: { width: 768, height: 1024 },
  desktop: { width: 1280, height: 800 },
  wide: { width: 1920, height: 1080 },
} as const

export default defineConfig({
  testDir: 'tests/e2e',
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  retries: 0,
  reporter: process.env.CI ? 'line' : 'list',
  outputDir: 'test-results',
  use: {
    baseURL: 'http://localhost:5173',
    locale: 'vi-VN',
  },
  projects: Object.entries(VIEWPORTS).map(([name, viewport]) => ({
    name,
    use: { browserName: 'chromium' as const, viewport },
  })),
  webServer: {
    command: 'npm run dev -- --port 5173 --strictPort',
    url: 'http://localhost:5173',
    env: { VITE_PLAYGROUND: 'true' },
    reuseExistingServer: !process.env.CI,
    timeout: 120_000,
  },
})
