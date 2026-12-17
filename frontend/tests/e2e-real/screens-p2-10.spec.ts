import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'
import { TEAM, TEAM_OWNER_EMAIL, TEAM_SLUG, apiOf, basePassword, greeting, signIn, type Api } from './support'

// Task P2-10, step 10.4: the screens of the employee and team modules looked at with the real backend behind them (axe in
// light and dark, and pictures at the four widths of the project). Like the screens of P1-14 and P1-15, run by hand until the
// real-backend job exists (a gate of P1-16). The data is made for the run (a long list, a long name, a team with people) and
// removed after it; the only answer that is not the server's is the failure of the list, which a test cannot ask the server for.

type Scheme = 'light' | 'dark'

const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P2-10/screenshots/', import.meta.url))
const DARK_WIDTHS = [375, 1280]
const PREFIX = 'P210S'
const TEAM_NAME = 'Nhóm phát triển sản phẩm và vận hành hệ thống thanh toán khu vực miền Trung'
const LONG_NAME = 'Nguyễn Thị Hồng Ngọc Bảo Châu Thiên Ân Minh Khôi Gia Huy Phương Anh Trần Lê Phạm Hoàng Vũ Đặng Bùi Đỗ'
const FIRST = `${PREFIX}-01`
const LONG = `${PREFIX}-02`

interface Screen {
  name: string
  // The whole page is taken, not the first screen: for the lists, whose table is under the filters on a phone.
  full?: boolean
  open: (page: Page) => Promise<void>
  ready: (page: Page) => Promise<void>
}

const heading = (name: string) => async (page: Page) => {
  await expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
}

async function signInTo(page: Page, email: string): Promise<void> {
  await signIn(page, email, basePassword())
  await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
}

async function asOwner(page: Page, path: string): Promise<void> {
  await signInTo(page, TEAM_OWNER_EMAIL)
  await page.goto(path)
}

const csv = (lines: string[]) => ({ name: 'staff.csv', mimeType: 'text/csv', buffer: Buffer.from(`${lines.join('\r\n')}\r\n`, 'utf8') })

// The data the screens show: 30 employees (more than a page, one with a very long name and address), two departments, a position
// and a team with three people. Made through the API as the owner and taken away again.
let teamId: string | null = null
const employeeIds: string[] = []
const departmentIds: string[] = []
const positionIds: string[] = []
let firstId = ''

async function clean(api: Api): Promise<void> {
  const found = await api.get(`/employees?per_page=100&filter[q]=${PREFIX}`)
  const left = (found.body?.data ?? []) as { id: string }[]
  const teams = await api.get(`/teams?filter[name]=${encodeURIComponent(TEAM_NAME)}`)
  for (const team of (teams.body?.data ?? []) as { id: string }[]) {
    for (const member of ((await api.get(`/teams/${team.id}/members?per_page=100`)).body?.data ?? []) as { employee_id: string }[]) await api.delete(`/teams/${team.id}/members/${member.employee_id}`)
    await api.delete(`/teams/${team.id}`)
  }
  for (const employee of left) await api.delete(`/employees/${employee.id}`)
  for (const code of ['P210SAB', 'P210SA']) {
    for (const department of ((await api.get(`/departments?per_page=100&filter[code]=${code}`)).body?.data ?? []) as { id: string }[]) await api.delete(`/departments/${department.id}`)
  }
  for (const position of ((await api.get('/positions?per_page=100&filter[code]=P210SDEV')).body?.data ?? []) as { id: string }[]) await api.delete(`/positions/${position.id}`)
}

