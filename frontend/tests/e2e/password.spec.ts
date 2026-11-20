import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { expect, test, type Page } from '@playwright/test'

type Scheme = 'light' | 'dark'

// Evidence of 14.2: forgot-password and reset-password in each state. The API is answered by the test (the real
// backend comes in 14.4).
const SHOTS: Record<string, readonly Scheme[]> = {
  mobile: ['light', 'dark'],
  tablet: ['light'],
  desktop: ['light', 'dark'],
  wide: ['light'],
}
const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-14/screenshots/', import.meta.url))
const LINK = '/reset-password?token=abc123&email=an%40example.com'
const LONG = 'mot-mat-khau-dai-hon-12'

type Reply = { status: number; headers?: Record<string, string>; json?: unknown }
type Answer = Reply | 'slow'

const reject = (status: number, code: string, headers: Record<string, string> = {}): Reply => ({ status, headers, json: { error: { code, message: 'm' } } })

async function open(page: Page, scheme: Scheme, path: string, heading: string, endpoint: string, answer?: Answer): Promise<void> {
  await page.route('**/sanctum/csrf-cookie', (route) => route.fulfill({ status: 204 }))
  await page.route('**/api/v1/me', (route) => route.fulfill(reject(401, 'unauthenticated')))
  await page.route(`**/api/v1/auth/${endpoint}`, async (route) => {
    if (answer === 'slow') await new Promise(() => {})
    else if (answer !== undefined) await route.fulfill(answer)
    else await route.abort()
  })
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await page.goto(path)
  await expect(page.getByRole('heading', { level: 1, name: heading })).toBeVisible()
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
}

async function shoot(page: Page, folder: string, name: string, width: number | undefined): Promise<void> {
  await page.evaluate(() => document.fonts.ready)
  mkdirSync(`${SHOT_DIR}${folder}/`, { recursive: true })
  await page.screenshot({ path: `${SHOT_DIR}${folder}/${name}-${width}.png`, fullPage: true })
}

const passwords = (page: Page) => page.locator('input[autocomplete="new-password"]')
const width = (info: { project: { use: { viewport?: { width: number } | null } } }) => info.project.use.viewport?.width

for (const scheme of ['light', 'dark'] as const) {
  test.describe(`forgot-password screenshots, ${scheme}`, () => {
    test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || !SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set'))
    const forgot = (page: Page, answer?: Answer) => open(page, scheme, '/forgot-password', 'Quên mật khẩu', 'forgot-password', answer)

    test('default', async ({ page }, info) => {
      await forgot(page)
      await shoot(page, 'forgot-password', `default-${scheme}`, width(info))
    })

    test('validation', async ({ page }, info) => {
      await forgot(page)
      await page.getByRole('button', { name: 'Gửi liên kết' }).click()
      await expect(page.getByText('Vui lòng nhập email')).toBeVisible()
      await shoot(page, 'forgot-password', `validation-${scheme}`, width(info))
    })

    test('sent', async ({ page }, info) => {
      await forgot(page, { status: 202, json: { message: 'sent' } })
      await page.getByLabel('Email').fill('an@example.com')
      await page.getByRole('button', { name: 'Gửi liên kết' }).click()
      await expect(page.getByRole('heading', { level: 1, name: 'Kiểm tra email của bạn' })).toBeVisible()
      await shoot(page, 'forgot-password', `sent-${scheme}`, width(info))
    })

    test('locked, 429', async ({ page }, info) => {
      await forgot(page, reject(429, 'too_many_requests', { 'Retry-After': '120' }))
      await page.getByLabel('Email').fill('an@example.com')
      await page.getByRole('button', { name: 'Gửi liên kết' }).click()
      await expect(page.getByRole('status')).toContainText('giây')
      await expect(page.getByRole('region', { name: 'Thông báo' })).toBeEmpty()
      await shoot(page, 'forgot-password', `locked-${scheme}`, width(info))
    })
  })

  test.describe(`reset-password screenshots, ${scheme}`, () => {
    test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || !SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set'))
    const reset = (page: Page, answer?: Answer, path = LINK, heading = 'Đặt lại mật khẩu') => open(page, scheme, path, heading, 'reset-password', answer)

    test('default', async ({ page }, info) => {
      await reset(page)
      await shoot(page, 'reset-password', `default-${scheme}`, width(info))
    })

    test('validation', async ({ page }, info) => {
      await reset(page)
      await passwords(page).first().fill('ngan')
      await passwords(page).last().fill('khac')
      await page.getByRole('button', { name: 'Đặt lại mật khẩu' }).click()
      await expect(page.getByText('tối thiểu 12 ký tự', { exact: false }).first()).toBeVisible()
      await shoot(page, 'reset-password', `validation-${scheme}`, width(info))
    })

    test('password shown', async ({ page }, info) => {
      await reset(page)
      await passwords(page).first().fill(LONG)
      await passwords(page).last().fill(LONG)
      await page.getByRole('button', { name: 'Hiện mật khẩu' }).click()
      await expect(passwords(page).first()).toHaveAttribute('type', 'text')
      await shoot(page, 'reset-password', `password-shown-${scheme}`, width(info))
    })

    test('sending', async ({ page }, info) => {
      await reset(page, 'slow')
      await passwords(page).first().fill(LONG)
      await passwords(page).last().fill(LONG)
      await page.getByRole('button', { name: 'Đặt lại mật khẩu' }).click()
      await expect(page.getByRole('button', { name: 'Đặt lại mật khẩu' })).toHaveAttribute('aria-busy', 'true')
      await shoot(page, 'reset-password', `sending-${scheme}`, width(info))
    })

    test('link missing', async ({ page }, info) => {
      await reset(page, undefined, '/reset-password', 'Liên kết không dùng được')
      await shoot(page, 'reset-password', `link-missing-${scheme}`, width(info))
    })

    test('token refused', async ({ page }, info) => {
      await reset(page, reject(422, 'invalid_reset_token'))
      await passwords(page).first().fill(LONG)
      await passwords(page).last().fill(LONG)
      await page.getByRole('button', { name: 'Đặt lại mật khẩu' }).click()
      await expect(page.getByRole('heading', { level: 1, name: 'Liên kết không dùng được' })).toBeVisible()
      await shoot(page, 'reset-password', `token-refused-${scheme}`, width(info))
    })

    test('done, back at sign-in', async ({ page }, info) => {
      await reset(page, { status: 204 })
      await passwords(page).first().fill(LONG)
      await passwords(page).last().fill(LONG)
      await page.getByRole('button', { name: 'Đặt lại mật khẩu' }).click()
      await expect(page).toHaveURL(/\/login$/)
      await expect(page.getByText('Đã đặt lại mật khẩu')).toBeVisible()
      await shoot(page, 'reset-password', `done-${scheme}`, width(info))
    })
  })
}
