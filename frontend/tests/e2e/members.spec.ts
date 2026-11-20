import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'

type Scheme = 'light' | 'dark'

// Evidence of 15.3: the member list (search, filters, states) and the dialog that changes the roles of a member. The API is
// answered by the test (the real backend comes in 15.6).
const SHOTS: Record<string, readonly Scheme[]> = {
  mobile: ['light', 'dark'],
  tablet: ['light'],
  desktop: ['light', 'dark'],
  wide: ['light'],
}
const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-15/screenshots/members/', import.meta.url))

const user = { id: 'u1', email: 'an@example.com', full_name: 'Nguyễn Văn An', avatar_url: null, status: 'ACTIVE' }
const workspace = { id: 'w1', name: 'Công ty An Phát', slug: 'an-phat', status: 'ACTIVE', membership_status: 'ACTIVE', is_owner: false }

const roleRef = (id: string, name: string, code: string) => ({ id, name, code })
const OWNER = roleRef('r-owner', 'Chủ sở hữu', 'owner')
const ADMIN = roleRef('r-admin', 'Quản trị', 'admin')
const MEMBER_ROLE = roleRef('r-member', 'Thành viên', 'member')
const HR = roleRef('r1', 'Quản lý nhân sự', 'hr_manager')
const ACCOUNTANT = roleRef('r2', 'Kế toán', 'accountant')

const person = (id: string, full_name: string, email: string, overrides: Record<string, unknown> = {}) => ({
  id,
  full_name,
  email,
  membership_status: 'ACTIVE',
  is_owner: false,
  roles: [MEMBER_ROLE],
  joined_at: '2026-11-04T01:00:00+00:00',
  ...overrides,
})
const MEMBERS = [
  person('u-owner', 'Trần Văn Chủ', 'chu@an-phat.vn', { is_owner: true, roles: [OWNER], joined_at: '2026-09-01T01:00:00+00:00' }),
  person('u1', 'Nguyễn Văn An', 'an@example.com', { roles: [ADMIN], joined_at: '2026-09-02T01:00:00+00:00' }),
  person('u-hoa', 'Lê Thị Hoa', 'hoa@an-phat.vn', { roles: [HR, MEMBER_ROLE], joined_at: '2026-10-12T01:00:00+00:00' }),
  person('u-binh', 'Phạm Quốc Bình', 'binh@an-phat.vn', { roles: [ACCOUNTANT], joined_at: '2026-10-20T01:00:00+00:00' }),
  person('u-invited', 'Đỗ Minh Châu', 'chau@an-phat.vn', { membership_status: 'INVITED', roles: [], joined_at: '2026-11-10T01:00:00+00:00' }),
  person('u-sus', 'Vũ Hải Đăng', 'dang@an-phat.vn', { membership_status: 'SUSPENDED', roles: [MEMBER_ROLE], joined_at: '2026-10-01T01:00:00+00:00' }),
]
const roleDetail = (entry: { id: string; name: string; code: string }, system = false) => ({
  ...entry,
  is_system: system,
  editable: entry.code !== 'owner',
  permissions: [],
  created_at: '2026-11-04T01:00:00+00:00',
  updated_at: '2026-11-04T01:00:00+00:00',
})
const ROLES = [roleDetail(OWNER, true), roleDetail(ADMIN, true), roleDetail(MEMBER_ROLE, true), roleDetail(HR), roleDetail(ACCOUNTANT)]

const MANAGER = ['member.view', 'role.view', 'role.assign']
const VIEWER = ['member.view']

interface Setup {
  permissions?: string[]
  isOwner?: boolean
  list?: 'slow' | 'error' | 'empty'
  save?: { status: number; json?: unknown }
}

const permissionsOf = (codes: string[]) => Object.fromEntries(codes.map((code) => [code, 'TENANT']))
const paged = (data: unknown[]) => ({ data, meta: { current_page: 1, per_page: 20, total: data.length } })

