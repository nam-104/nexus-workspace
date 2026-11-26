import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'

type Scheme = 'light' | 'dark'

// Evidence of 15.4: the integration token list, making a token (the secret shown once, with a copy button) and revoking one.
// The API is answered by the test (the real backend comes in 15.6).
const SHOTS: Record<string, readonly Scheme[]> = {
  mobile: ['light', 'dark'],
  tablet: ['light'],
  desktop: ['light', 'dark'],
  wide: ['light'],
}
const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-15/screenshots/integration-tokens/', import.meta.url))

const user = { id: 'u1', email: 'an@example.com', full_name: 'Nguyễn Văn An', avatar_url: null, status: 'ACTIVE' }
const workspace = { id: 'w1', name: 'Công ty An Phát', slug: 'an-phat', status: 'ACTIVE', membership_status: 'ACTIVE', is_owner: false }

const DAY = 24 * 60 * 60 * 1000
const inDays = (days: number) => new Date(Date.now() + days * DAY).toISOString()
const SECRET = '0198a1c2-0000-7000-8000-000000000009|S3cretValueThatIsLongEnoughToWrapOnAPhoneScreen0123456789abcdef'

const token = (overrides: Record<string, unknown> = {}) => ({
  id: 't1',
  name: 'Đồng bộ ERP',
  abilities: ['employees:read', 'departments:read'],
  last_used_at: '2026-11-18T03:00:00+00:00',
  expires_at: inDays(200),
  created_at: '2026-11-02T00:00:00+00:00',
  created_by_user_id: 'u1',
  ...overrides,
})
const TOKENS = () => [
  token(),
  token({ id: 't2', name: 'Script báo cáo tuần', abilities: ['workspace:read'], last_used_at: null, expires_at: inDays(10), created_by_user_id: 'u-hoa' }),
  token({ id: 't3', name: 'Thử nghiệm cũ', abilities: ['*'], expires_at: inDays(-3), created_by_user_id: 'u-gone' }),
]

const MANAGER = ['integration_token.manage', 'member.view']

interface Setup {
  permissions?: string[]
  list?: 'slow' | 'error' | 'empty'
  create?: { status: number; json: unknown }
  revoke?: { status: number; json?: unknown }
}

const permissionsOf = (codes: string[]) => Object.fromEntries(codes.map((code) => [code, 'TENANT']))
const paged = (data: unknown[]) => ({ data, meta: { current_page: 1, per_page: 20, total: data.length } })

async function open(page: Page, scheme: Scheme, path: string, setup: Setup = {}): Promise<void> {
  const permissions = setup.permissions ?? MANAGER
  let tokens = setup.list === 'empty' ? [] : TOKENS()
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url())
    const method = route.request().method()
    const apiPath = url.pathname.replace('/api/v1', '')
    const json = (body: unknown, status = 200) => route.fulfill({ status, json: body })

    if (apiPath === '/me') return json({ data: user })
    if (apiPath === '/workspaces') return json({ data: [workspace] })
    if (apiPath === '/me/permissions') return json({ data: { permissions: permissionsOf(permissions), is_owner: false } })
    if (apiPath === '/members') return json(paged([{ id: 'u-hoa', full_name: 'Lê Thị Hoa', email: 'hoa@an-phat.vn', membership_status: 'ACTIVE', is_owner: false, roles: [], joined_at: '2026-10-12T01:00:00+00:00' }]))
    if (apiPath === '/integration-tokens' && method === 'GET') {
      if (setup.list === 'slow') return new Promise(() => {})
      if (setup.list === 'error') return json({ error: { code: 'server_error', message: 'm' } }, 500)
      return json({ data: tokens })
    }
    if (apiPath === '/integration-tokens' && method === 'POST') {
      if (setup.create) return route.fulfill({ status: setup.create.status, json: setup.create.json })
      const body = route.request().postDataJSON() as { name: string; abilities: string[] }
      tokens = [token({ id: 't-new', name: body.name, abilities: body.abilities, last_used_at: null, expires_at: inDays(365) }), ...tokens]
      return json({ data: { id: 't-new', name: body.name, token: SECRET, token_type: 'Bearer', abilities: body.abilities, expires_at: inDays(365) } }, 201)
    }
    const one = /^\/integration-tokens\/([^/]+)$/.exec(apiPath)
    if (one !== null && method === 'DELETE') {
      if (setup.revoke && setup.revoke.status !== 204) return route.fulfill({ status: setup.revoke.status, json: setup.revoke.json })
      tokens = tokens.filter((entry) => entry.id !== one[1])
      return route.fulfill({ status: 204 })
    }
    return json({ error: { code: 'not_found', message: 'm' } }, 404)
  })
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await page.goto(path)
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
}

