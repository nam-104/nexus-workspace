import { expect, test } from '@playwright/test'
import { choosePassword, mailCountFor, nextPassword, resetLinkFor, seed, signIn, unique } from './support'

// Task P1-14, step 14.4: the invitation, forgot-password and reset-password flows against the real backend and the real
// mailbox. Each run uses its own account, so nothing depends on what an earlier run left behind.

const forgot = async (page: import('@playwright/test').Page, email: string) => {
  const since = Date.now()
  await page.goto('/forgot-password')
  await page.getByLabel('Email').fill(email)
  await page.getByRole('button', { name: 'Gửi liên kết' }).click()
  await expect(page.getByRole('heading', { level: 1, name: 'Kiểm tra email của bạn' })).toBeVisible()
  return since
}

test('an invited owner chooses a password from the invitation, signs in with it, and a reset link works once', async ({ page }) => {
  const id = unique()
  const email = `reset-${id}@e2e.test`
  const slug = `e2e-reset-${id}`
  const first = nextPassword(`one-${id}`)
  const second = nextPassword(`two-${id}`)

  // The invitation mail (sent when the workspace is created) carries the first link.
  const since = Date.now()
  seed(email, slug)
  const invitation = await resetLinkFor(email, since)
  await choosePassword(page, invitation, first)

  await signIn(page, email, first)
  await expect(page.getByText(`Chào mừng đến E2E ${slug}`)).toBeVisible()

  // Forgot the password: a new mail, a new password; the old one stops working at once.
  await page.context().clearCookies()
  const asked = await forgot(page, email)
  const link = await resetLinkFor(email, asked)
  await choosePassword(page, link, second)

  await signIn(page, email, first)
  await expect(page.getByRole('alert').first()).toHaveText('Email hoặc mật khẩu không chính xác.')
  await signIn(page, email, second)
  await expect(page.getByText(`Chào mừng đến E2E ${slug}`)).toBeVisible()

  // A link works once: the same link again is refused, and the screen offers a new one.
  await page.context().clearCookies()
  await page.goto(link)
  const fields = page.locator('input[autocomplete="new-password"]')
  await fields.first().fill(nextPassword(`three-${id}`))
  await fields.last().fill(nextPassword(`three-${id}`))
  await page.getByRole('button', { name: 'Đặt lại mật khẩu' }).click()
  await expect(page.getByRole('heading', { level: 1, name: 'Liên kết không dùng được' })).toBeVisible()
  await expect(page.getByRole('link', { name: 'Yêu cầu liên kết mới' })).toHaveAttribute('href', '/forgot-password')

  // And the password did not change.
  await signIn(page, email, second)
  await expect(page.getByText(`Chào mừng đến E2E ${slug}`)).toBeVisible()
})

test('an address with no account gets the same answer and no mail', async ({ page }) => {
  const email = `nobody-${unique()}@e2e.test`
  await forgot(page, email)
  await expect(page.getByRole('status')).toContainText('Nếu email này thuộc về một tài khoản')
  await page.waitForTimeout(1500)
  expect(await mailCountFor(email)).toBe(0)
})

test('a made-up token is refused by the server', async ({ page }) => {
  await page.goto('/reset-password?token=not-a-real-token&email=owner%40e2e.test')
  const fields = page.locator('input[autocomplete="new-password"]')
  await fields.first().fill(nextPassword('refused'))
  await fields.last().fill(nextPassword('refused'))
  await page.getByRole('button', { name: 'Đặt lại mật khẩu' }).click()
  await expect(page.getByRole('heading', { level: 1, name: 'Liên kết không dùng được' })).toBeVisible()
})

test('the server\'s own minimum is the one the form checks (12 characters)', async ({ page }) => {
  await page.goto('/reset-password?token=anything&email=owner%40e2e.test')
  const fields = page.locator('input[autocomplete="new-password"]')
  await fields.first().fill('shorter-11c')
  await fields.last().fill('shorter-11c')
  await page.getByRole('button', { name: 'Đặt lại mật khẩu' }).click()
  await expect(page.getByText('Mật khẩu cần tối thiểu 12 ký tự')).toBeVisible()
})