async function open(page: Page, scheme: Scheme, path: string, setup: Setup = {}): Promise<void> {
  const permissions = setup.permissions ?? MANAGER
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url())
    const method = route.request().method()
    const apiPath = url.pathname.replace('/api/v1', '')
    const json = (body: unknown, status = 200) => route.fulfill({ status, json: body })

    if (apiPath === '/me') return json({ data: user })
    if (apiPath === '/workspaces') return json({ data: [workspace] })
    if (apiPath === '/me/permissions') return json({ data: { permissions: permissionsOf(permissions), is_owner: setup.isOwner ?? false } })
    if (apiPath === '/roles') return json(paged(ROLES))
    if (apiPath === '/members' && method === 'GET') {
      if (setup.list === 'slow') return new Promise(() => {})
      if (setup.list === 'error') return json({ error: { code: 'server_error', message: 'm' } }, 500)
      if (setup.list === 'empty') return json(paged([]))
      const search = (url.searchParams.get('search') ?? '').toLowerCase()
      const status = url.searchParams.get('filter[membership_status]')
      const roleId = url.searchParams.get('filter[role_id]')
      const found = MEMBERS.filter(
        (entry) =>
          (search === '' || entry.full_name.toLowerCase().includes(search) || entry.email.includes(search)) &&
          (status === null || entry.membership_status === status) &&
          (roleId === null || entry.roles.some((item) => item.id === roleId)),
      )
      return json(paged(found))
    }
    if (/^\/members\/[^/]+\/roles$/.test(apiPath) && method === 'PUT') return route.fulfill({ status: setup.save?.status ?? 200, json: setup.save?.json ?? { data: [] } })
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
const changeRoles = (page: Page, name: string) => page.getByRole('button', { name: `Đổi vai trò của ${name}` })

async function blocking(page: Page): Promise<string[]> {
  const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  return violations
    .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
    .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
}

for (const scheme of ['light', 'dark'] as const) {
  test.describe(`members screenshots, ${scheme}`, () => {
    test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || !SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set'))

    test('list', async ({ page }, info) => {
      await open(page, scheme, '/members')
      await expect(page.getByText('Lê Thị Hoa')).toBeVisible()
      await shoot(page, `list-${scheme}`, width(info))
    })

    test('list, viewer without actions', async ({ page }, info) => {
      await open(page, scheme, '/members', { permissions: VIEWER })
      await expect(page.getByText('Lê Thị Hoa')).toBeVisible()
      await expect(page.getByRole('button', { name: /^Đổi vai trò/ })).toHaveCount(0)
      await shoot(page, `list-viewer-${scheme}`, width(info))
    })

    test('list, loading', async ({ page }, info) => {
      await open(page, scheme, '/members', { list: 'slow' })
      await expect(page.locator('[aria-busy="true"]').first()).toBeVisible()
      await shoot(page, `list-loading-${scheme}`, width(info))
    })

    test('list, empty', async ({ page }, info) => {
      await open(page, scheme, '/members', { list: 'empty' })
      await expect(page.getByText('Chưa có thành viên nào')).toBeVisible()
      await shoot(page, `list-empty-${scheme}`, width(info))
    })

    test('list, error', async ({ page }, info) => {
      await open(page, scheme, '/members', { list: 'error' })
      await expect(page.getByText('Không tải được danh sách thành viên')).toBeVisible()
      await shoot(page, `list-error-${scheme}`, width(info))
    })

    test('list, search finds nobody', async ({ page }, info) => {
      await open(page, scheme, '/members?search=zzz')
      await expect(page.getByText('Không có thành viên phù hợp')).toBeVisible()
      await shoot(page, `list-no-match-${scheme}`, width(info))
    })

    test('list, filtered by status', async ({ page }, info) => {
      await open(page, scheme, '/members?filter[membership_status]=INVITED')
      await expect(page.getByText('Đỗ Minh Châu')).toBeVisible()
      await expect(page.getByText('Lê Thị Hoa')).toHaveCount(0)
      await shoot(page, `list-filtered-${scheme}`, width(info))
    })

    test('roles dialog', async ({ page }, info) => {
      await open(page, scheme, '/members')
      await changeRoles(page, 'Lê Thị Hoa').click()
      await expect(page.getByRole('dialog').getByRole('switch', { name: 'Quản lý nhân sự' })).toBeChecked()
      await shoot(page, `dialog-${scheme}`, width(info), false)
    })

    test('roles dialog, refused for reaching further than the person', async ({ page }, info) => {
      const save = { status: 403, json: { error: { code: 'role_exceeds_your_permissions', message: 'm', details: { permissions: ['employee.salary.view', 'audit.view'] } } } }
      await open(page, scheme, '/members', { save })
      await changeRoles(page, 'Lê Thị Hoa').click()
      await page.getByRole('dialog').getByRole('switch', { name: 'Kế toán' }).check()
      await page.getByRole('dialog').getByRole('button', { name: 'Lưu vai trò' }).click()
      await expect(page.getByRole('dialog').getByRole('alert')).toContainText('vượt quá quyền của bạn')
      // The explanation is in the dialog; no generic "not allowed" message floats over it.
      await expect(page.getByText('Bạn không có quyền thực hiện thao tác này.')).toHaveCount(0)
      await shoot(page, `dialog-refused-${scheme}`, width(info), false)
    })
  })
}

