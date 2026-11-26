import { defineConfig } from '@playwright/test'

// Browser tests of the component playground. Four viewports (ui-guidelines, mục 10); the spec decides which of them
// take screenshots in which colour mode.
export const VIEWPORTS = {
  mobile: { width: 375, height: 667 },
  tablet: { width: 768, height: 1024 },
  desktop: { width: 1280, height: 800 },
  wide: { width: 1920, height: 1080 },
} as const

// Chromium by default. E2E_BROWSER=firefox or webkit runs the same specs in that engine (P1-16, step 16.5): the
// screenshot cases only run in Chromium (their gates check browserName), so another engine never overwrites a picture.
const BROWSER = (process.env.E2E_BROWSER ?? 'chromium') as 'chromium' | 'firefox' | 'webkit'

export default defineConfig({
  testDir: 'tests/e2e',
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  retries: 0,
  reporter: process.env.CI ? 'line' : 'list',
  outputDir: BROWSER === 'chromium' ? 'test-results' : `test-results-${BROWSER}`,
  use: {
    baseURL: 'http://localhost:5173',
    locale: 'vi-VN',
  },
  projects: Object.entries(VIEWPORTS).map(([name, viewport]) => ({
    name,
    use: { browserName: BROWSER, viewport },
  })),
  webServer: {
    command: 'npm run dev -- --port 5173 --strictPort',
    url: 'http://localhost:5173',
    env: { VITE_PLAYGROUND: 'true' },
    reuseExistingServer: !process.env.CI,
    timeout: 120_000,
  },
})
