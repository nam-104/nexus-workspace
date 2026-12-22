import { defineConfig, type Project } from '@playwright/test'

const SETUP = /setup\.spec\.ts/
const SCREENS = /screens(-[\w-]+)?\.spec\.ts/

type Viewport = { width: number; height: number }

const flows = (name: string, dependencies: string[], viewport: Viewport): Project => ({
  name,
  testIgnore: [SETUP, SCREENS],
  dependencies,
  use: { browserName: 'chromium', viewport },
})

const screens = (name: string, dependencies: string[], viewport: Viewport): Project => ({
  name,
  testMatch: SCREENS,
  dependencies,
  use: { browserName: 'chromium', viewport },
})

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
  // Two groups, each a chain behind its own setup, so CI runs them as separate jobs (each with its own database and
  // mailbox) by naming their last project: Playwright brings the rest of the chain along.
  // - The flows run on desktop and phone: flows-desktop, flows-mobile.
  // - The screens (axe and pictures, screens*.spec.ts) are looked at in all four widths, as two chains: desktop then
  //   mobile, tablet then wide. Their projects keep the plain width names, which the screens read to run axe on desktop
  //   and phone only.
  // Every spec but setup.spec.ts is in exactly one group: SCREENS decides.
  projects: [
    { name: 'setup', testMatch: SETUP },
    flows('flows-desktop', ['setup'], { width: 1280, height: 800 }),
    flows('flows-mobile', ['flows-desktop'], { width: 375, height: 667 }),
    screens('desktop', ['setup'], { width: 1280, height: 800 }),
    screens('mobile', ['desktop'], { width: 375, height: 667 }),
    screens('tablet', ['setup'], { width: 768, height: 1024 }),
    screens('wide', ['tablet'], { width: 1920, height: 1080 }),
  ],
  // CI serves a build (vite preview, which proxies /api and /sanctum like the dev server): pages load from finished files
  // instead of being transformed on every visit. On a dev machine the dev server is reused if it is up.
  webServer: {
    command: process.env.CI
      ? 'npx vite build && npx vite preview --port 5173 --strictPort'
      : 'npm run dev -- --port 5173 --strictPort',
    url: 'http://localhost:5173',
    env: { VITE_PLAYGROUND: 'false', VITE_BACKEND_URL: process.env.VITE_BACKEND_URL ?? 'http://127.0.0.1:8000' },
    reuseExistingServer: !process.env.CI,
    timeout: 180_000,
  },
})
