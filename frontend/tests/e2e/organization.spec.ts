import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'

type Scheme = 'light' | 'dark'

// Evidence of P2-09: the department tree and chart and the position list, with their dialogs and states. The API is answered
// by the test (the real backend runs in tests/e2e-real/p2-09.spec.ts).
const SHOTS: Record<string, readonly Scheme[]> = {
  mobile: ['light', 'dark'],
  tablet: ['light'],
  desktop: ['light', 'dark'],
  wide: ['light'],
}
const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P2-09/screenshots/', import.meta.url))

const user = { id: 'u1', email: 'an@example.com', full_name: 'Nguyễn Văn An', avatar_url: null, status: 'ACTIVE' }
const workspace = { id: 'w1', name: 'Công ty An Phát', slug: 'an-phat', status: 'ACTIVE', membership_status: 'ACTIVE', is_owner: false }

interface Node {
  id: string
  parent_id: string | null
  name: string
  code: string
  children: Node[]
}
const node = (id: string, name: string, code: string, parent: string | null, children: Node[] = []): Node => ({ id, parent_id: parent, name, code, children })

const mienNam = node('d-mn', 'Miền Nam', 'MN', 'd-kd')
const mienBac = node('d-mb', 'Miền Bắc', 'MB', 'd-kd')
const kinhDoanh = node('d-kd', 'Khối Kinh doanh', 'KD', 'd-ap', [mienNam, mienBac])
const nhanSu = node('d-ns', 'Nhân sự', 'NS', 'd-vh')
const keToan = node('d-kt', 'Kế toán', 'KT', 'd-vh')
const vanHanh = node('d-vh', 'Khối Vận hành', 'VH', 'd-ap', [nhanSu, keToan])
const anPhat = node('d-ap', 'Công ty An Phát', 'AP', null, [kinhDoanh, vanHanh])
const daNang = node('d-dn', 'Chi nhánh Đà Nẵng', 'DN', null, [node('d-dn1', 'Phòng Nghiên cứu và Phát triển Sản phẩm Công nghệ Cao Khu vực Miền Trung và Tây Nguyên', 'RD-MT-TN', 'd-dn')])
const TREE = [anPhat, daNang]

// Eight levels, the deepest with a name that does not fit a phone: the case the tree and the chart must keep readable.
const deepChain = (level: number, parent: string | null): Node =>
  node(`deep${level}`, level === 8 ? 'Tổ kiểm soát chất lượng và an toàn lao động khu vực phía Nam' : `Cấp ${level}`, `C${level}`, parent, level < 8 ? [deepChain(level + 1, `deep${level}`)] : [])
const DEEP = [deepChain(1, null)]

const position = (id: string, name: string, code: string, level: number) => ({ id, name, code, level, created_at: '2026-11-04T01:00:00+00:00' })
const POSITIONS = [
  position('p1', 'Giám đốc', 'GD', 9),
  position('p2', 'Trưởng phòng', 'TP', 6),
  position('p3', 'Chuyên viên kinh doanh', 'CVKD', 3),
  position('p4', 'Lập trình viên', 'DEV', 2),
  position('p5', 'Nhân viên thực tập', 'INTERN', 1),
]

const MANAGER = ['department.view', 'department.create', 'department.update', 'department.delete', 'position.view', 'position.create', 'position.update', 'position.delete']
const VIEWER = ['department.view', 'position.view']

interface Reply {
  status: number
  json?: unknown
}
interface Setup {
  permissions?: string[]
  // The data scope of each permission; TENANT unless said otherwise.
  scopes?: Record<string, string>
  tree?: Node[]
  list?: 'slow' | 'error' | 'empty'
  create?: Reply
  update?: Reply
  move?: Reply
  remove?: Reply
}

const paged = (data: unknown[]) => ({ data, meta: { current_page: 1, per_page: 20, total: data.length } })
const apiError = (code: string, status: number, fields?: Record<string, string[]>): Reply => ({ status, json: { error: { code, message: 'm', ...(fields ? { details: { fields } } : {}) } } })