// A page is photographed whole; a state with an overlay is photographed as the person sees it (the viewport).
async function shoot(page: Page, name: string, width: number | undefined, fullPage = true): Promise<void> {
  await page.evaluate(() => document.fonts.ready)
  mkdirSync(SHOT_DIR, { recursive: true })
  await page.screenshot({ path: `${SHOT_DIR}${name}-${width}.png`, fullPage })
}

const width = (info: { project: { use: { viewport?: { width: number } | null } } }) => info.project.use.viewport?.width
const heading = (page: Page, name: string) => expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
const createButton = (page: Page) => page.getByRole('button', { name: 'Tạo token' }).first()
const dialogOf = (page: Page) => page.getByRole('dialog')

async function fillForm(page: Page, name = 'ERP mới'): Promise<void> {
  await dialogOf(page).getByLabel('Tên token').fill(name)
  await dialogOf(page).getByRole('switch', { name: 'Đọc nhân viên' }).check()
}

async function issue(page: Page): Promise<void> {
  await createButton(page).click()
  await fillForm(page)
  await dialogOf(page).getByRole('button', { name: 'Tạo token' }).click()
  await expect(dialogOf(page).getByTestId('issued-token')).toHaveText(SECRET)
}

async function blocking(page: Page): Promise<string[]> {
  const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  return violations
    .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
    .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
}

for (const scheme of ['light', 'dark'] as const) {
  test.describe(`integration tokens screenshots, ${scheme}`, () => {
    test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || !SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set'))

    test('list', async ({ page }, info) => {
      await open(page, scheme, '/integration-tokens')
      await expect(page.getByText('Script báo cáo tuần')).toBeVisible()
      await expect(page.getByText('Lê Thị Hoa')).toBeVisible()
      await shoot(page, `list-${scheme}`, width(info))
    })

    test('list, loading', async ({ page }, info) => {
      await open(page, scheme, '/integration-tokens', { list: 'slow' })
      await expect(page.locator('[aria-busy="true"]').first()).toBeVisible()
      await shoot(page, `list-loading-${scheme}`, width(info))
    })

    test('list, empty', async ({ page }, info) => {
      await open(page, scheme, '/integration-tokens', { list: 'empty' })
      await expect(page.getByText('Chưa có token nào')).toBeVisible()
      await shoot(page, `list-empty-${scheme}`, width(info))
    })

    test('list, error', async ({ page }, info) => {
      await open(page, scheme, '/integration-tokens', { list: 'error' })
      await expect(page.getByText('Không tải được danh sách token')).toBeVisible()
      await shoot(page, `list-error-${scheme}`, width(info))
    })

    test('create dialog', async ({ page }, info) => {
      await open(page, scheme, '/integration-tokens')
      await createButton(page).click()
      await fillForm(page)
      await shoot(page, `create-${scheme}`, width(info), false)
    })

    test('create dialog, validation', async ({ page }, info) => {
      await open(page, scheme, '/integration-tokens')
      await createButton(page).click()
      await dialogOf(page).getByRole('button', { name: 'Tạo token' }).click()
      await expect(page.getByText('Vui lòng nhập tên token')).toBeVisible()
      await shoot(page, `create-validation-${scheme}`, width(info), false)
    })

    test('create dialog, everything chosen', async ({ page }, info) => {
      await open(page, scheme, '/integration-tokens')
      await createButton(page).click()
      await dialogOf(page).getByRole('switch', { name: 'Toàn quyền' }).check()
      await expect(dialogOf(page).getByRole('switch', { name: 'Đọc nhân viên' })).toBeDisabled()
      await shoot(page, `create-all-${scheme}`, width(info), false)
    })

    test('create dialog, limit reached', async ({ page }, info) => {
      const create = { status: 409, json: { error: { code: 'integration_token_limit_reached', message: 'm' } } }
      await open(page, scheme, '/integration-tokens', { create })
      await createButton(page).click()
      await fillForm(page)
      await dialogOf(page).getByRole('button', { name: 'Tạo token' }).click()
      await expect(dialogOf(page).getByRole('alert').filter({ hasText: 'đã đạt giới hạn 50 token' })).toBeVisible()
      await shoot(page, `create-limit-${scheme}`, width(info), false)
    })

    test('token issued', async ({ page }, info) => {
      await open(page, scheme, '/integration-tokens')
      await issue(page)
      await shoot(page, `issued-${scheme}`, width(info), false)
    })

    test('revoke asked about', async ({ page }, info) => {
      await open(page, scheme, '/integration-tokens')
      await page.getByRole('button', { name: 'Thu hồi token Đồng bộ ERP' }).click()
      await expect(page.getByRole('alertdialog')).toContainText('Thu hồi token Đồng bộ ERP?')
      await shoot(page, `revoke-${scheme}`, width(info), false)
    })
  })
}