test.describe('members flow', () => {
  test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || info.project.name !== 'desktop', 'one viewport is enough for the flow'))

  test('the menu leads to the members', async ({ page }) => {
    await open(page, 'light', '/')
    await page.getByRole('link', { name: 'Thành viên' }).click()
    await heading(page, 'Thành viên')
    await expect(page).toHaveURL(/\/members$/)
  })

  test('a person without member.view has no menu entry (the 403 page has no menu, so the home page is checked)', async ({ page }) => {
    await open(page, 'light', '/', { permissions: ['workspace.view'] })
    await expect(page.getByRole('link', { name: 'Tổng quan' })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Thành viên' })).toHaveCount(0)
  })

  test('a person without member.view does not see the menu entry and lands on the 403 page', async ({ page }) => {
    await open(page, 'light', '/members', { permissions: ['workspace.view'] })
    await heading(page, 'Bạn không có quyền xem trang này')
    await expect(page.getByRole('link', { name: 'Thành viên' })).toHaveCount(0)
  })

  test('typing searches once after a pause, and the address keeps it', async ({ page }) => {
    await open(page, 'light', '/members')
    await expect(page.getByText('Phạm Quốc Bình')).toBeVisible()
    const requests: string[] = []
    page.on('request', (req) => {
      if (req.url().includes('/api/v1/members?')) requests.push(req.url())
    })
    await page.getByLabel('Tìm thành viên').pressSequentially('binh', { delay: 40 })
    await expect(page).toHaveURL(/search=binh/)
    await expect(page.getByText('Lê Thị Hoa')).toHaveCount(0)
    await expect(page.getByText('Phạm Quốc Bình')).toBeVisible()
    expect(requests).toHaveLength(1)
    // F5 keeps the search.
    await page.reload()
    await expect(page.getByLabel('Tìm thành viên')).toHaveValue('binh')
    await expect(page.getByText('Phạm Quốc Bình')).toBeVisible()
  })

  test('the filters go into the address and the list follows', async ({ page }) => {
    await open(page, 'light', '/members')
    await page.getByRole('combobox', { name: 'Trạng thái' }).click()
    await page.getByRole('option', { name: 'Đã mời' }).click()
    await expect(page).toHaveURL(/filter%5Bmembership_status%5D=INVITED|filter\[membership_status\]=INVITED/)
    await expect(page.getByText('Đỗ Minh Châu')).toBeVisible()
    await expect(page.getByText('Lê Thị Hoa')).toHaveCount(0)

    await page.getByRole('combobox', { name: 'Trạng thái' }).click()
    await page.getByRole('option', { name: 'Tất cả trạng thái' }).click()
    await page.getByRole('combobox', { name: 'Vai trò' }).click()
    await page.getByRole('option', { name: 'Kế toán' }).click()
    await expect(page.getByText('Phạm Quốc Bình')).toBeVisible()
    await expect(page.getByText('Lê Thị Hoa')).toHaveCount(0)
  })

  test('the rows of yourself, the owner and a suspended member cannot be changed', async ({ page }) => {
    await open(page, 'light', '/members')
    await expect(page.getByRole('button', { name: 'Bạn không thể tự thay đổi vai trò của chính mình' })).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Chủ sở hữu không đổi vai trò ở đây' })).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Thành viên đang bị tạm khoá, không đổi được vai trò' })).toBeDisabled()
    await expect(changeRoles(page, 'Lê Thị Hoa')).toBeEnabled()
  })

  test('changing the roles sends every role the member should hold, and says so', async ({ page }) => {
    await open(page, 'light', '/members')
    await changeRoles(page, 'Lê Thị Hoa').click()
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('switch', { name: 'Kế toán' }).check()
    await dialog.getByRole('switch', { name: 'Thành viên' }).uncheck()
    const request = page.waitForRequest((req) => req.method() === 'PUT' && req.url().endsWith('/members/u-hoa/roles'))
    await dialog.getByRole('button', { name: 'Lưu vai trò' }).click()
    const body = (await request).postDataJSON() as { roles: string[] }
    expect([...body.roles].sort()).toEqual(['r1', 'r2'])
    await expect(page.getByText('Đã cập nhật vai trò của Lê Thị Hoa')).toBeVisible()
    await expect(dialog).toHaveCount(0)
  })

  test('the admin role is locked for everybody but the owner', async ({ page }) => {
    await open(page, 'light', '/members')
    await changeRoles(page, 'Lê Thị Hoa').click()
    await expect(page.getByRole('dialog').getByRole('switch', { name: 'Quản trị' })).toBeDisabled()
  })

  test('the owner may switch the admin role', async ({ page }) => {
    await open(page, 'light', '/members', { isOwner: true })
    await changeRoles(page, 'Lê Thị Hoa').click()
    await expect(page.getByRole('dialog').getByRole('switch', { name: 'Quản trị' })).toBeEnabled()
  })

  test('a member who left meanwhile: the dialog says so', async ({ page }) => {
    await open(page, 'light', '/members', { save: { status: 404, json: { error: { code: 'not_found', message: 'm' } } } })
    await changeRoles(page, 'Lê Thị Hoa').click()
    await page.getByRole('dialog').getByRole('switch', { name: 'Kế toán' }).check()
    await page.getByRole('dialog').getByRole('button', { name: 'Lưu vai trò' }).click()
    await expect(page.getByRole('dialog').getByRole('alert')).toContainText('không còn trong không gian làm việc này')
  })
})