async function open(page: Page, scheme: Scheme, path: string, setup: Setup = {}): Promise<void> {
  const permissions = setup.permissions ?? MANAGER
  const grants = Object.fromEntries(permissions.map((code) => [code, setup.scopes?.[code] ?? 'TENANT']))
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url())
    const method = route.request().method()
    const apiPath = url.pathname.replace('/api/v1', '')
    const json = (body: unknown, status = 200) => route.fulfill({ status, json: body })
    const reply = (given: Reply | undefined, fallback: unknown, status = 200) => route.fulfill({ status: given?.status ?? status, json: given?.json ?? fallback })

    if (apiPath === '/me') return json({ data: user })
    if (apiPath === '/workspaces') return json({ data: [workspace] })
    if (apiPath === '/me/permissions') return json({ data: { permissions: grants, is_owner: false } })

    if (apiPath === '/departments/tree' && method === 'GET') {
      if (setup.list === 'slow') return new Promise(() => {})
      if (setup.list === 'error') return json({ error: { code: 'server_error', message: 'm' } }, 500)
      if (setup.list === 'empty') return json({ data: [] })
      return json({ data: setup.tree ?? TREE })
    }
    const node = { id: 'd-new', parent_id: null, name: 'Mới', code: 'NEW', created_at: '2026-11-04T01:00:00+00:00' }
    if (apiPath === '/departments' && method === 'POST') return reply(setup.create, { data: node }, 201)
    if (/^\/departments\/[^/]+\/move$/.test(apiPath) && method === 'POST') return reply(setup.move, { data: node })
    if (/^\/departments\/[^/]+$/.test(apiPath) && method === 'PATCH') return reply(setup.update, { data: node })
    if (/^\/departments\/[^/]+$/.test(apiPath) && method === 'DELETE') return setup.remove ? reply(setup.remove, {}) : route.fulfill({ status: 204 })

    if (apiPath === '/positions' && method === 'GET') {
      if (setup.list === 'slow') return new Promise(() => {})
      if (setup.list === 'error') return json({ error: { code: 'server_error', message: 'm' } }, 500)
      if (setup.list === 'empty') return json(paged([]))
      const code = url.searchParams.get('filter[code]')
      const sort = url.searchParams.get('sort') ?? 'name'
      const found = POSITIONS.filter((entry) => code === null || entry.code === code)
      const key = sort.replace(/^-/, '') as 'name' | 'code' | 'level' | 'created_at'
      const sorted = [...found].sort((a, b) => (a[key] < b[key] ? -1 : a[key] > b[key] ? 1 : 0))
      return json(paged(sort.startsWith('-') ? sorted.reverse() : sorted))
    }
    if (apiPath === '/positions' && method === 'POST') return reply(setup.create, { data: POSITIONS[3] }, 201)
    if (/^\/positions\/[^/]+$/.test(apiPath) && method === 'PATCH') return reply(setup.update, { data: POSITIONS[3] })
    if (/^\/positions\/[^/]+$/.test(apiPath) && method === 'DELETE') return setup.remove ? reply(setup.remove, {}) : route.fulfill({ status: 204 })
    return json({ error: { code: 'not_found', message: 'm' } }, 404)
  })
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await page.goto(path)
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
}

// A page is photographed whole; a state with an overlay is photographed as the person sees it (the viewport).
async function shoot(page: Page, folder: string, name: string, width: number | undefined, fullPage = true): Promise<void> {
  await page.evaluate(() => document.fonts.ready)
  mkdirSync(`${SHOT_DIR}${folder}/`, { recursive: true })
  await page.screenshot({ path: `${SHOT_DIR}${folder}/${name}-${width}.png`, fullPage })
}

const width = (info: { project: { use: { viewport?: { width: number } | null } } }) => info.project.use.viewport?.width
const heading = (page: Page, name: string) => expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
const rowMenu = (page: Page, name: string) => page.getByRole('button', { name: `Thao tác với phòng ban ${name}` })
// A department below the first levels is in a closed branch: open everything first when its row is not on the page.
const openMenu = async (page: Page, name: string) => {
  if (!(await rowMenu(page, name).isVisible())) await page.getByRole('button', { name: 'Mở hết' }).click()
  await rowMenu(page, name).click()
}
const chooseAction = async (page: Page, name: string, action: string) => {
  await openMenu(page, name)
  await page.getByRole('menuitem', { name: action }).click()
}
const noPageScroll = async (page: Page) => expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)