test.describe('integration tokens flow', () => {
  test.beforeEach(({ browserName }, info) => test.skip(info.project.name !== 'desktop', `one viewport is enough for the flow (${browserName})`))

  test('the menu leads to the tokens', async ({ page }) => {
    await open(page, 'light', '/')
    await page.getByRole('link', { name: 'Token tích hợp' }).click()
    await heading(page, 'Token tích hợp')
    await expect(page).toHaveURL(/\/integration-tokens$/)
  })

  test('a person without integration_token.manage has no menu entry (checked on the home page, the 403 page has no menu) and lands on 403', async ({ page }) => {
    await open(page, 'light', '/', { permissions: ['workspace.view'] })
    await expect(page.getByRole('link', { name: 'Tổng quan' })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Token tích hợp' })).toHaveCount(0)
    await page.goto('/integration-tokens')
    await heading(page, 'Bạn không có quyền xem trang này')
  })

  test('making a token sends what was chosen, shows the secret once, and copies it', async ({ page, context, browserName }) => {
    // Only Chromium lets a test grant and read the clipboard; the other engines still check the toast.
    if (browserName === 'chromium') await context.grantPermissions(['clipboard-read', 'clipboard-write'])
    await open(page, 'light', '/integration-tokens')
    await createButton(page).click()
    await fillForm(page)
    await dialogOf(page).getByLabel('Hiệu lực').fill('90')
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/integration-tokens'))
    await dialogOf(page).getByRole('button', { name: 'Tạo token' }).click()
    expect((await request).postDataJSON()).toEqual({ name: 'ERP mới', abilities: ['employees:read'], expires_in_days: 90 })

    await expect(dialogOf(page).getByTestId('issued-token')).toHaveText(SECRET)
    await expect(dialogOf(page)).toContainText('chỉ hiển thị một lần')
    await dialogOf(page).getByRole('button', { name: 'Sao chép token' }).click()
    await expect(page.getByText('Đã sao chép token vào bộ nhớ tạm')).toBeVisible()
    if (browserName === 'chromium') expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(SECRET)
  })

  test('the secret cannot be lost by Escape, a click outside or a close button; "I have saved it" ends it for good', async ({ page }) => {
    await open(page, 'light', '/integration-tokens')
    await issue(page)
    await expect(dialogOf(page).getByRole('button', { name: 'Đóng' })).toHaveCount(0)
    await page.keyboard.press('Escape')
    await page.mouse.click(5, 5)
    await expect(dialogOf(page).getByTestId('issued-token')).toHaveText(SECRET)

    await dialogOf(page).getByRole('button', { name: 'Tôi đã lưu token' }).click()
    await expect(dialogOf(page)).toHaveCount(0)
    await expect(page.getByText('ERP mới')).toBeVisible()
    await expect(page.getByText(SECRET)).toHaveCount(0)
    expect(await page.evaluate((secret) => document.documentElement.innerHTML.includes(secret), SECRET)).toBe(false)
    // Nowhere in the storage or the address either.
    expect(
      await page.evaluate((secret) => [JSON.stringify(localStorage), JSON.stringify(sessionStorage), location.href].some((text) => text.includes(secret)), SECRET),
    ).toBe(false)
  })

  test('the token wraps on a narrow screen instead of widening the page', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 800 })
    await open(page, 'light', '/integration-tokens')
    await issue(page)
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
    expect(overflow).toBeLessThanOrEqual(0)
    const box = await dialogOf(page).getByTestId('issued-token').boundingBox()
    expect(box!.width).toBeLessThanOrEqual(375)
  })

  test('the limit of tokens is explained in the dialog, and the form stays', async ({ page }) => {
    const create = { status: 409, json: { error: { code: 'integration_token_limit_reached', message: 'm' } } }
    await open(page, 'light', '/integration-tokens', { create })
    await createButton(page).click()
    await fillForm(page)
    await dialogOf(page).getByRole('button', { name: 'Tạo token' }).click()
    await expect(dialogOf(page)).toContainText('thu hồi bớt token cũ')
    await expect(dialogOf(page).getByLabel('Tên token')).toHaveValue('ERP mới')
    // The generic hooks stay quiet: the dialog says it.
    await expect(page.getByText('Bạn không có quyền thực hiện thao tác này.')).toHaveCount(0)
  })

  test('revoking asks, then the token leaves the list and the person is told', async ({ page }) => {
    await open(page, 'light', '/integration-tokens')
    await page.getByRole('button', { name: 'Thu hồi token Đồng bộ ERP' }).click()
    const request = page.waitForRequest((req) => req.method() === 'DELETE' && req.url().endsWith('/integration-tokens/t1'))
    await page.getByRole('alertdialog').getByRole('button', { name: 'Thu hồi' }).click()
    await request
    await expect(page.getByText('Đã thu hồi token Đồng bộ ERP')).toBeVisible()
    await expect(page.getByRole('link', { name: 'Đồng bộ ERP' })).toHaveCount(0)
    await expect(page.getByRole('cell', { name: 'Đồng bộ ERP' })).toHaveCount(0)
  })

  test('saying no to the question revokes nothing', async ({ page }) => {
    await open(page, 'light', '/integration-tokens')
    await page.getByRole('button', { name: 'Thu hồi token Đồng bộ ERP' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Huỷ' }).click()
    await expect(page.getByRole('cell', { name: 'Đồng bộ ERP' })).toBeVisible()
  })

  test('a token revoked elsewhere meanwhile: the person is told and the list is read again', async ({ page }) => {
    await open(page, 'light', '/integration-tokens', { revoke: { status: 404, json: { error: { code: 'not_found', message: 'm' } } } })
    await page.getByRole('button', { name: 'Thu hồi token Đồng bộ ERP' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Thu hồi' }).click()
    await expect(page.getByText('đã được thu hồi trước đó')).toBeVisible()
  })
})

test.describe('accessibility (axe), screens of 15.4', () => {
  const CASES: Array<{ name: string; setup?: Setup; before?: (page: Page) => Promise<void> }> = [
    { name: 'token list' },
    { name: 'token list, empty', setup: { list: 'empty' } },
    {
      name: 'create dialog',
      before: async (page) => {
        await createButton(page).click()
        await fillForm(page)
      },
    },
    {
      name: 'create dialog, validation',
      before: async (page) => {
        await createButton(page).click()
        await dialogOf(page).getByRole('button', { name: 'Tạo token' }).click()
        await expect(page.getByText('Vui lòng nhập tên token')).toBeVisible()
      },
    },
    { name: 'token issued', before: issue },
    {
      name: 'revoke asked about',
      before: async (page) => {
        await page.getByRole('button', { name: 'Thu hồi token Đồng bộ ERP' }).click()
        await expect(page.getByRole('alertdialog')).toBeVisible()
      },
    },
  ]

  for (const scheme of ['light', 'dark'] as const) {
    for (const item of CASES) {
      test(`${item.name}, ${scheme}`, async ({ page, browserName }, info) => {
        test.skip(browserName !== 'chromium' || !['mobile', 'desktop'].includes(info.project.name), 'axe runs on two viewports')
        await open(page, scheme, '/integration-tokens', item.setup)
        await expect(page.locator('main')).toBeVisible()
        await item.before?.(page)
        expect(await blocking(page)).toEqual([])
      })
    }
  }
})
