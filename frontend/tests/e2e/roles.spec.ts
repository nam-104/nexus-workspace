import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'

type Scheme = 'light' | 'dark'

// Evidence of 15.2: the roles list, one role with its permission matrix (reading, editing, refused, unsaved), creating
// and deleting. The API is answered by the test (the real backend comes in 15.6).
const SHOTS: Record<string, readonly Scheme[]> = {
  mobile: ['light', 'dark'],
  tablet: ['light'],
  desktop: ['light', 'dark'],
  wide: ['light'],
}
const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-15/screenshots/roles/', import.meta.url))

const user = { id: 'u1', email: 'an@example.com', full_name: 'Nguyễn Văn An', avatar_url: null, status: 'ACTIVE' }
const workspace = { id: 'w1', name: 'Công ty An Phát', slug: 'an-phat', status: 'ACTIVE', membership_status: 'ACTIVE', is_owner: false }

const scoped = (code: string, module: string, description: string) => ({ code, module, description, scoped: true, allowed_scopes: ['OWN', 'DEPARTMENT', 'TENANT'] })
const onOff = (code: string, module: string, description: string) => ({ code, module, description, scoped: false, allowed_scopes: ['TENANT'] })
const CATALOG = [
  onOff('audit.view', 'audit', 'Read the audit log'),
  scoped('department.view', 'department', 'View departments'),
  scoped('employee.view', 'employee', 'View employee records'),
  scoped('employee.salary.view', 'employee', 'View salary'),
  scoped('employee.personal_data.view', 'employee', 'View personal data'),
  onOff('integration_token.manage', 'integration_token', 'Issue and revoke integration tokens'),
  onOff('member.view', 'member', 'List the members of the workspace'),
  onOff('member.invite', 'member', 'Invite people to the workspace'),
  onOff('role.view', 'role', 'List roles'),
  onOff('role.update', 'role', 'Change roles'),
  onOff('workspace.view', 'workspace', 'View the workspace profile'),
]

const grant = (code: string, data_scope = 'TENANT') => ({ code, data_scope })
const role = (overrides: Record<string, unknown> = {}) => ({
  id: 'r1',
  name: 'Quản lý nhân sự',
  code: 'hr_manager',
  is_system: false,
  editable: true,
  permissions: [grant('employee.view', 'DEPARTMENT'), grant('employee.salary.view', 'OWN'), grant('member.view'), grant('role.view'), grant('workspace.view')],
  created_at: '2026-11-04T01:00:00+00:00',
  updated_at: '2026-11-05T02:30:00+00:00',
  ...overrides,
})
const ROLES = [
  role({ id: 'r-owner', name: 'Chủ sở hữu', code: 'owner', is_system: true, editable: false, permissions: CATALOG.map((entry) => grant(entry.code)) }),
  role({ id: 'r-admin', name: 'Quản trị', code: 'admin', is_system: true }),
  role({ id: 'r-member', name: 'Thành viên', code: 'member', is_system: true, permissions: [grant('workspace.view'), grant('member.view')] }),
  role(),
  role({ id: 'r2', name: 'Kế toán', code: 'accountant', permissions: [grant('employee.view', 'OWN')] }),
]
const MANAGER = ['role.view', 'role.create', 'role.update', 'role.delete']
const VIEWER = ['role.view']

interface Setup {
  permissions?: string[]
  list?: 'slow' | 'error' | 'empty'
  detail?: Record<string, unknown> | 404
  save?: { status: number; json?: unknown }
  remove?: { status: number; json?: unknown }
}

const permissionsOf = (codes: string[]) => Object.fromEntries(codes.map((code) => [code, 'TENANT']))
const paged = (data: unknown[]) => ({ data, meta: { current_page: 1, per_page: 20, total: data.length } })

async function open(page: Page, scheme: Scheme, path: string, setup: Setup = {}): Promise<void> {
  const permissions = setup.permissions ?? MANAGER
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url())
    const method = route.request().method()
    const path = url.pathname.replace('/api/v1', '')
    const json = (body: unknown, status = 200) => route.fulfill({ status, json: body })

    if (path === '/me') return json({ data: user })
    if (path === '/workspaces') return json({ data: [workspace] })
    if (path === '/me/permissions') return json({ data: { permissions: permissionsOf(permissions), is_owner: false } })
    if (path === '/permissions') return json(paged(CATALOG))
    if (path === '/roles' && method === 'GET') {
      if (setup.list === 'slow') return new Promise(() => {})
      if (setup.list === 'error') return json({ error: { code: 'server_error', message: 'm' } }, 500)
      return json(paged(setup.list === 'empty' ? [] : ROLES))
    }
    if (path === '/roles' && method === 'POST') return json({ data: role({ id: 'r-new', name: 'Quản lý kho', code: 'quan_ly_kho', permissions: [] }) }, 201)
    if (path.endsWith('/permissions') && method === 'PUT') return route.fulfill({ status: setup.save?.status ?? 200, json: setup.save?.json ?? { data: role() } })
    const one = /^\/roles\/([^/]+)$/.exec(path)
    if (one !== null && method === 'GET') {
      if (setup.detail === 404) return json({ error: { code: 'not_found', message: 'm' } }, 404)
      const found = setup.detail ?? ROLES.find((entry) => entry.id === one[1]) ?? role()
      return json({ data: found })
    }
    if (one !== null && method === 'DELETE') return route.fulfill({ status: setup.remove?.status ?? 204, json: setup.remove?.json })
    return json({ error: { code: 'not_found', message: 'm' } }, 404)
  })
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await page.goto(path)
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
}