test.describe('accessibility (axe), screens of 15.3', () => {
  const CASES: Array<{ name: string; path: string; setup?: Setup; before?: (page: Page) => Promise<void> }> = [
    { name: 'members list', path: '/members' },
    { name: 'members list, viewer', path: '/members', setup: { permissions: VIEWER } },
    { name: 'members list, nobody found', path: '/members?search=zzz' },
    {
      name: 'roles dialog',
      path: '/members',
      before: async (page) => {
        await changeRoles(page, 'Lê Thị Hoa').click()
        await expect(page.getByRole('dialog').getByRole('switch', { name: 'Quản lý nhân sự' })).toBeChecked()
      },
    },
    {
      name: 'roles dialog, refused',
      path: '/members',
      setup: { save: { status: 403, json: { error: { code: 'role_exceeds_your_permissions', message: 'm', details: { permissions: ['audit.view'] } } } } },
      before: async (page) => {
        await changeRoles(page, 'Lê Thị Hoa').click()
        await page.getByRole('dialog').getByRole('switch', { name: 'Kế toán' }).check()
        await page.getByRole('dialog').getByRole('button', { name: 'Lưu vai trò' }).click()
        await expect(page.getByRole('dialog').getByRole('alert')).toBeVisible()
      },
    },
  ]

  for (const scheme of ['light', 'dark'] as const) {
    for (const item of CASES) {
      test(`${item.name}, ${scheme}`, async ({ page, browserName }, info) => {
        test.skip(browserName !== 'chromium' || !['mobile', 'desktop'].includes(info.project.name), 'axe runs on two viewports')
        await open(page, scheme, item.path, item.setup)
        await expect(page.locator('main')).toBeVisible()
        await item.before?.(page)
        expect(await blocking(page)).toEqual([])
      })
    }
  }
})