test.beforeAll(async ({ browser }) => {
  const context = await browser.newContext()
  const page = await context.newPage()
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  await clean(api)
  const parent = await api.post('/departments', { name: 'Khối công nghệ', code: 'P210SA', parent_id: null })
  expect(parent.status, JSON.stringify(parent.body)).toBe(201)
  departmentIds.push(parent.body.data.id)
  const child = await api.post('/departments', { name: 'Phát triển phần mềm', code: 'P210SAB', parent_id: parent.body.data.id })
  departmentIds.push(child.body.data.id)
  const position = await api.post('/positions', { name: 'Kỹ sư phần mềm', code: 'P210SDEV', level: 3 })
  positionIds.push(position.body.data.id)
  for (let index = 1; index <= 30; index++) {
    const number = String(index).padStart(2, '0')
    const code = `${PREFIX}-${number}`
    const body: Record<string, unknown> = {
      employee_code: code,
      full_name: index === 2 ? LONG_NAME : `Nhân viên mẫu ${number}`,
      email: index === 2 ? `${PREFIX.toLowerCase()}.nguyen.thi.hong.ngoc.bao.chau.thien.an.minh.khoi@cong-ty-co-ten-rat-dai.example.test` : `${code.toLowerCase()}@e2e.test`,
      department_id: index % 2 === 0 ? child.body.data.id : parent.body.data.id,
      position_id: position.body.data.id,
      joined_date: '2025-03-01',
      salary: { amount: 15000000 + index * 100000, currency: 'VND' },
      contract: { type: 'PERMANENT', start_date: '2025-03-01', end_date: null },
      national_id: `0792010${String(index).padStart(5, '0')}`,
      date_of_birth: '1995-04-17',
      address: index === 2 ? '12 Nguyễn Huệ, Phường Bến Nghé, Quận 1, Thành phố Hồ Chí Minh, Việt Nam, toà nhà số một, tầng mười hai' : '12 Nguyễn Huệ, Quận 1',
      bank_account: `97042212345${number}`,
    }
    const made = await api.post('/employees', body)
    expect(made.status, JSON.stringify(made.body)).toBe(201)
    employeeIds.push(made.body.data.id)
    if (index === 1) firstId = made.body.data.id
    if (index % 7 === 0) await api.post(`/employees/${made.body.data.id}/status`, { status: 'LEAVE' })
    if (index === 9) await api.post(`/employees/${made.body.data.id}/status`, { status: 'TERMINATED' })
  }
  const team = await api.post('/teams', { name: TEAM_NAME, department_id: child.body.data.id })
  expect(team.status, JSON.stringify(team.body)).toBe(201)
  teamId = team.body.data.id
  for (const id of employeeIds.slice(0, 3)) await api.post(`/teams/${teamId}/members`, { employee_id: id })
  await context.close()
})

test.afterAll(async ({ browser }) => {
  const context = await browser.newContext()
  const page = await context.newPage()
  await signInTo(page, TEAM_OWNER_EMAIL)
  await clean(apiOf(page))
  await context.close()
})

const rowOf = (page: Page, text: string) => page.getByRole('row').filter({ hasText: text })