// A page is photographed whole; a state with an overlay or a bar stuck to the bottom of the screen is photographed as the
// person sees it (the viewport), because a whole-page picture would put them in the middle of the page.
async function shoot(page: Page, name: string, width: number | undefined, fullPage = true): Promise<void> {
  await page.evaluate(() => document.fonts.ready)
  mkdirSync(SHOT_DIR, { recursive: true })
  await page.screenshot({ path: `${SHOT_DIR}${name}-${width}.png`, fullPage })
}

const width = (info: { project: { use: { viewport?: { width: number } | null } } }) => info.project.use.viewport?.width
const heading = (page: Page, name: string) => expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
const row = (page: Page, code: string) => page.locator(`[data-permission="${code}"]`)

async function blocking(page: Page): Promise<string[]> {
  const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  return violations
    .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
    .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
}

for (const scheme of ['light', 'dark'] as const) {
  test.describe(`roles screenshots, ${scheme}`, () => {
    test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || !SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set'))

    test('list', async ({ page }, info) => {
      await open(page, scheme, '/roles')
      await expect(page.getByRole('link', { name: 'Kế toán' })).toBeVisible()
      await shoot(page, `list-${scheme}`, width(info))
    })

    test('list, viewer without buttons', async ({ page }, info) => {
      await open(page, scheme, '/roles', { permissions: VIEWER })
      await expect(page.getByRole('link', { name: 'Kế toán' })).toBeVisible()
      await expect(page.getByRole('button', { name: 'Tạo vai trò' })).toHaveCount(0)
      await shoot(page, `list-viewer-${scheme}`, width(info))
    })

    test('list, loading', async ({ page }, info) => {
      await open(page, scheme, '/roles', { list: 'slow' })
      await expect(page.locator('[aria-busy="true"]').first()).toBeVisible()
      await shoot(page, `list-loading-${scheme}`, width(info))
    })

    test('list, empty', async ({ page }, info) => {
      await open(page, scheme, '/roles', { list: 'empty' })
      await expect(page.getByText('Chưa có vai trò nào')).toBeVisible()
      await shoot(page, `list-empty-${scheme}`, width(info))
    })

    test('list, error', async ({ page }, info) => {
      await open(page, scheme, '/roles', { list: 'error' })
      await expect(page.getByText('Không tải được danh sách vai trò')).toBeVisible()
      await shoot(page, `list-error-${scheme}`, width(info))
    })

    test('create dialog, validation', async ({ page }, info) => {
      await open(page, scheme, '/roles')
      await page.getByRole('button', { name: 'Tạo vai trò' }).click()
      await page.getByRole('dialog').getByRole('button', { name: 'Tạo vai trò' }).click()
      await expect(page.getByText('Vui lòng nhập tên vai trò')).toBeVisible()
      await shoot(page, `create-validation-${scheme}`, width(info), false)
    })

    test('create dialog, filled', async ({ page }, info) => {
      await open(page, scheme, '/roles')
      await page.getByRole('button', { name: 'Tạo vai trò' }).click()
      await page.getByRole('dialog').getByLabel('Tên vai trò').fill('Quản lý kho')
      await expect(page.getByRole('dialog').getByLabel('Mã vai trò')).toHaveValue('quan_ly_kho')
      await shoot(page, `create-filled-${scheme}`, width(info), false)
    })

    test('role, reading', async ({ page }, info) => {
      await open(page, scheme, '/roles/r1')
      await heading(page, 'Quản lý nhân sự')
      await expect(row(page, 'employee.view')).toContainText('Trong phòng ban')
      await shoot(page, `detail-${scheme}`, width(info))
    })

    test('role, viewer', async ({ page }, info) => {
      await open(page, scheme, '/roles/r1', { permissions: VIEWER })
      await heading(page, 'Quản lý nhân sự')
      await expect(page.getByText('Bạn chỉ có quyền xem vai trò này.')).toBeVisible()
      await shoot(page, `detail-viewer-${scheme}`, width(info))
    })

    test('role, owner', async ({ page }, info) => {
      await open(page, scheme, '/roles/r-owner')
      await heading(page, 'Chủ sở hữu')
      await expect(page.getByText('luôn có mọi quyền')).toBeVisible()
      await shoot(page, `detail-owner-${scheme}`, width(info))
    })

    test('role, editing with changes', async ({ page }, info) => {
      await open(page, scheme, '/roles/r1')
      await heading(page, 'Quản lý nhân sự')
      await page.getByRole('button', { name: 'Chỉnh sửa quyền' }).click()
      await row(page, 'role.update').getByRole('switch').check()
      await row(page, 'member.view').getByRole('switch').uncheck()
      await expect(page.getByText('Đã thay đổi 2 quyền')).toBeVisible()
      await shoot(page, `edit-${scheme}`, width(info), false)
    })

    test('role, refused for reaching further than the person', async ({ page }, info) => {
      const save = { status: 403, json: { error: { code: 'role_exceeds_your_permissions', message: 'm', details: { permissions: ['employee.salary.view', 'audit.view'] } } } }
      await open(page, scheme, '/roles/r1', { save })
      await heading(page, 'Quản lý nhân sự')
      await page.getByRole('button', { name: 'Chỉnh sửa quyền' }).click()
      await row(page, 'audit.view').getByRole('switch').check()
      await page.getByRole('button', { name: 'Lưu thay đổi' }).click()
      await expect(page.getByRole('alert').filter({ hasText: 'vượt quá quyền của bạn' })).toBeVisible()
      // The explanation is in the page; no generic "not allowed" message floats over it.
      await expect(page.getByText('Bạn không có quyền thực hiện thao tác này.')).toHaveCount(0)
      await shoot(page, `edit-refused-${scheme}`, width(info), false)
    })

    test('role, unsaved changes asked about', async ({ page }, info) => {
      await open(page, scheme, '/roles/r1')
      await heading(page, 'Quản lý nhân sự')
      await page.getByRole('button', { name: 'Chỉnh sửa quyền' }).click()
      await row(page, 'audit.view').getByRole('switch').check()
      await page.getByRole('button', { name: 'Huỷ chỉnh sửa' }).click()
      await expect(page.getByRole('alertdialog')).toContainText('Bỏ các thay đổi chưa lưu?')
      await shoot(page, `unsaved-${scheme}`, width(info), false)
    })

    test('role, delete asked about', async ({ page }, info) => {
      await open(page, scheme, '/roles/r1')
      await heading(page, 'Quản lý nhân sự')
      await page.getByRole('button', { name: 'Xoá vai trò' }).click()
      await expect(page.getByRole('alertdialog')).toContainText('Xoá vai trò Quản lý nhân sự?')
      await shoot(page, `delete-${scheme}`, width(info), false)
    })

    test('role, not found', async ({ page }, info) => {
      await open(page, scheme, '/roles/missing', { detail: 404 })
      await expect(page.getByText('Không tìm thấy vai trò')).toBeVisible()
      await shoot(page, `detail-not-found-${scheme}`, width(info))
    })
  })
}

