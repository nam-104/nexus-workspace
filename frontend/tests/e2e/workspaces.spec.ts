import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'

type Scheme = 'light' | 'dark'

// Evidence of 14.3: the workspace choice, the 403 page and the empty home page. The API is answered by the test
// (the real backend comes in 14.4).
const SHOTS: Record<string, readonly Scheme[]> = {
  mobile: ['light', 'dark'],
  tablet: ['light'],
  desktop: ['light', 'dark'],
  wide: ['light'],
}
const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-14/screenshots/', import.meta.url))

const user = { id: 'u1', email: 'an@example.com', full_name: 'Nguyễn Văn An', avatar_url: null, status: 'ACTIVE' }
const space = (id: string, name: string, extra: Record<string, unknown> = {}) => ({
  id,
  name,
  slug: id,
  status: 'ACTIVE',
  membership_status: 'ACTIVE',
  is_owner: false,
  ...extra,
})

const MANY = [
  space('cong-ty-an', 'Công ty An Phát', { is_owner: true }),
  space('studio-binh', 'Studio Bình Minh'),
  space('nhom-cu', 'Nhóm dự án cũ', { status: 'SUSPENDED' }),
  space('doi-moi', 'Đội kinh doanh', { membership_status: 'INVITED' }),
]

type Workspaces = { status: number; json: unknown } | 'slow'

