import { defineConfig } from '@playwright/test'

// Browser tests against the real backend (P1-14, step 14.4): Postgres, Redis, the Laravel server and Mailpit are all
// running; nothing is answered by the tests. The backend and its services must be up before this is started
// (docs/evidence/P1-14/index.md, "Chạy lại"); the frontend dev server is started here and proxies /api to it.
//
// One worker, in order: the tests share one database, one mailbox and the login rate limits.
export default defineConfig({
  testDir: 'tests/e2e-real',
  fullyParallel: false,
  workers: 1,
  forbidOnly: !!process.env.CI,
  retries: 0,
  reporter: process.env.CI ? 'line' : 'list',
  outputDir: 'test-results-real',
  timeout: 60_000,
  use: {
    baseURL: 'http://localhost:5173',
    locale: 'vi-VN',
  },
  projects: [
    { name: 'setup', testMatch: /setup\.spec\.ts/ },
    {
      name: 'desktop',
      testIgnore: /setup\.spec\.ts/,
      dependencies: ['setup'],
      use: { browserName: 'chromium', viewport: { width: 1280, height: 800 } },
    },
    {
      name: 'mobile',
      testIgnore: /setup\.spec\.ts/,
      dependencies: ['desktop'],
      use: { browserName: 'chromium', viewport: { width: 375, height: 667 } },
    },
    // The screens (axe and pictures) are looked at in all four widths; the flows run on desktop and phone only.
    {
      name: 'tablet',
      testMatch: /screens(-p1-15|-p2-10|-p2-11)?\.spec\.ts/,
      dependencies: ['mobile'],
      use: { browserName: 'chromium', viewport: { width: 768, height: 1024 } },
    },
    {
      name: 'wide',
      testMatch: /screens(-p1-15|-p2-10|-p2-11)?\.spec\.ts/,
      dependencies: ['tablet'],
      use: { browserName: 'chromium', viewport: { width: 1920, height: 1080 } },
    },
  ],
  webServer: {
    command: 'npm run dev -- --port 5173 --strictPort',
    url: 'http://localhost:5173',
    env: { VITE_PLAYGROUND: 'false', VITE_BACKEND_URL: process.env.VITE_BACKEND_URL ?? 'http://127.0.0.1:8000' },
    reuseExistingServer: !process.env.CI,
    timeout: 120_000,
  },
})