const SCREENS: Screen[] = [
  {
    name: 'employees-list',
    full: true,
    open: (page) => asOwner(page, `/employees?filter[q]=${PREFIX}`),
    ready: async (page) => {
      await heading('Nhân viên')(page)
      await expect(rowOf(page, FIRST)).toBeVisible()
      await expect(page.getByRole('button', { name: 'Đặt lại' })).toBeVisible()
    },
  },
  {
    name: 'employees-long-text',
    open: (page) => asOwner(page, `/employees?filter[q]=${LONG}`),
    ready: async (page) => {
      await expect(rowOf(page, LONG_NAME)).toBeVisible()
    },
  },
  {
    name: 'employees-empty',
    open: (page) => asOwner(page, '/employees?filter[q]=khong-co-ai-mang-ten-nay'),
    ready: async (page) => {
      await expect(page.getByText('Không có nhân viên khớp')).toBeVisible()
    },
  },
  {
    name: 'employees-error',
    open: async (page) => {
      await signInTo(page, TEAM_OWNER_EMAIL)
      await page.route(/\/api\/v1\/employees\?/, (route) => route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: { code: 'server_error', message: 'x' } }) }))
      await page.goto('/employees')
    },
    ready: async (page) => {
      await expect(page.getByText('Không tải được danh sách nhân viên')).toBeVisible({ timeout: 20_000 })
    },
  },
  {
    name: 'employee-drawer',
    open: async (page) => {
      await asOwner(page, `/employees?filter[q]=${LONG}`)
      await page.getByRole('button', { name: `Xem nhân viên ${LONG_NAME}` }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog')).toContainText('Thông tin cá nhân')
      await expect(page.getByRole('dialog')).toContainText('VND')
    },
  },
  {
    name: 'employee-form-new',
    open: (page) => asOwner(page, '/employees/new'),
    ready: heading('Thêm nhân viên'),
  },
  {
    name: 'employee-form-errors',
    open: async (page) => {
      await asOwner(page, '/employees/new')
      await page.getByLabel('Mã nhân viên').fill('-sai ma')
      await page.getByLabel('Email công việc').fill('khong-phai-email')
      await page.getByRole('button', { name: 'Thêm nhân viên', exact: true }).click()
    },
    ready: async (page) => {
      await expect(page.getByText('Vui lòng nhập thông tin này.')).toBeVisible()
      await expect(page.getByText('Email chưa đúng định dạng.')).toBeVisible()
    },
  },
  {
    name: 'employee-form-edit',
    open: (page) => asOwner(page, `/employees/${firstId}/edit`),
    ready: async (page) => {
      await expect(page.getByLabel('Mã nhân viên')).toHaveValue(FIRST)
      await expect(page.getByLabel('Mức lương')).not.toHaveValue('')
    },
  },
  {
    name: 'employee-status',
    open: async (page) => {
      await asOwner(page, `/employees?filter[q]=${FIRST}`)
      await page.getByRole('button', { name: 'Thao tác khác với nhân viên Nhân viên mẫu 01' }).click()
      await page.getByRole('menuitem', { name: 'Đổi trạng thái' }).click()
      await page.getByRole('combobox', { name: 'Trạng thái mới' }).click()
      await page.getByRole('option', { name: 'Đã nghỉ việc' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog')).toContainText('tạm khoá thành viên đang liên kết')
    },
  },
  {
    name: 'employee-delete-confirm',
    open: async (page) => {
      await asOwner(page, `/employees?filter[q]=${FIRST}`)
      await page.getByRole('button', { name: 'Thao tác khác với nhân viên Nhân viên mẫu 01' }).click()
      await page.getByRole('menuitem', { name: 'Xoá nhân viên' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('alertdialog')).toContainText('Xoá nhân viên Nhân viên mẫu 01?')
    },
  },
  {
    name: 'employee-import',
    open: async (page) => {
      await asOwner(page, '/employees')
      await page.getByRole('button', { name: 'Nhập CSV' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByLabel('File CSV')).toBeVisible()
    },
  },
  {
    name: 'employee-import-ok',
    open: async (page) => {
      await asOwner(page, '/employees')
      await page.getByRole('button', { name: 'Nhập CSV' }).click()
      await page.getByRole('dialog').getByLabel('File CSV').setInputFiles(csv(['employee_code,full_name,email', 'P210SZ-1,Nhập thử một,p210sz1@e2e.test', 'P210SZ-2,Nhập thử hai,p210sz2@e2e.test']))
      await page.getByRole('dialog').getByRole('button', { name: 'Kiểm tra file' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog')).toContainText('File hợp lệ: 2 dòng sẽ được tạo')
    },
  },
  {
    name: 'employee-import-errors',
    open: async (page) => {
      await asOwner(page, '/employees')
      await page.getByRole('button', { name: 'Nhập CSV' }).click()
      await page.getByRole('dialog').getByLabel('File CSV').setInputFiles(
        csv(['employee_code,full_name,email,department_code', `${FIRST},Trùng mã,a@e2e.test,`, 'P210SZ-3,Sai email,khong-phai-email,', 'P210SZ-4,Phòng lạ,p210sz4@e2e.test,KHONG-CO', 'P210SZ-4,Trùng trong file,p210sz5@e2e.test,']),
      )
      await page.getByRole('dialog').getByRole('button', { name: 'Kiểm tra file' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByRole('table')).toContainText('Sai định dạng.')
    },
  },
  {
    name: 'teams-list',
    full: true,
    open: (page) => asOwner(page, '/teams'),
    ready: async (page) => {
      await heading('Nhóm')(page)
      await expect(rowOf(page, TEAM_NAME)).toBeVisible()
    },
  },
  {
    name: 'team-form',
    open: async (page) => {
      await asOwner(page, '/teams')
      await page.getByRole('button', { name: 'Tạo nhóm' }).first().click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByLabel('Tên nhóm')).toBeVisible()
    },
  },
  {
    name: 'team-members',
    open: async (page) => {
      await asOwner(page, '/teams')
      await page.getByRole('button', { name: `Thành viên của nhóm ${TEAM_NAME}` }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByRole('row').filter({ hasText: 'Nhân viên mẫu 01' })).toBeVisible()
    },
  },
  {
    name: 'team-add-member',
    open: async (page) => {
      await asOwner(page, '/teams')
      await page.getByRole('button', { name: `Thành viên của nhóm ${TEAM_NAME}` }).click()
      await page.getByRole('dialog').getByRole('button', { name: 'Thêm thành viên' }).click()
      await page.getByRole('dialog').getByLabel('Tìm nhân viên').fill('mẫu 1')
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByRole('button', { name: /^Thêm Nhân viên mẫu 1\d vào nhóm$/ }).first()).toBeVisible()
    },
  },
  {
    name: 'team-remove-confirm',
    open: async (page) => {
      await asOwner(page, '/teams')
      await page.getByRole('button', { name: `Thành viên của nhóm ${TEAM_NAME}` }).click()
      await page.getByRole('button', { name: 'Đưa Nhân viên mẫu 01 ra khỏi nhóm' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('alertdialog')).toContainText('Đưa Nhân viên mẫu 01 ra khỏi nhóm?')
    },
  },
  {
    name: 'forbidden',
    open: async (page) => {
      await signInTo(page, TEAM.accountant.email)
      await page.goto('/teams')
    },
    ready: heading('Bạn không có quyền xem trang này'),
  },
]

async function visit(page: Page, screen: Screen, scheme: Scheme): Promise<void> {
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await screen.open(page)
  await screen.ready(page)
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
  await page.evaluate(() => document.fonts.ready)
}

test.describe('the screens of P2-10 on the real backend', () => {
  for (const screen of SCREENS) {
    for (const scheme of ['light', 'dark'] as const) {
      test(`${screen.name}, ${scheme}: no serious or critical axe violation`, async ({ page }, info) => {
        test.skip(info.project.name !== 'desktop' && info.project.name !== 'mobile', 'axe on desktop and phone')
        await visit(page, screen, scheme)
        const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
        const blocking = violations
          .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
          .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
        expect(blocking).toEqual([])
      })

      test(`${screen.name}, ${scheme}: picture, and nothing runs sideways`, async ({ page }, info) => {
        const width = info.project.use.viewport?.width ?? 0
        test.skip(scheme === 'dark' && !DARK_WIDTHS.includes(width), 'dark pictures at 375 and 1280 only')
        await visit(page, screen, scheme)
        // The page itself never scrolls sideways (a table may, inside its own box).
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
        expect(overflow).toBeLessThanOrEqual(0)
        mkdirSync(SHOT_DIR, { recursive: true })
        await page.screenshot({ path: `${SHOT_DIR}${screen.name}-${scheme}-${width}.png`, fullPage: screen.full === true })
      })
    }
  }
})