async function open(page: Page, scheme: Scheme, path: string, workspaces: Workspaces, heading: string): Promise<void> {
  await page.route('**/api/v1/me', (route) => route.fulfill({ json: { data: user } }))
  await page.route('**/api/v1/me/permissions', (route) => route.fulfill({ json: { data: { permissions: {}, is_owner: false } } }))
  await page.route('**/api/v1/workspaces', async (route) => {
    if (workspaces === 'slow') await new Promise(() => {})
    else await route.fulfill(workspaces)
  })
  await page.route('**/api/v1/auth/logout', (route) => route.fulfill({ status: 204 }))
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

const ok = (data: unknown[]) => ({ status: 200, json: { data } })
const width = (info: { project: { use: { viewport?: { width: number } | null } } }) => info.project.use.viewport?.width
const TITLE = 'Chọn không gian làm việc'

for (const scheme of ['light', 'dark'] as const) {
  test.describe(`workspaces screenshots, ${scheme}`, () => {
    test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || !SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set'))

    test('several, some closed', async ({ page }, info) => {
      await open(page, scheme, '/workspaces', ok(MANY), TITLE)
      await expect(page.getByRole('list', { name: 'Danh sách không gian làm việc' }).getByRole('listitem')).toHaveCount(4)
      await shoot(page, 'workspaces', `several-${scheme}`, width(info))
    })

    test('loading', async ({ page }, info) => {
      await open(page, scheme, '/workspaces', 'slow', TITLE)
      await expect(page.locator('[aria-busy="true"]')).toBeVisible()
      await shoot(page, 'workspaces', `loading-${scheme}`, width(info))
    })

    test('none', async ({ page }, info) => {
      await open(page, scheme, '/workspaces', ok([]), TITLE)
      await expect(page.getByText('Bạn chưa thuộc không gian làm việc nào')).toBeVisible()
      await shoot(page, 'workspaces', `none-${scheme}`, width(info))
    })

    test('all closed', async ({ page }, info) => {
      await open(page, scheme, '/workspaces', ok([MANY[2], MANY[3]]), TITLE)
      await expect(page.getByText('chưa có không gian nào bạn vào được')).toBeVisible()
      await shoot(page, 'workspaces', `all-closed-${scheme}`, width(info))
    })

    test('removed from the workspace', async ({ page }, info) => {
      await open(page, scheme, '/workspaces?reason=removed&redirect=%2F', ok(MANY.slice(0, 2)), TITLE)
      await expect(page.getByText('không còn là thành viên')).toBeVisible()
      await shoot(page, 'workspaces', `removed-${scheme}`, width(info))
    })

    test('list cannot be read', async ({ page }, info) => {
      await open(page, scheme, '/workspaces', { status: 500, json: { error: { code: 'server_error', message: 'm' } } }, TITLE)
      await expect(page.getByText('Không tải được danh sách')).toBeVisible()
      await shoot(page, 'workspaces', `error-${scheme}`, width(info))
    })

    test('forbidden page', async ({ page }, info) => {
      await open(page, scheme, '/403', ok(MANY.slice(0, 2)), 'Bạn không có quyền xem trang này')
      await shoot(page, 'forbidden', `default-${scheme}`, width(info))
    })

    test('home, empty', async ({ page }, info) => {
      await open(page, scheme, '/', ok([MANY[0]]), 'Tổng quan')
      await expect(page.getByText('Chào mừng đến Công ty An Phát')).toBeVisible()
      await shoot(page, 'home', `empty-${scheme}`, width(info))
    })
  })
}

test.describe('workspace flow', () => {
  test.beforeEach(({ browserName }, info) => test.skip(info.project.name !== 'desktop', `one viewport is enough for the flow (${browserName})`))

  test('choosing a workspace opens its home page, the topbar switches to another one', async ({ page }) => {
    await open(page, 'light', '/workspaces', ok(MANY.slice(0, 2)), TITLE)
    await page.getByRole('button', { name: /Studio Bình Minh/ }).click()
    await expect(page).toHaveURL(/\/$/)
    await expect(page.getByText('Chào mừng đến Studio Bình Minh')).toBeVisible()
    expect(await page.evaluate(() => sessionStorage.getItem('nexus.tenant'))).toBe('studio-binh')
    expect(await page.evaluate(() => localStorage.getItem('nexus.tenant'))).toBeNull()

    await page.getByRole('button', { name: /Không gian làm việc: Studio Bình Minh/ }).click()
    await page.getByRole('menuitem', { name: 'Công ty An Phát' }).click()
    await expect(page.getByText('Chào mừng đến Công ty An Phát')).toBeVisible()
    expect(await page.evaluate(() => sessionStorage.getItem('nexus.tenant'))).toBe('cong-ty-an')
  })

  test('F5 keeps the workspace of the tab', async ({ page }) => {
    await open(page, 'light', '/workspaces', ok(MANY.slice(0, 2)), TITLE)
    await page.getByRole('button', { name: /Studio Bình Minh/ }).click()
    await expect(page.getByText('Chào mừng đến Studio Bình Minh')).toBeVisible()
    await page.reload()
    await expect(page.getByText('Chào mừng đến Studio Bình Minh')).toBeVisible()
  })

  test('two tabs of one browser keep two workspaces', async ({ page, context }) => {
    await open(page, 'light', '/workspaces', ok(MANY.slice(0, 2)), TITLE)
    await page.getByRole('button', { name: /Studio Bình Minh/ }).click()
    await expect(page.getByText('Chào mừng đến Studio Bình Minh')).toBeVisible()

    const other = await context.newPage()
    await open(other, 'light', '/workspaces', ok(MANY.slice(0, 2)), TITLE)
    await other.getByRole('button', { name: /Công ty An Phát/ }).click()
    await expect(other.getByText('Chào mừng đến Công ty An Phát')).toBeVisible()

    await page.reload()
    await expect(page.getByText('Chào mừng đến Studio Bình Minh')).toBeVisible()
  })

  test('signing out from the workspace choice goes to the sign-in page', async ({ page }) => {
    await open(page, 'light', '/workspaces', ok([]), TITLE)
    await page.getByRole('button', { name: 'Đăng xuất' }).click()
    await expect(page).toHaveURL(/\/login$/)
  })
})

test.describe('accessibility (axe), screens of 14.3', () => {
  const CASES = [
    { name: 'workspaces, several', path: '/workspaces', data: MANY, heading: TITLE },
    { name: 'workspaces, none', path: '/workspaces', data: [], heading: TITLE },
    { name: 'workspaces, removed', path: '/workspaces?reason=removed', data: MANY.slice(0, 2), heading: TITLE },
    { name: '403', path: '/403', data: MANY.slice(0, 2), heading: 'Bạn không có quyền xem trang này' },
    { name: 'home, empty', path: '/', data: [MANY[0]], heading: 'Tổng quan' },
  ]
  for (const { name, path, data, heading } of CASES) {
    for (const scheme of ['light', 'dark'] as const) {
      test(`${name}, ${scheme}: no serious or critical violation`, async ({ page, browserName }, info) => {
        test.skip(browserName !== 'chromium' || (info.project.name !== 'desktop' && info.project.name !== 'mobile'), 'axe runs once, in Chromium, on two viewports')
        await open(page, scheme, path, ok(data), heading)
        const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
        const blocking = violations
          .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
          .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
        expect(blocking).toEqual([])
      })
    }
  }
})
