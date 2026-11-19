import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { expect, test, type Page } from '@playwright/test'

type Scheme = 'light' | 'dark'

// Evidence of 14.1: the sign-in screen in each state. The API is answered by the test (the real backend comes in 14.4).
const SHOTS: Record<string, readonly Scheme[]> = {
  mobile: ['light', 'dark'],
  tablet: ['light'],
  desktop: ['light', 'dark'],
  wide: ['light'],
}
const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-14/screenshots/login/', import.meta.url))

const reject = (status: number, code: string, fields?: Record<string, string[]>, headers: Record<string, string> = {}) => ({
  status,
  headers,
  json: { error: { code, message: 'm', ...(fields ? { details: { fields } } : {}) } },
})

async function openLogin(page: Page, scheme: Scheme, loginAnswer?: ReturnType<typeof reject> | 'slow'): Promise<void> {
  await page.route('**/sanctum/csrf-cookie', (route) => route.fulfill({ status: 204 }))
  await page.route('**/api/v1/me', (route) => route.fulfill(reject(401, 'unauthenticated')))
  await page.route('**/api/v1/auth/login', async (route) => {
    if (loginAnswer === 'slow') await new Promise(() => {})
    else if (loginAnswer !== undefined) await route.fulfill(loginAnswer)
    else await route.abort()
  })
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await page.goto('/login')
  await expect(page.getByRole('heading', { level: 1, name: 'Đăng nhập' })).toBeVisible()
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
}

async function shoot(page: Page, name: string, width: number | undefined): Promise<void> {
  await page.evaluate(() => document.fonts.ready)
  mkdirSync(SHOT_DIR, { recursive: true })
  await page.screenshot({ path: `${SHOT_DIR}${name}-${width}.png`, fullPage: true })
}

const fillIn = async (page: Page, email = 'an@example.com', password = 'mat-khau-sai') => {
  await page.getByLabel('Email').fill(email)
  await page.locator('input[autocomplete="current-password"]').fill(password)
}

for (const scheme of ['light', 'dark'] as const) {
  test.describe(`screenshots, ${scheme}`, () => {
    test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || !SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set'))
    const suffix = (info: { project: { use: { viewport?: { width: number } | null } } }) => info.project.use.viewport?.width

    test('default', async ({ page }, info) => {
      await openLogin(page, scheme)
      await shoot(page, `default-${scheme}`, suffix(info))
    })

    test('validation', async ({ page }, info) => {
      await openLogin(page, scheme)
      await page.getByRole('button', { name: 'Đăng nhập' }).click()
      await expect(page.getByText('Vui lòng nhập email')).toBeVisible()
      await shoot(page, `validation-${scheme}`, suffix(info))
    })

    test('password shown', async ({ page }, info) => {
      await openLogin(page, scheme)
      await fillIn(page)
      await page.getByRole('button', { name: 'Hiện mật khẩu' }).click()
      await expect(page.locator('input[autocomplete="current-password"]')).toHaveAttribute('type', 'text')
      await shoot(page, `password-shown-${scheme}`, suffix(info))
    })

    test('wrong password', async ({ page }, info) => {
      await openLogin(page, scheme, reject(422, 'invalid_credentials'))
      await fillIn(page)
      await page.getByRole('button', { name: 'Đăng nhập' }).click()
      await expect(page.getByRole('alert')).toContainText('Email hoặc mật khẩu không chính xác')
      await shoot(page, `wrong-password-${scheme}`, suffix(info))
    })

    test('sending', async ({ page }, info) => {
      await openLogin(page, scheme, 'slow')
      await fillIn(page)
      await page.getByRole('button', { name: 'Đăng nhập' }).click()
      await expect(page.getByRole('button', { name: 'Đăng nhập' })).toHaveAttribute('aria-busy', 'true')
      await shoot(page, `sending-${scheme}`, suffix(info))
    })

    test('locked, 429', async ({ page }, info) => {
      await openLogin(page, scheme, reject(429, 'too_many_requests', undefined, { 'Retry-After': '120' }))
      await fillIn(page)
      await page.getByRole('button', { name: 'Đăng nhập' }).click()
      await expect(page.getByRole('status')).toContainText('giây')
      await shoot(page, `locked-${scheme}`, suffix(info))
    })
  })
}