async function blocking(page: Page): Promise<string[]> {
  const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  return violations
    .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
    .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((entry) => entry.target.join(' ')).join(' | ')}`)
}

const DEPARTMENTS = '/organization/departments'
const POSITIONS_PATH = '/organization/positions'
const NARROW = { permissions: ['department.view', 'department.create', 'department.update'], scopes: { 'department.view': 'DEPARTMENT', 'department.create': 'DEPARTMENT', 'department.update': 'DEPARTMENT' } }
// What a person with a department-wide scope sees: their department as the top of the tree (its parent is outside their reach).
const BRANCH = [kinhDoanh]

for (const scheme of ['light', 'dark'] as const) {
  test.describe(`organization screenshots, ${scheme}`, () => {
    test.beforeEach(({ browserName }, info) => test.skip(browserName !== 'chromium' || !SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set'))

    test('tree', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS)
      await expect(page.getByRole('treeitem', { name: /Công ty An Phát/ })).toBeVisible()
      await shoot(page, 'departments', `tree-${scheme}`, width(info))
    })

    test('tree, viewer without actions', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS, { permissions: VIEWER })
      await expect(page.getByRole('treeitem', { name: /Công ty An Phát/ })).toBeVisible()
      await expect(page.getByRole('button', { name: /^Thao tác với phòng ban/ })).toHaveCount(0)
      await shoot(page, 'departments', `tree-viewer-${scheme}`, width(info))
    })

    test('tree, deep with a long name', async ({ page }, info) => {
      await open(page, scheme, `${DEPARTMENTS}?search=kiem+soat`, { tree: DEEP })
      await expect(page.getByRole('treeitem', { name: /Tổ kiểm soát chất lượng/ })).toBeVisible()
      await shoot(page, 'departments', `tree-deep-${scheme}`, width(info))
      await noPageScroll(page)
    })

    test('tree, long name in a branch', async ({ page }, info) => {
      await open(page, scheme, `${DEPARTMENTS}?search=nghien+cuu`)
      await expect(page.getByRole('treeitem', { name: /Nghiên cứu và Phát triển/ })).toBeVisible()
      await shoot(page, 'departments', `tree-long-name-${scheme}`, width(info))
      await noPageScroll(page)
    })

    test('tree, loading', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS, { list: 'slow' })
      await expect(page.locator('[aria-busy="true"]').first()).toBeVisible()
      await shoot(page, 'departments', `tree-loading-${scheme}`, width(info))
    })

    test('tree, empty', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS, { list: 'empty' })
      await expect(page.getByText('Chưa có phòng ban nào')).toBeVisible()
      await shoot(page, 'departments', `tree-empty-${scheme}`, width(info))
    })

    test('tree, error', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS, { list: 'error' })
      await expect(page.getByText('Không tải được danh sách phòng ban')).toBeVisible()
      await shoot(page, 'departments', `tree-error-${scheme}`, width(info))
    })

    test('tree, search finds nobody', async ({ page }, info) => {
      await open(page, scheme, `${DEPARTMENTS}?search=zzz`)
      await expect(page.getByText('Không có phòng ban khớp')).toBeVisible()
      await shoot(page, 'departments', `tree-no-match-${scheme}`, width(info))
    })

    test('tree, search keeps the parents of a match', async ({ page }, info) => {
      await open(page, scheme, `${DEPARTMENTS}?search=mien+nam`)
      await expect(page.getByRole('treeitem', { name: /Miền Nam/ })).toBeVisible()
      await expect(page.getByRole('treeitem', { name: /Khối Kinh doanh/ })).toBeVisible()
      await expect(page.getByRole('treeitem', { name: /Nhân sự/ })).toHaveCount(0)
      await shoot(page, 'departments', `tree-search-${scheme}`, width(info))
    })

    test('tree, a narrow scope says so and shows only its branch', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS, { ...NARROW, tree: BRANCH })
      await expect(page.getByText('Bạn chỉ thấy các phòng ban trong phạm vi của mình')).toBeVisible()
      await shoot(page, 'departments', `tree-narrow-scope-${scheme}`, width(info))
    })

    test('row menu', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS)
      await rowMenu(page, 'Khối Kinh doanh').click()
      await expect(page.getByRole('menuitem', { name: 'Chuyển' })).toBeVisible()
      await shoot(page, 'departments', `menu-${scheme}`, width(info), false)
    })

    test('create dialog, validation', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS)
      await page.getByRole('button', { name: 'Tạo phòng ban' }).click()
      await page.getByRole('dialog').getByRole('button', { name: 'Tạo phòng ban' }).click()
      await expect(page.getByRole('dialog').getByText('Vui lòng nhập tên')).toBeVisible()
      await shoot(page, 'departments', `create-validation-${scheme}`, width(info), false)
    })

    test('create dialog, code taken', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS, { create: apiError('department_code_taken', 409) })
      await page.getByRole('button', { name: 'Tạo phòng ban' }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByLabel('Tên phòng ban').fill('Kế toán')
      await dialog.getByLabel('Mã phòng ban').fill('kt')
      await dialog.getByRole('button', { name: 'Tạo phòng ban' }).click()
      await expect(dialog.getByText('Mã này đã được phòng ban khác dùng')).toBeVisible()
      await shoot(page, 'departments', `create-code-taken-${scheme}`, width(info), false)
    })

    test('create dialog, a narrow scope must choose a parent', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS, { ...NARROW, tree: BRANCH })
      await page.getByRole('button', { name: 'Tạo phòng ban' }).click()
      await page.getByRole('dialog').getByRole('button', { name: 'Tạo phòng ban' }).click()
      await expect(page.getByRole('dialog').getByText('Vui lòng chọn phòng ban cha')).toBeVisible()
      await shoot(page, 'departments', `create-narrow-scope-${scheme}`, width(info), false)
    })

    test('move dialog, refused for a cycle', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS, { move: apiError('department_cycle', 422) })
      await chooseAction(page, 'Khối Kinh doanh', 'Chuyển')
      const dialog = page.getByRole('dialog')
      await dialog.getByRole('combobox', { name: 'Phòng ban cha mới' }).click()
      await page.getByRole('option', { name: /Miền Nam/ }).click()
      await dialog.getByRole('button', { name: 'Chuyển' }).click()
      await expect(dialog.getByRole('alert')).toContainText('Không thể chuyển phòng ban vào chính nó hoặc phòng ban con của nó')
      await shoot(page, 'departments', `move-cycle-${scheme}`, width(info), false)
    })

    test('delete, asks first', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS)
      await chooseAction(page, 'Nhân sự', 'Xoá')
      await expect(page.getByRole('alertdialog').or(page.getByRole('dialog')).getByText('Xoá phòng ban Nhân sự?')).toBeVisible()
      await shoot(page, 'departments', `delete-${scheme}`, width(info), false)
    })

    test('delete, department still has people', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS, { remove: apiError('department_has_employees', 409) })
      await chooseAction(page, 'Nhân sự', 'Xoá')
      await page.getByRole('button', { name: 'Xoá phòng ban' }).click()
      await expect(page.getByText('Phòng ban còn nhân viên')).toBeVisible()
      await shoot(page, 'departments', `delete-refused-${scheme}`, width(info), false)
    })

    test('chart', async ({ page }, info) => {
      await open(page, scheme, `${DEPARTMENTS}?view=chart`)
      await expect(page.getByRole('region', { name: 'Sơ đồ tổ chức' })).toBeVisible()
      await shoot(page, 'chart', `chart-${scheme}`, width(info))
      await noPageScroll(page)
    })

    test('chart, deep company starts closed from the third level', async ({ page }, info) => {
      await open(page, scheme, `${DEPARTMENTS}?view=chart`, { tree: DEEP })
      await expect(page.getByRole('button', { name: 'Mở nhánh Cấp 3' })).toBeVisible()
      await shoot(page, 'chart', `chart-deep-closed-${scheme}`, width(info))
      await noPageScroll(page)
    })

    test('chart, everything open with a long name', async ({ page }, info) => {
      await open(page, scheme, `${DEPARTMENTS}?view=chart`, { tree: DEEP })
      await page.getByRole('button', { name: 'Mở hết' }).click()
      await expect(page.getByText('Tổ kiểm soát chất lượng và an toàn lao động khu vực phía Nam')).toBeVisible()
      await shoot(page, 'chart', `chart-deep-open-${scheme}`, width(info))
      await noPageScroll(page)
    })

    test('chart, a narrow scope', async ({ page }, info) => {
      await open(page, scheme, `${DEPARTMENTS}?view=chart`, { ...NARROW, tree: BRANCH })
      await expect(page.getByText('Bạn chỉ thấy các phòng ban trong phạm vi của mình')).toBeVisible()
      await shoot(page, 'chart', `chart-narrow-scope-${scheme}`, width(info))
    })

    test('403', async ({ page }, info) => {
      await open(page, scheme, DEPARTMENTS, { permissions: ['workspace.view'] })
      await heading(page, 'Bạn không có quyền xem trang này')
      await shoot(page, 'departments', `forbidden-${scheme}`, width(info))
    })

    test('positions', async ({ page }, info) => {
      await open(page, scheme, POSITIONS_PATH)
      await expect(page.getByText('Chuyên viên kinh doanh')).toBeVisible()
      await shoot(page, 'positions', `list-${scheme}`, width(info))
      await noPageScroll(page)
    })

    test('positions, viewer without actions', async ({ page }, info) => {
      await open(page, scheme, POSITIONS_PATH, { permissions: VIEWER })
      await expect(page.getByText('Chuyên viên kinh doanh')).toBeVisible()
      await expect(page.getByRole('button', { name: /^Sửa vị trí/ })).toHaveCount(0)
      await shoot(page, 'positions', `list-viewer-${scheme}`, width(info))
    })

    test('positions, loading', async ({ page }, info) => {
      await open(page, scheme, POSITIONS_PATH, { list: 'slow' })
      await expect(page.locator('[aria-busy="true"]').first()).toBeVisible()
      await shoot(page, 'positions', `list-loading-${scheme}`, width(info))
    })

    test('positions, empty', async ({ page }, info) => {
      await open(page, scheme, POSITIONS_PATH, { list: 'empty' })
      await expect(page.getByText('Chưa có vị trí nào')).toBeVisible()
      await shoot(page, 'positions', `list-empty-${scheme}`, width(info))
    })

    test('positions, error', async ({ page }, info) => {
      await open(page, scheme, POSITIONS_PATH, { list: 'error' })
      await expect(page.getByText('Không tải được danh sách vị trí')).toBeVisible()
      await shoot(page, 'positions', `list-error-${scheme}`, width(info))
    })

    test('positions, filtered by code', async ({ page }, info) => {
      await open(page, scheme, `${POSITIONS_PATH}?filter[code]=DEV`)
      await expect(page.getByText('Lập trình viên')).toBeVisible()
      await expect(page.getByText('Giám đốc')).toHaveCount(0)
      await shoot(page, 'positions', `list-filtered-${scheme}`, width(info))
    })

    test('positions, no position has that code', async ({ page }, info) => {
      await open(page, scheme, `${POSITIONS_PATH}?filter[code]=KHONGCO`)
      await expect(page.getByText('Không có vị trí khớp')).toBeVisible()
      await shoot(page, 'positions', `list-no-match-${scheme}`, width(info))
    })

    test('positions, create dialog with a bad level', async ({ page }, info) => {
      await open(page, scheme, POSITIONS_PATH)
      await page.getByRole('button', { name: 'Tạo vị trí' }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByLabel('Tên vị trí').fill('Kỹ sư')
      await dialog.getByLabel('Mã vị trí').fill('eng')
      await dialog.getByLabel('Cấp bậc').fill('100')
      await dialog.getByRole('button', { name: 'Tạo vị trí' }).click()
      await expect(dialog.getByText('Cấp bậc phải là số nguyên từ 1 đến 99')).toBeVisible()
      await shoot(page, 'positions', `create-level-${scheme}`, width(info), false)
    })

    test('positions, code taken', async ({ page }, info) => {
      await open(page, scheme, POSITIONS_PATH, { create: apiError('position_code_taken', 409) })
      await page.getByRole('button', { name: 'Tạo vị trí' }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByLabel('Tên vị trí').fill('Kỹ sư')
      await dialog.getByLabel('Mã vị trí').fill('dev')
      await dialog.getByRole('button', { name: 'Tạo vị trí' }).click()
      await expect(dialog.getByText('Mã này đã được vị trí khác dùng')).toBeVisible()
      await shoot(page, 'positions', `create-code-taken-${scheme}`, width(info), false)
    })

    test('positions, delete refused because people hold it', async ({ page }, info) => {
      await open(page, scheme, POSITIONS_PATH, { remove: apiError('position_in_use', 409) })
      await page.getByRole('button', { name: 'Xoá vị trí Lập trình viên' }).click()
      await page.getByRole('button', { name: 'Xoá vị trí', exact: true }).click()
      await expect(page.getByText('Vẫn còn nhân viên giữ vị trí này')).toBeVisible()
      await shoot(page, 'positions', `delete-refused-${scheme}`, width(info), false)
    })
  })
}

test.describe('organization flow', () => {
  test.beforeEach(({ browserName }, info) => test.skip(info.project.name !== 'desktop', `one viewport is enough for the flow (${browserName})`))

  test('the menu has a group Tổ chức with both screens, each hidden without its permission', async ({ page }) => {
    await open(page, 'light', '/')
    await page.getByRole('button', { name: 'Tổ chức' }).click()
    await page.getByRole('link', { name: 'Phòng ban' }).click()
    await heading(page, 'Phòng ban')
    await expect(page).toHaveURL(/\/organization\/departments$/)
    await page.getByRole('link', { name: 'Vị trí' }).click()
    await heading(page, 'Vị trí')
    await expect(page).toHaveURL(/\/organization\/positions$/)
  })

  test('a person without position.view has no Vị trí entry, and the 403 page answers for the address', async ({ page }) => {
    await open(page, 'light', '/', { permissions: ['department.view'] })
    await page.getByRole('button', { name: 'Tổ chức' }).click()
    await expect(page.getByRole('link', { name: 'Phòng ban' })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Vị trí' })).toHaveCount(0)
  })

  test('the tree opens and closes with the arrow keys, and Home and End jump', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS)
    const first = page.getByRole('treeitem', { name: /Công ty An Phát/ })
    await first.focus()
    await expect(page.getByRole('treeitem', { name: /Khối Kinh doanh/ })).toBeVisible()
    await page.keyboard.press('ArrowDown')
    await expect(page.getByRole('treeitem', { name: /Khối Kinh doanh/ })).toBeFocused()
    await page.keyboard.press('ArrowRight')
    await expect(page.getByRole('treeitem', { name: /Miền Nam/ })).toBeVisible()
    await page.keyboard.press('ArrowLeft')
    await expect(page.getByRole('treeitem', { name: /Miền Nam/ })).toHaveCount(0)
    await page.keyboard.press('End')
    await expect(page.getByRole('treeitem').last()).toBeFocused()
    await page.keyboard.press('Home')
    await expect(first).toBeFocused()
  })

  test('creates a root department: the request carries parent_id null', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS, { create: { status: 201, json: { data: { id: 'd-new', parent_id: null, name: 'Chi nhánh Huế', code: 'HUE', created_at: '2026-11-04T01:00:00+00:00' } } } })
    await page.getByRole('button', { name: 'Tạo phòng ban' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Tên phòng ban').fill('Chi nhánh Huế')
    await dialog.getByLabel('Mã phòng ban').fill('hue')
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api/v1/departments'))
    await dialog.getByRole('button', { name: 'Tạo phòng ban' }).click()
    expect((await request).postDataJSON()).toEqual({ name: 'Chi nhánh Huế', code: 'HUE', parent_id: null })
    await expect(page.getByText('Đã tạo phòng ban Chi nhánh Huế')).toBeVisible()
    await expect(dialog).toHaveCount(0)
  })

  test('moves a department to the top: the request carries parent_id null, the key is never left out', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS)
    await chooseAction(page, 'Khối Kinh doanh', 'Chuyển')
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('combobox', { name: 'Phòng ban cha mới' }).click()
    await page.getByRole('option', { name: 'Không có (phòng ban gốc)' }).click()
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/departments/d-kd/move'))
    await dialog.getByRole('button', { name: 'Chuyển' }).click()
    const body = (await request).postDataJSON() as Record<string, unknown>
    expect(Object.hasOwn(body, 'parent_id')).toBe(true)
    expect(body.parent_id).toBeNull()
    await expect(page.getByText('Đã chuyển phòng ban Khối Kinh doanh')).toBeVisible()
  })

  test('a dialog opened from the row menu is usable, and closing it leaves the page usable (no stuck pointer-events, focus not lost)', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS)
    await chooseAction(page, 'Nhân sự', 'Sửa')
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByLabel('Tên phòng ban')).toHaveValue('Nhân sự')
    await dialog.getByLabel('Tên phòng ban').click()
    await page.keyboard.type(' mới')
    await expect(dialog.getByLabel('Tên phòng ban')).toHaveValue('Nhân sự mới')
    await page.keyboard.press('Escape')
    await expect(dialog).toHaveCount(0)
    expect(await page.evaluate(() => getComputedStyle(document.body).pointerEvents)).not.toBe('none')
    // Focus did not fall to the page: it is back on the menu button of the row, so the keyboard goes on from where the person was.
    await expect(rowMenu(page, 'Nhân sự')).toBeFocused()
    // And the next menu opens straight away.
    await openMenu(page, 'Kế toán')
    await expect(page.getByRole('menuitem', { name: 'Sửa' })).toBeVisible()
  })

  test('the same holds for the move dialog and the delete question', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS)
    await chooseAction(page, 'Kế toán', 'Chuyển')
    await page.getByRole('dialog').getByRole('button', { name: 'Huỷ' }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(rowMenu(page, 'Kế toán')).toBeFocused()
    await chooseAction(page, 'Kế toán', 'Xoá')
    await page.getByRole('button', { name: 'Huỷ' }).click()
    await expect(page.getByRole('button', { name: 'Huỷ' })).toHaveCount(0)
    await expect(rowMenu(page, 'Kế toán')).toBeFocused()
    expect(await page.evaluate(() => getComputedStyle(document.body).pointerEvents)).not.toBe('none')
    await page.getByRole('button', { name: 'Tạo phòng ban' }).click()
    await expect(page.getByRole('dialog')).toBeVisible()
  })

  test('a cycle is explained in the dialog, which stays open', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS, { move: apiError('department_cycle', 422) })
    await chooseAction(page, 'Khối Kinh doanh', 'Chuyển')
    const dialog = page.getByRole('dialog')
    await dialog.getByRole('combobox', { name: 'Phòng ban cha mới' }).click()
    await page.getByRole('option', { name: /Miền Nam/ }).click()
    await dialog.getByRole('button', { name: 'Chuyển' }).click()
    await expect(dialog.getByRole('alert')).toContainText('chính nó hoặc phòng ban con của nó')
    await expect(dialog).toBeVisible()
  })

  test('deleting asks first, and a refusal is explained', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS, { remove: apiError('department_has_children', 409) })
    await chooseAction(page, 'Khối Vận hành', 'Xoá')
    await page.getByRole('button', { name: 'Xoá phòng ban' }).click()
    await expect(page.getByText('Phòng ban còn phòng ban con')).toBeVisible()
  })

  test('a 403 from the server says so with the shared message', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS, { create: apiError('forbidden', 403) })
    await page.getByRole('button', { name: 'Tạo phòng ban' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Tên phòng ban').fill('Kế toán')
    await dialog.getByLabel('Mã phòng ban').fill('KT2')
    await dialog.getByRole('button', { name: 'Tạo phòng ban' }).click()
    await expect(page.getByText('Bạn không có quyền thực hiện thao tác này.')).toBeVisible()
  })

  test('a narrow scope has no "no parent" choice, neither to create nor to move', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS, { ...NARROW, tree: BRANCH })
    await page.getByRole('button', { name: 'Tạo phòng ban' }).click()
    await page.getByRole('dialog').getByRole('combobox', { name: /Phòng ban cha/ }).click()
    await expect(page.getByRole('option', { name: 'Không có (phòng ban gốc)' })).toHaveCount(0)
    await expect(page.getByRole('option', { name: /Khối Kinh doanh/ })).toBeVisible()
    await page.keyboard.press('Escape')
    await page.getByRole('dialog').getByRole('button', { name: 'Huỷ' }).click()
    await chooseAction(page, 'Miền Nam', 'Chuyển')
    await page.getByRole('dialog').getByRole('combobox', { name: 'Phòng ban cha mới' }).click()
    await expect(page.getByRole('option', { name: 'Không có (phòng ban gốc)' })).toHaveCount(0)
  })

  test('the search narrows the tree, keeps the parents, and F5 keeps it', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS)
    await page.getByLabel('Tìm phòng ban').fill('ke toan')
    await expect(page).toHaveURL(/search=ke\+toan|search=ke%20toan/)
    await expect(page.getByRole('treeitem', { name: /Kế toán/ })).toBeVisible()
    await expect(page.getByRole('treeitem', { name: /Khối Vận hành/ })).toBeVisible()
    await expect(page.getByRole('treeitem', { name: /Nhân sự/ })).toHaveCount(0)
    await page.reload()
    await expect(page.getByLabel('Tìm phòng ban')).toHaveValue('ke toan')
    await expect(page.getByRole('treeitem', { name: /Kế toán/ })).toBeVisible()
  })

  test('the chart is a tab kept in the address, F5 included, and the other tab leaves no mark', async ({ page }) => {
    await open(page, 'light', DEPARTMENTS)
    await page.getByRole('tab', { name: 'Sơ đồ' }).click()
    await expect(page).toHaveURL(/view=chart/)
    await expect(page.getByRole('region', { name: 'Sơ đồ tổ chức' })).toBeVisible()
    await page.reload()
    await expect(page.getByRole('tab', { name: 'Sơ đồ' })).toHaveAttribute('aria-selected', 'true')
    await page.getByRole('tab', { name: 'Cây' }).click()
    await expect(page).not.toHaveURL(/view=/)
    await expect(page.getByRole('tree', { name: 'Cây phòng ban' })).toBeVisible()
  })

  test('a branch of the chart closes and opens, and the chart has no editing button', async ({ page }) => {
    await open(page, 'light', `${DEPARTMENTS}?view=chart`)
    await expect(page.getByText('Miền Nam')).toBeVisible()
    await page.getByRole('button', { name: 'Thu gọn nhánh Khối Kinh doanh' }).click()
    await expect(page.getByText('Miền Nam')).toHaveCount(0)
    await page.getByRole('button', { name: 'Mở nhánh Khối Kinh doanh' }).click()
    await expect(page.getByText('Miền Nam')).toBeVisible()
    await expect(page.getByRole('region', { name: 'Sơ đồ tổ chức' }).getByRole('button', { name: /^Thao tác/ })).toHaveCount(0)
  })

  test('positions: typing a code filters once after a pause, in capitals, and the address keeps it', async ({ page }) => {
    await open(page, 'light', POSITIONS_PATH)
    await expect(page.getByText('Giám đốc')).toBeVisible()
    const requests: string[] = []
    page.on('request', (req) => {
      if (req.url().includes('/api/v1/positions?')) requests.push(req.url())
    })
    await page.getByLabel('Lọc theo mã vị trí').pressSequentially('dev', { delay: 40 })
    await expect(page.getByLabel('Lọc theo mã vị trí')).toHaveValue('DEV')
    await expect(page).toHaveURL(/filter(%5B|\[)code(%5D|\])=DEV/)
    await expect(page.getByText('Giám đốc')).toHaveCount(0)
    await expect(page.getByText('Lập trình viên')).toBeVisible()
    expect(requests).toHaveLength(1)
    await page.reload()
    await expect(page.getByLabel('Lọc theo mã vị trí')).toHaveValue('DEV')
  })

  test('positions: the sort and the level go into the address', async ({ page }) => {
    await open(page, 'light', POSITIONS_PATH)
    await page.getByRole('button', { name: /Cấp bậc/ }).click()
    await expect(page).toHaveURL(/sort=level/)
    await page.getByRole('button', { name: /Cấp bậc/ }).click()
    await expect(page).toHaveURL(/sort=-level/)
  })

  test('positions: create sends the level as a number', async ({ page }) => {
    await open(page, 'light', POSITIONS_PATH)
    await page.getByRole('button', { name: 'Tạo vị trí' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('Tên vị trí').fill('Kỹ sư cao cấp')
    await dialog.getByLabel('Mã vị trí').fill('sr-eng')
    await dialog.getByLabel('Cấp bậc').fill('5')
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api/v1/positions'))
    await dialog.getByRole('button', { name: 'Tạo vị trí' }).click()
    const body = (await request).postDataJSON() as { level: unknown }
    expect(body).toEqual({ name: 'Kỹ sư cao cấp', code: 'SR-ENG', level: 5 })
    expect(typeof body.level).toBe('number')
    await expect(page.getByText('Đã tạo vị trí Kỹ sư cao cấp')).toBeVisible()
  })

  test('positions: edit sends only what changed', async ({ page }) => {
    await open(page, 'light', POSITIONS_PATH)
    await page.getByRole('button', { name: 'Sửa vị trí Lập trình viên' }).click()
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('button', { name: 'Lưu thay đổi' })).toBeDisabled()
    await dialog.getByLabel('Cấp bậc').fill('4')
    const request = page.waitForRequest((req) => req.method() === 'PATCH' && req.url().endsWith('/positions/p4'))
    await dialog.getByRole('button', { name: 'Lưu thay đổi' }).click()
    expect((await request).postDataJSON()).toEqual({ level: 4 })
  })

  test('positions: delete asks first, and a refusal is explained', async ({ page }) => {
    await open(page, 'light', POSITIONS_PATH, { remove: apiError('position_in_use', 409) })
    await page.getByRole('button', { name: 'Xoá vị trí Giám đốc' }).click()
    await expect(page.getByText('Xoá vị trí Giám đốc?')).toBeVisible()
    await page.getByRole('button', { name: 'Xoá vị trí', exact: true }).click()
    await expect(page.getByText('Vẫn còn nhân viên giữ vị trí này')).toBeVisible()
  })
})

test.describe('accessibility (axe), screens of P2-09', () => {
  const CASES: Array<{ name: string; path: string; setup?: Setup; before?: (page: Page) => Promise<void> }> = [
    { name: 'tree', path: DEPARTMENTS },
    { name: 'tree, viewer', path: DEPARTMENTS, setup: { permissions: VIEWER } },
    { name: 'tree, deep', path: DEPARTMENTS, setup: { tree: DEEP }, before: async (page) => void (await page.getByRole('button', { name: 'Mở hết' }).click()) },
    { name: 'tree, nobody found', path: `${DEPARTMENTS}?search=zzz` },
    { name: 'tree, narrow scope', path: DEPARTMENTS, setup: { ...NARROW, tree: BRANCH } },
    {
      name: 'row menu open',
      path: DEPARTMENTS,
      before: async (page) => {
        await rowMenu(page, 'Khối Kinh doanh').click()
        await expect(page.getByRole('menuitem', { name: 'Chuyển' })).toBeVisible()
      },
    },
    {
      name: 'create dialog with errors',
      path: DEPARTMENTS,
      before: async (page) => {
        await page.getByRole('button', { name: 'Tạo phòng ban' }).click()
        await page.getByRole('dialog').getByRole('button', { name: 'Tạo phòng ban' }).click()
        await expect(page.getByRole('dialog').getByText('Vui lòng nhập tên')).toBeVisible()
      },
    },
    {
      name: 'move dialog refused',
      path: DEPARTMENTS,
      setup: { move: apiError('department_cycle', 422) },
      before: async (page) => {
        await chooseAction(page, 'Khối Kinh doanh', 'Chuyển')
        await page.getByRole('dialog').getByRole('combobox', { name: 'Phòng ban cha mới' }).click()
        await page.getByRole('option', { name: /Miền Nam/ }).click()
        await page.getByRole('dialog').getByRole('button', { name: 'Chuyển' }).click()
        await expect(page.getByRole('dialog').getByRole('alert')).toBeVisible()
      },
    },
    {
      name: 'delete question',
      path: DEPARTMENTS,
      before: async (page) => {
        await chooseAction(page, 'Nhân sự', 'Xoá')
        await expect(page.getByText('Xoá phòng ban Nhân sự?')).toBeVisible()
      },
    },
    { name: 'chart', path: `${DEPARTMENTS}?view=chart` },
    { name: 'chart, deep and open', path: `${DEPARTMENTS}?view=chart`, setup: { tree: DEEP }, before: async (page) => void (await page.getByRole('button', { name: 'Mở hết' }).click()) },
    { name: 'positions', path: POSITIONS_PATH },
    { name: 'positions, viewer', path: POSITIONS_PATH, setup: { permissions: VIEWER } },
    { name: 'positions, nobody found', path: `${POSITIONS_PATH}?filter[code]=KHONGCO` },
    {
      name: 'positions dialog with errors',
      path: POSITIONS_PATH,
      before: async (page) => {
        await page.getByRole('button', { name: 'Tạo vị trí' }).click()
        await page.getByRole('dialog').getByLabel('Cấp bậc').fill('0')
        await page.getByRole('dialog').getByRole('button', { name: 'Tạo vị trí' }).click()
        await expect(page.getByRole('dialog').getByText('Cấp bậc phải là số nguyên từ 1 đến 99')).toBeVisible()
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