test.describe('roles flow', () => {
  test.beforeEach(({ browserName }, info) => test.skip(info.project.name !== 'desktop', `one viewport is enough for the flow (${browserName})`))

  test('the menu leads to the roles, and the list leads to a role', async ({ page }) => {
    await open(page, 'light', '/')
    await page.getByRole('link', { name: 'Vai trò và quyền' }).click()
    await heading(page, 'Vai trò và quyền')
    await page.getByRole('link', { name: 'Kế toán' }).click()
    await heading(page, 'Kế toán')
  })

  test('a person without role.view has no menu entry (the 403 page has no menu, so the home page is checked)', async ({ page }) => {
    await open(page, 'light', '/', { permissions: ['workspace.view'] })
    await expect(page.getByRole('link', { name: 'Tổng quan' })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Vai trò và quyền' })).toHaveCount(0)
  })

  test('a person without role.view does not see the menu entry and lands on the 403 page', async ({ page }) => {
    await open(page, 'light', '/roles', { permissions: ['workspace.view'] })
    await heading(page, 'Bạn không có quyền xem trang này')
    await expect(page.getByRole('link', { name: 'Vai trò và quyền' })).toHaveCount(0)
  })

  test('editing the permissions, saving, and the toast', async ({ page }) => {
    await open(page, 'light', '/roles/r1')
    await heading(page, 'Quản lý nhân sự')
    await page.getByRole('button', { name: 'Chỉnh sửa quyền' }).click()
    await row(page, 'role.update').getByRole('switch').check()
    const request = page.waitForRequest((req) => req.method() === 'PUT' && req.url().endsWith('/roles/r1/permissions'))
    await page.getByRole('button', { name: 'Lưu thay đổi' }).click()
    const body = (await request).postDataJSON() as { permissions: Array<{ code: string; data_scope?: string }> }
    expect(body.permissions).toContainEqual({ code: 'role.update' })
    expect(body.permissions).toContainEqual({ code: 'employee.view', data_scope: 'DEPARTMENT' })
    await expect(page.getByText('Đã lưu quyền của vai trò.')).toBeVisible()
  })

  test('leaving with unsaved changes asks first; staying keeps the changes, leaving drops them', async ({ page }) => {
    await open(page, 'light', '/roles/r1')
    await heading(page, 'Quản lý nhân sự')
    await page.getByRole('button', { name: 'Chỉnh sửa quyền' }).click()
    await row(page, 'audit.view').getByRole('switch').check()

    await page.getByRole('link', { name: 'Vai trò và quyền' }).first().click()
    await expect(page.getByRole('alertdialog')).toContainText('Bỏ các thay đổi chưa lưu?')
    await page.getByRole('alertdialog').getByRole('button', { name: 'Ở lại' }).click()
    await expect(page).toHaveURL(/\/roles\/r1$/)
    await expect(page.getByText('Đã thay đổi 1 quyền')).toBeVisible()

    await page.getByRole('link', { name: 'Vai trò và quyền' }).first().click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Bỏ thay đổi' }).click()
    await expect(page).toHaveURL(/\/roles$/)
  })

  test('creating a role opens it', async ({ page }) => {
    await open(page, 'light', '/roles')
    await page.getByRole('button', { name: 'Tạo vai trò' }).click()
    await page.getByRole('dialog').getByLabel('Tên vai trò').fill('Quản lý kho')
    await page.getByRole('dialog').getByRole('button', { name: 'Tạo vai trò' }).click()
    await expect(page).toHaveURL(/\/roles\/r-new$/)
  })

  test('deleting a role asks, then returns to the list and says so', async ({ page }) => {
    await open(page, 'light', '/roles/r1')
    await heading(page, 'Quản lý nhân sự')
    await page.getByRole('button', { name: 'Xoá vai trò' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Xoá vai trò' }).click()
    await expect(page).toHaveURL(/\/roles$/)
    await expect(page.getByText('Đã xoá vai trò Quản lý nhân sự.')).toBeVisible()
  })

  test('a role still held by people cannot be deleted, and the person is told why', async ({ page }) => {
    await open(page, 'light', '/roles/r1', { remove: { status: 409, json: { error: { code: 'role_in_use', message: 'm' } } } })
    await heading(page, 'Quản lý nhân sự')
    await page.getByRole('button', { name: 'Xoá vai trò' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Xoá vai trò' }).click()
    await expect(page.getByText('vẫn còn thành viên đang giữ vai trò này')).toBeVisible()
    await expect(page).toHaveURL(/\/roles\/r1$/)
  })
})

test.describe('accessibility (axe), screens of 15.2', () => {
  const CASES: Array<{ name: string; path: string; setup?: Setup; before?: (page: Page) => Promise<void>; heading: string }> = [
    { name: 'roles list', path: '/roles', heading: 'Vai trò và quyền' },
    { name: 'role, reading', path: '/roles/r1', heading: 'Quản lý nhân sự' },
    {
      name: 'role, editing',
      path: '/roles/r1',
      heading: 'Quản lý nhân sự',
      before: async (page) => {
        await page.getByRole('button', { name: 'Chỉnh sửa quyền' }).click()
        await row(page, 'audit.view').getByRole('switch').check()
        await expect(page.getByText('Đã thay đổi 1 quyền')).toBeVisible()
      },
    },
    {
      name: 'role, unsaved question',
      path: '/roles/r1',
      heading: 'Quản lý nhân sự',
      before: async (page) => {
        await page.getByRole('button', { name: 'Chỉnh sửa quyền' }).click()
        await row(page, 'audit.view').getByRole('switch').check()
        await page.getByRole('button', { name: 'Huỷ chỉnh sửa' }).click()
        await expect(page.getByRole('alertdialog')).toBeVisible()
      },
    },
    {
      name: 'create dialog',
      path: '/roles',
      heading: 'Vai trò và quyền',
      before: async (page) => {
        await page.getByRole('button', { name: 'Tạo vai trò' }).click()
        await expect(page.getByRole('dialog')).toBeVisible()
      },
    },
  ]

  for (const { name, path, setup, before, heading: title } of CASES) {
    for (const scheme of ['light', 'dark'] as const) {
      test(`${name}, ${scheme}: no serious or critical violation`, async ({ page, browserName }, info) => {
        test.skip(browserName !== 'chromium' || (info.project.name !== 'desktop' && info.project.name !== 'mobile'), 'axe runs once, in Chromium, on two viewports')
        await open(page, scheme, path, setup)
        await heading(page, title)
        await before?.(page)
        expect(await blocking(page)).toEqual([])
      })
    }
  }
})
