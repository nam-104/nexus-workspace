import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'

type Scheme = 'light' | 'dark'

// Evidence of 15.5: the read-only workspace settings, the error page (500) and the offline strip. The API is answered by
// the test (the real backend comes in 15.6).
const SHOTS: Record<string, readonly Scheme[]> = {
  mobile: ['light', 'dark'],
  tablet: ['light'],
  desktop: ['light', 'dark'],
  wide: ['light'],
}
const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-15/screenshots/settings-errors/', import.meta.url))

const user = { id: 'u1', email: 'an@example.com', full_name: 'Nguyễn Văn An', avatar_url: null, status: 'ACTIVE' }
const workspace = { id: '0198a1c2-0000-7000-8000-00000000000a', name: 'Công ty An Phát', slug: 'an-phat', status: 'ACTIVE', membership_status: 'ACTIVE', is_owner: true }

const permissionsOf = (codes: string[]) => Object.fromEntries(codes.map((code) => [code, 'TENANT']))

interface Setup {
  permissions?: string[]
}

async function open(page: Page, scheme: Scheme, path: string, setup: Setup = {}): Promise<void> {
  const permissions = setup.permissions ?? ['workspace.view', 'member.view']
  await page.route('**/api/v1/**', async (route) => {
    const apiPath = new URL(route.request().url()).pathname.replace('/api/v1', '')
    const json = (body: unknown, status = 200) => route.fulfill({ status, json: body })
    if (apiPath === '/me') return json({ data: user })
    if (apiPath === '/workspaces') return json({ data: [workspace] })
    if (apiPath === '/me/permissions') return json({ data: { permissions: permissionsOf(permissions), is_owner: false } })
    if (apiPath === '/members') return json({ data: [], meta: { current_page: 1, per_page: 20, total: 0 } })
    return json({ error: { code: 'not_found', message: 'm' } }, 404)
  })
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await page.goto(path)
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
}

async function shoot(page: Page, name: string, width: number | undefined): Promise<void> {
  await page.evaluate(() => document.fonts.ready)
  mkdirSync(SHOT_DIR, { recursive: true })
  await page.screenshot({ path: `${SHOT_DIR}${name}-${width}.png`, fullPage: true })
}

const width = (info: { project: { use: { viewport?: { width: number } | null } } }) => info.project.use.viewport?.width
const heading = (page: Page, name: string) => expect(page.getByRole('heading', { level: 1, name })).toBeVisible()

async function blocking(page: Page): Promise<string[]> {
  const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  return violations
    .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
    .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
}

for (const scheme of ['light', 'dark'] as const) {
  test.describe(`workspace settings and error states, ${scheme}`, () => {
    test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || !SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set'))

    test('settings page', async ({ page }, info) => {
      await open(page, scheme, '/settings')
      await heading(page, 'Cài đặt không gian làm việc')
      const profile = page.getByRole('region', { name: 'Thông tin không gian làm việc' })
      await expect(profile).toContainText('Công ty An Phát')
      await expect(profile).toContainText('an-phat')
      await expect(profile).toContainText('Chủ sở hữu')
      await expect(profile).toContainText('Đang hoạt động')
      await expect(profile.locator('input, textarea, select, button')).toHaveCount(0)
      expect(await blocking(page)).toEqual([])
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      await shoot(page, `settings-${scheme}`, width(info))
    })

    test('error page', async ({ page }, info) => {
      await open(page, scheme, '/500')
      await heading(page, 'Đã có sự cố')
      await expect(page.getByRole('button', { name: 'Tải lại trang' })).toBeVisible()
      await expect(page.getByRole('link', { name: 'Về trang chủ' })).toHaveAttribute('href', '/')
      expect(await blocking(page)).toEqual([])
      await shoot(page, `error-500-${scheme}`, width(info))
    })

    test('offline strip', async ({ page, context }, info) => {
      await open(page, scheme, '/settings')
      await heading(page, 'Cài đặt không gian làm việc')
      await context.setOffline(true)
      const strip = page.getByRole('status').filter({ hasText: 'ngoại tuyến' })
      await expect(strip).toBeVisible()
      expect(await blocking(page)).toEqual([])
      await shoot(page, `offline-${scheme}`, width(info))

      await context.setOffline(false)
      await expect(strip).toBeHidden()
      await expect(page.getByText('Đã kết nối lại.')).toBeVisible()
    })
  })
}

test.describe('behaviour', () => {
  test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || (info.project.name !== 'desktop' && info.project.name !== 'mobile'), 'desktop and phone only'))

  test('the menu entry follows workspace.view, and the page is closed without it', async ({ page }, info) => {
    const phone = info.project.name === 'mobile'
    await open(page, 'light', '/', { permissions: ['workspace.view'] })
    if (phone) await page.getByRole('button', { name: 'Mở menu' }).click()
    await expect(page.getByRole('link', { name: 'Cài đặt' }).first()).toBeVisible()
  })

  test('without workspace.view there is no entry and the address leads to the 403 page', async ({ page }, info) => {
    await open(page, 'light', '/', { permissions: ['member.view'] })
    await expect(page.getByText('Chào mừng đến')).toBeVisible()
    if (info.project.name === 'mobile') await page.getByRole('button', { name: 'Mở menu' }).click()
    await expect(page.getByRole('link', { name: 'Cài đặt' })).toHaveCount(0)
    await page.goto('/settings')
    await heading(page, 'Bạn không có quyền xem trang này')
  })

  test('a page that cannot be reached for lack of a network leaves the person where they are and says so', async ({ page, context }, info) => {
    await open(page, 'light', '/settings')
    await heading(page, 'Cài đặt không gian làm việc')
    await context.setOffline(true)
    if (info.project.name === 'mobile') await page.getByRole('button', { name: 'Mở menu' }).click()
    await page.getByRole('link', { name: 'Thành viên' }).first().click()
    await expect(page.getByText('Không kết nối được tới máy chủ')).toBeVisible()
    await expect(page.getByRole('heading', { level: 1, name: 'Đã có sự cố' })).toHaveCount(0)
    await expect(page).toHaveURL(/\/settings$/)
  })
})
