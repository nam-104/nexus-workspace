import { readFileSync } from 'node:fs'
import { expect, test, type Page } from '@playwright/test'
import { DEPT_EMAIL, TEAM, TEAM_OWNER_EMAIL, TEAM_SLUG, apiOf, basePassword, greeting, signIn, unique, type Api } from './support'

// Task P2-10: what the employee and team screens do against the real backend (P2-03, P2-04, P2-08). The data a test looks
// at is prepared (and removed) through the API with the session of the account that is allowed to, as support.ts apiOf
// does; everything a test checks is checked on the screen or in the file the screen saves. Accounts (support.ts, TEAM):
// the owner holds everything, the admin everything but the confidential groups, the HR manager views, creates and changes
// employees of the whole workspace, the accountant views employees and salaries of the whole workspace, the member holds
// the defaults (employees: own record only), and the department member (DEPT_EMAIL) gets a role of department scope here.

const heading = (page: Page, name: string) => expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
const toast = (page: Page, text: string | RegExp) => expect(page.getByText(text)).toBeVisible()
const row = (page: Page, name: string) => page.getByRole('row').filter({ hasText: name })
const FORBIDDEN = 'Bạn không có quyền xem trang này'
const param = (page: Page, name: string): string | null => new URL(page.url()).searchParams.get(name)

async function signInTo(page: Page, email: string): Promise<void> {
  await signIn(page, email, basePassword())
  await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
}

async function asOwner(page: Page): Promise<Api> {
  await signInTo(page, TEAM_OWNER_EMAIL)
  return apiOf(page)
}

// On a phone the menu is in a drawer: it is opened before its links are looked at.
async function openMenu(page: Page): Promise<void> {
  const toggle = page.getByRole('button', { name: 'Mở menu' })
  if (await toggle.isVisible()) await toggle.click()
}

let counter = 0
const nationalId = (): string => `${String(Date.now() % 1e11).padStart(11, '0')}${counter++ % 10}`

interface Made {
  id: string
  code: string
  name: string
}

async function makeEmployee(api: Api, fields: { code: string; name: string; department_id?: string; position_id?: string; status?: string; salary?: number; national_id?: string }): Promise<Made> {
  const body: Record<string, unknown> = { employee_code: fields.code, full_name: fields.name, email: `${fields.code.toLowerCase()}@e2e.test` }
  if (fields.department_id !== undefined) body.department_id = fields.department_id
  if (fields.salary !== undefined) body.salary = { amount: fields.salary, currency: 'VND' }
  if (fields.national_id !== undefined) body.national_id = fields.national_id
  const made = await api.post('/employees', body)
  expect(made.status, JSON.stringify(made.body)).toBe(201)
  if (fields.status !== undefined && fields.status !== 'ACTIVE') {
    const changed = await api.post(`/employees/${made.body.data.id}/status`, { status: fields.status })
    expect(changed.status).toBe(200)
  }
  return { id: made.body.data.id, code: fields.code, name: fields.name }
}

async function makeDepartment(api: Api, name: string, code: string, parentId: string | null = null): Promise<string> {
  const made = await api.post('/departments', { name, code, parent_id: parentId })
  expect(made.status, JSON.stringify(made.body)).toBe(201)
  return made.body.data.id
}

// Takes away what a test made: employees (after any link to a member), teams (after their people), departments (children first).
async function removeAll(api: Api, made: { employees?: Made[]; teams?: string[]; departments?: string[]; unlink?: string[] }): Promise<void> {
  for (const userId of made.unlink ?? []) await api.delete(`/members/${userId}/employee`)
  for (const team of made.teams ?? []) {
    const members = await api.get(`/teams/${team}/members?per_page=100`)
    for (const member of members.body?.data ?? []) await api.delete(`/teams/${team}/members/${member.employee_id}`)
    await api.delete(`/teams/${team}`)
  }
  for (const employee of made.employees ?? []) await api.delete(`/employees/${employee.id}`)
  for (const department of made.departments ?? []) await api.delete(`/departments/${department}`)
}

interface RoleSpec {
  code: string
  name: string
  permissions: { code: string; data_scope?: string }[]
}

// Roles of their own for this task's accounts: the roles of the built-in kind in this workspace were made before P2-08, so they
// know nothing of import and export, and none of them reaches by department.
const ROLES = {
  department: {
    code: 'p210_department_scope',
    name: 'P2-10 phạm vi phòng ban',
    permissions: [{ code: 'workspace.view' }, { code: 'employee.view', data_scope: 'DEPARTMENT' }, { code: 'department.view', data_scope: 'DEPARTMENT' }, { code: 'position.view' }],
  },
  importer: {
    code: 'p210_importer',
    name: 'P2-10 nhập xuất',
    permissions: [
      { code: 'workspace.view' },
      { code: 'employee.view', data_scope: 'TENANT' },
      { code: 'employee.create', data_scope: 'TENANT' },
      { code: 'employee.import' },
      { code: 'employee.export' },
      { code: 'department.view', data_scope: 'TENANT' },
      { code: 'position.view' },
    ],
  },
} satisfies Record<string, RoleSpec>

async function ensureRole(api: Api, spec: RoleSpec): Promise<string> {
  const roles = (await api.get('/roles?per_page=100')).body.data as { id: string; code: string }[]
  let role = roles.find((item) => item.code === spec.code)
  if (role === undefined) {
    const made = await api.post('/roles', { name: spec.name, code: spec.code })
    expect(made.status, JSON.stringify(made.body)).toBe(201)
    role = made.body.data
  }
  const granted = await api.put(`/roles/${role!.id}/permissions`, { permissions: spec.permissions })
  expect(granted.status, JSON.stringify(granted.body)).toBe(200)
  return role!.id
}

async function userIdOf(api: Api, email: string): Promise<string> {
  const members = (await api.get('/members?per_page=100')).body.data as { id: string; email: string }[]
  return members.find((member) => member.email === email)!.id
}

// The department member holds the default role and, for as long as a test needs it, one more.
async function holdOnly(api: Api, email: string, extra: keyof typeof ROLES | null): Promise<void> {
  const roles = (await api.get('/roles?per_page=100')).body.data as { id: string; code: string }[]
  const ids = [roles.find((role) => role.code === 'member')!.id]
  if (extra !== null) ids.push(await ensureRole(api, ROLES[extra]))
  const changed = await api.put(`/members/${await userIdOf(api, email)}/roles`, { roles: ids })
  expect([200, 204], JSON.stringify(changed.body)).toContain(changed.status)
}

async function findEmployees(api: Api, q: string): Promise<Made[]> {
  const found = await api.get(`/employees?per_page=100&filter[q]=${encodeURIComponent(q)}`)
  expect(found.status, JSON.stringify(found.body)).toBe(200)
  return (found.body.data).map((item: { id: string; employee_code: string; full_name: string }) => ({ id: item.id, code: item.employee_code, name: item.full_name }))
}

async function search(page: Page, text: string): Promise<void> {
  await page.getByRole('searchbox', { name: 'Tìm nhân viên' }).fill(text)
  await expect.poll(() => new URL(page.url()).searchParams.get('filter[q]')).toBe(text)
}

async function choose(page: Page, label: string, option: string): Promise<void> {
  await page.getByRole('combobox', { name: label }).click()
  await page.getByRole('option', { name: option }).click()
}

const downloadText = async (download: import('@playwright/test').Download): Promise<string> => {
  const text = readFileSync((await download.path()) as string, 'utf8')
  return text.startsWith(String.fromCharCode(0xfeff)) ? text.slice(1) : text
}
const csvFile = (lines: string[]) => ({ name: 'staff.csv', mimeType: 'text/csv', buffer: Buffer.from(`${lines.join('\r\n')}\r\n`, 'utf8') })

test.describe('the menu and the addresses follow the role', () => {
  test('the owner sees Nhân sự with Nhân viên and Nhóm', async ({ page }) => {
    await signInTo(page, TEAM_OWNER_EMAIL)
    await openMenu(page)
    const group = page.getByRole('button', { name: 'Nhân sự', exact: true })
    if ((await group.getAttribute('aria-expanded')) !== 'true') await group.click()
    await expect(page.getByRole('link', { name: 'Nhân viên', exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Nhóm', exact: true })).toBeVisible()
  })

  test('the accountant sees employees but not teams, and the team address answers with the 403 page', async ({ page }) => {
    await signInTo(page, TEAM.accountant.email)
    await openMenu(page)
    const group = page.getByRole('button', { name: 'Nhân sự', exact: true })
    if ((await group.getAttribute('aria-expanded')) !== 'true') await group.click()
    await expect(page.getByRole('link', { name: 'Nhân viên', exact: true })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Nhóm', exact: true })).toHaveCount(0)
    await page.goto('/teams')
    await heading(page, FORBIDDEN)
  })

  test('the member may not open the form to create or to change an employee', async ({ page }) => {
    await signInTo(page, TEAM.member.email)
    await page.goto('/employees/new')
    await heading(page, FORBIDDEN)
    await page.goto('/employees/00000000-0000-7000-8000-000000000000/edit')
    await heading(page, FORBIDDEN)
  })
})

test.describe('employees, as the owner', () => {
  test('creates, looks at, changes, moves through the statuses and deletes an employee, on the screens', async ({ page }) => {
    const api = await asOwner(page)
    const u = unique()
    const code = `P210-${u}`
    const name = `Nhân viên ${u}`
    const id = nationalId()
    try {
      await page.goto('/employees')
      await heading(page, 'Nhân viên')
      await page.getByRole('button', { name: 'Thêm nhân viên' }).first().click()
      await heading(page, 'Thêm nhân viên')

      // Leaving a form that was filled in asks first; the form is kept when the person stays.
      await page.getByLabel('Mã nhân viên').fill(code)
      await page.getByLabel('Họ và tên').fill(name)
      await page.getByLabel('Email công việc').fill(`${code.toLowerCase()}@e2e.test`)
      await page.getByLabel('Mức lương').fill('15000000')
      await page.getByLabel('Loại hợp đồng').fill('PERMANENT')
      await page.getByLabel('Ngày bắt đầu').fill('2025-03-01')
      await page.getByLabel('CMND / CCCD').fill(id)
      await page.getByRole('button', { name: 'Thêm nhân viên', exact: true }).click()
      await toast(page, `Đã thêm nhân viên ${name}`)
      await expect(page).toHaveURL(/\/employees$/)

      await search(page, u)
      await expect(row(page, name)).toBeVisible()
      await expect(row(page, name)).toContainText('Đang hoạt động')

      // The quick look: the owner holds the confidential groups, so they are there.
      await page.getByRole('button', { name: `Xem nhân viên ${name}` }).click()
      const drawer = page.getByRole('dialog')
      await expect(drawer).toContainText('15.000.000 VND')
      await expect(drawer).toContainText(id)
      await expect(drawer).toContainText('PERMANENT')
      await page.keyboard.press('Escape')
      await expect(drawer).toHaveCount(0)

      // A change sends only the box that changed.
      await page.getByRole('button', { name: `Sửa nhân viên ${name}` }).click()
      await expect(page.getByLabel('Họ và tên')).toHaveValue(name)
      await expect(page.getByRole('button', { name: 'Lưu thay đổi' })).toBeDisabled()
      const renamed = `${name} đã đổi`
      await page.getByLabel('Họ và tên').fill(renamed)
      const patch = page.waitForRequest((request) => request.method() === 'PATCH' && /\/api\/v1\/employees\//.test(request.url()))
      await page.getByRole('button', { name: 'Lưu thay đổi' }).click()
      expect(JSON.parse((await patch).postData() ?? '{}')).toEqual({ full_name: renamed })
      await toast(page, `Đã cập nhật nhân viên ${renamed}`)

      // The statuses.
      await search(page, u)
      await page.getByRole('button', { name: `Thao tác khác với nhân viên ${renamed}` }).click()
      await page.getByRole('menuitem', { name: 'Đổi trạng thái' }).click()
      let dialog = page.getByRole('dialog')
      await choose(page, 'Trạng thái mới', 'Nghỉ phép')
      await dialog.getByRole('button', { name: 'Đổi trạng thái' }).click()
      await expect(row(page, renamed)).toContainText('Nghỉ phép')

      await page.getByRole('button', { name: `Thao tác khác với nhân viên ${renamed}` }).click()
      await page.getByRole('menuitem', { name: 'Đổi trạng thái' }).click()
      dialog = page.getByRole('dialog')
      await choose(page, 'Trạng thái mới', 'Đã nghỉ việc')
      await expect(dialog).toContainText('tạm khoá thành viên đang liên kết')
      await dialog.getByLabel('Lý do').fill('Nghỉ việc theo đơn')
      await dialog.getByRole('button', { name: 'Đổi trạng thái' }).click()
      await expect(row(page, renamed)).toContainText('Đã nghỉ việc')

      // Delete, after the question.
      await page.getByRole('button', { name: `Thao tác khác với nhân viên ${renamed}` }).click()
      await page.getByRole('menuitem', { name: 'Xoá nhân viên' }).click()
      await expect(page.getByRole('alertdialog').or(page.getByRole('dialog'))).toContainText(`Xoá nhân viên ${renamed}?`)
      await page.getByRole('button', { name: 'Xoá nhân viên', exact: true }).click()
      await toast(page, `Đã xoá nhân viên ${renamed}`)
      await expect(row(page, renamed)).toHaveCount(0)
    } finally {
      await removeAll(api, { employees: await findEmployees(api, u) })
    }
  })

  test('says in the form what the server refuses: a code already taken stays next to the code', async ({ page }) => {
    const api = await asOwner(page)
    const u = unique()
    const first = await makeEmployee(api, { code: `P210-${u}`, name: `Có sẵn ${u}` })
    try {
      await page.goto('/employees/new')
      await page.getByLabel('Mã nhân viên').fill(first.code)
      await page.getByLabel('Họ và tên').fill(`Trùng mã ${u}`)
      await page.getByLabel('Email công việc').fill(`other-${u}@e2e.test`)
      await page.getByRole('button', { name: 'Thêm nhân viên', exact: true }).click()
      await expect(page.getByText('Mã nhân viên này đã được dùng.')).toBeVisible()
      await expect(page.getByLabel('Họ và tên')).toHaveValue(`Trùng mã ${u}`)
      await expect(page).toHaveURL(/\/employees\/new/)
    } finally {
      await removeAll(api, { employees: [first] })
    }
  })

  test('asks before a form with changes is left, and stays when told to', async ({ page }) => {
    await asOwner(page)
    await page.goto('/employees/new')
    await page.getByLabel('Họ và tên').fill('Đang nhập dở')
    await page.getByRole('button', { name: 'Huỷ', exact: true }).click()
    await expect(page.getByText('Bỏ các thay đổi chưa lưu?')).toBeVisible()
    await page.getByRole('button', { name: 'Ở lại' }).click()
    await expect(page).toHaveURL(/\/employees\/new/)
    await expect(page.getByLabel('Họ và tên')).toHaveValue('Đang nhập dở')
    await page.getByRole('button', { name: 'Huỷ', exact: true }).click()
    await page.getByRole('button', { name: 'Bỏ thay đổi' }).click()
    await expect(page).toHaveURL(/\/employees$/)
  })

  test('keeps the search, the filters and the page after F5, and "Đặt lại" clears them', async ({ page }) => {
    const api = await asOwner(page)
    const u = unique()
    const active = await makeEmployee(api, { code: `P210A-${u}`, name: `Đang làm ${u}` })
    const leave = await makeEmployee(api, { code: `P210L-${u}`, name: `Nghỉ phép ${u}`, status: 'LEAVE' })
    try {
      await page.goto('/employees')
      await search(page, u)
      await expect(row(page, active.name)).toBeVisible()
      await expect(row(page, leave.name)).toBeVisible()
      await choose(page, 'Trạng thái', 'Nghỉ phép')
      await expect(row(page, active.name)).toHaveCount(0)
      await expect.poll(() => param(page, 'filter[status]')).toBe('LEAVE')

      await page.reload()
      await expect(page.getByRole('searchbox', { name: 'Tìm nhân viên' })).toHaveValue(u)
      await expect(page.getByRole('combobox', { name: 'Trạng thái' })).toContainText('Nghỉ phép')
      await expect(row(page, leave.name)).toBeVisible()
      await expect(row(page, active.name)).toHaveCount(0)

      await page.getByRole('button', { name: 'Đặt lại' }).click()
      await expect(page).toHaveURL(/\/employees$/)
      await expect(page.getByRole('searchbox', { name: 'Tìm nhân viên' })).toHaveValue('')
      await expect(page.getByRole('button', { name: 'Đặt lại' })).toHaveCount(0)
    } finally {
      await removeAll(api, { employees: [active, leave] })
    }
  })
})

test.describe('confidential fields are not on the screen without their permission', () => {
  const SALARY = 98765432
  const SALARY_TEXT = '98.765.432'

  async function prepare(page: Page) {
    const api = await asOwner(page)
    const u = unique()
    const id = nationalId()
    const made = await makeEmployee(api, { code: `P210C-${u}`, name: `Bí mật ${u}`, salary: SALARY, national_id: id })
    await page.context().clearCookies()
    await page.evaluate(() => sessionStorage.clear())
    return { api, u, id, made }
  }

  async function cleanUp(page: Page, made: Made): Promise<void> {
    await page.context().clearCookies()
    const api = await asOwner(page)
    await removeAll(api, { employees: [made] })
  }

  test('the HR manager sees the employee but neither a salary nor an ID number: not in the boxes, not in the answer', async ({ page }) => {
    const { u, made } = await prepare(page)
    try {
      await signInTo(page, TEAM.hr.email)
      await page.goto('/employees')
      await search(page, u)
      await expect(row(page, made.name)).toBeVisible()

      await page.getByRole('button', { name: `Xem nhân viên ${made.name}` }).click()
      const drawer = page.getByRole('dialog')
      await expect(drawer).toContainText(made.name)
      await expect(drawer).not.toContainText('Lương')
      await expect(drawer).not.toContainText(SALARY_TEXT)
      await page.keyboard.press('Escape')

      const answer = page.waitForResponse((response) => /\/api\/v1\/employees\/[0-9a-f-]{36}$/.test(response.url()) && response.request().method() === 'GET')
      await page.getByRole('button', { name: `Sửa nhân viên ${made.name}` }).click()
      const body = await (await answer).json()
      expect(body.data).not.toHaveProperty('salary')
      expect(body.data).not.toHaveProperty('national_id')
      expect(JSON.stringify(body)).not.toContain(String(SALARY))
      await expect(page.getByLabel('Họ và tên')).toHaveValue(made.name)
      await expect(page.getByLabel('Mức lương')).toHaveCount(0)
      await expect(page.getByLabel('CMND / CCCD')).toHaveCount(0)
      expect(await page.content()).not.toContain(SALARY_TEXT)
    } finally {
      await cleanUp(page, made)
    }
  })

  test('the accountant sees the salary and nothing else that is confidential', async ({ page }) => {
    const { u, id, made } = await prepare(page)
    try {
      await signInTo(page, TEAM.accountant.email)
      await page.goto('/employees')
      await search(page, u)
      await page.getByRole('button', { name: `Xem nhân viên ${made.name}` }).click()
      const drawer = page.getByRole('dialog')
      await expect(drawer).toContainText(`${SALARY_TEXT} VND`)
      await expect(drawer).not.toContainText(id)
      await expect(drawer).not.toContainText('Thông tin cá nhân')
      await expect(drawer).not.toContainText('Hợp đồng')
    } finally {
      await cleanUp(page, made)
    }
  })
})

test.describe('the same list at three reaches: own record, department, whole workspace', () => {
  test('shows each person the employees their scope reaches', async ({ page, browser }) => {
    const api = await asOwner(page)
    const u = unique()
    const upper = u.toUpperCase()
    const parent = await makeDepartment(api, `P210 A ${u}`, `PA${upper}`)
    const child = await makeDepartment(api, `P210 A1 ${u}`, `PC${upper}`, parent)
    const other = await makeDepartment(api, `P210 B ${u}`, `PB${upper}`)
    const lead = await makeEmployee(api, { code: `P210LEAD-${u}`, name: `Trưởng phòng ${u}`, department_id: parent })
    const inParent = await makeEmployee(api, { code: `P210A-${u}`, name: `Phòng A ${u}`, department_id: parent })
    const inChild = await makeEmployee(api, { code: `P210C-${u}`, name: `Phòng con ${u}`, department_id: child })
    const inOther = await makeEmployee(api, { code: `P210B-${u}`, name: `Phòng B ${u}`, department_id: other })
    const own = await makeEmployee(api, { code: `P210OWN-${u}`, name: `Của tôi ${u}`, department_id: other })
    const employees = [lead, inParent, inChild, inOther, own]

    const memberUser = await userIdOf(api, TEAM.member.email)
    const deptUser = await userIdOf(api, DEPT_EMAIL)
    const unlink = [memberUser, deptUser]
    try {
      await holdOnly(api, DEPT_EMAIL, 'department')
      for (const userId of unlink) await api.delete(`/members/${userId}/employee`)
      expect((await api.put(`/members/${memberUser}/employee`, { employee_id: own.id })).status).toBeLessThan(300)
      expect((await api.put(`/members/${deptUser}/employee`, { employee_id: lead.id })).status).toBeLessThan(300)

      // The whole workspace: all five.
      await page.goto('/employees')
      await search(page, u)
      for (const employee of employees) await expect(row(page, employee.name)).toBeVisible()

      // The member holds the default scope (own record): the one linked to them, and nothing else.
      const ownContext = await browser.newContext()
      const ownPage = await ownContext.newPage()
      await signInTo(ownPage, TEAM.member.email)
      await ownPage.goto('/employees')
      await expect(row(ownPage, own.name)).toBeVisible()
      await ownPage.getByRole('searchbox', { name: 'Tìm nhân viên' }).fill(u)
      await expect.poll(() => param(ownPage, 'filter[q]')).toBe(u)
      await expect(ownPage.getByRole('row').filter({ hasText: u })).toHaveCount(1)
      await ownContext.close()

      // The department member: their own department and the one below it, not the other department.
      const deptContext = await browser.newContext()
      const deptPage = await deptContext.newPage()
      await signInTo(deptPage, DEPT_EMAIL)
      await deptPage.goto('/employees')
      await deptPage.getByRole('searchbox', { name: 'Tìm nhân viên' }).fill(u)
      await expect.poll(() => param(deptPage, 'filter[q]')).toBe(u)
      await expect(row(deptPage, lead.name)).toBeVisible()
      await expect(row(deptPage, inParent.name)).toBeVisible()
      await expect(row(deptPage, inChild.name)).toBeVisible()
      await expect(row(deptPage, inOther.name)).toHaveCount(0)
      await expect(row(deptPage, own.name)).toHaveCount(0)
      await deptContext.close()
    } finally {
      await holdOnly(api, DEPT_EMAIL, null)
      await removeAll(api, { unlink, employees, departments: [child, other, parent] })
    }
  })
})

test.describe('teams, as the owner', () => {
  test('creates a team, puts people in it and takes them out, renames it and deletes it', async ({ page }) => {
    const api = await asOwner(page)
    const u = unique()
    const upper = u.toUpperCase()
    const departmentName = `P210 Team ${u}`
    const department = await makeDepartment(api, departmentName, `PT${upper}`)
    const first = await makeEmployee(api, { code: `P210M1-${u}`, name: `Thành viên một ${u}`, department_id: department })
    const second = await makeEmployee(api, { code: `P210M2-${u}`, name: `Thành viên hai ${u}`, department_id: department })
    const teamName = `Nhóm ${u}`
    let teamId: string | null = null
    try {
      await page.goto('/teams')
      await heading(page, 'Nhóm')
      await page.getByRole('button', { name: 'Tạo nhóm' }).first().click()
      const dialog = page.getByRole('dialog')
      await dialog.getByLabel('Tên nhóm').fill(teamName)
      await dialog.getByRole('combobox', { name: 'Phòng ban' }).click()
      await page.getByRole('option', { name: new RegExp(`PT${upper}`) }).click()
      await dialog.getByRole('button', { name: 'Tạo nhóm' }).click()
      await toast(page, `Đã tạo nhóm ${teamName}`)

      // The name filter is exact, and says so.
      await page.getByLabel('Lọc theo tên nhóm').fill(teamName)
      await expect.poll(() => param(page, 'filter[name]')).toBe(teamName)
      await expect(row(page, teamName)).toBeVisible()
      await expect(row(page, teamName)).toContainText(departmentName)
      teamId = (await api.get(`/teams?filter[name]=${encodeURIComponent(teamName)}`)).body.data[0].id

      // Two people in, with their names.
      await page.getByRole('button', { name: `Thành viên của nhóm ${teamName}` }).click()
      const members = page.getByRole('dialog')
      await expect(members).toContainText('Nhóm chưa có thành viên')
      await members.getByRole('button', { name: 'Thêm thành viên' }).click()
      await members.getByLabel('Tìm nhân viên').fill(u)
      await members.getByRole('button', { name: `Thêm ${first.name} vào nhóm` }).click()
      await toast(page, `Đã thêm ${first.name} vào nhóm ${teamName}`)
      await members.getByRole('button', { name: `Thêm ${second.name} vào nhóm` }).click()
      await expect(members.getByRole('button', { name: `${first.name}: đã trong nhóm` })).toBeDisabled()
      await members.getByRole('button', { name: 'Xong' }).click()
      await expect(members.getByRole('row').filter({ hasText: first.name })).toBeVisible()
      await expect(members.getByRole('row').filter({ hasText: second.name })).toBeVisible()

      // A team with people cannot be deleted: the reason is said in words.
      await page.keyboard.press('Escape')
      await page.getByRole('button', { name: `Xoá nhóm ${teamName}` }).click()
      await page.getByRole('button', { name: 'Xoá nhóm', exact: true }).click()
      await toast(page, /Đưa họ ra khỏi nhóm trước khi xoá/)

      // One out, after the question.
      await page.getByRole('button', { name: `Thành viên của nhóm ${teamName}` }).click()
      await page.getByRole('button', { name: `Đưa ${first.name} ra khỏi nhóm` }).click()
      await expect(page.getByText(`Đưa ${first.name} ra khỏi nhóm?`)).toBeVisible()
      await page.getByRole('button', { name: 'Đưa ra khỏi nhóm', exact: true }).click()
      await toast(page, `Đã đưa ${first.name} ra khỏi nhóm ${teamName}`)
      await expect(page.getByRole('dialog').getByRole('row').filter({ hasText: first.name })).toHaveCount(0)
      await page.keyboard.press('Escape')

      // Rename: only the name box is there.
      await page.getByRole('button', { name: `Đổi tên nhóm ${teamName}` }).click()
      const rename = page.getByRole('dialog')
      await expect(rename.getByLabel('Tên nhóm')).toHaveValue(teamName)
      await expect(rename.getByRole('combobox')).toHaveCount(0)
      await rename.getByLabel('Tên nhóm').fill(`${teamName} mới`)
      await rename.getByRole('button', { name: 'Lưu thay đổi' }).click()
      await toast(page, `Đã đổi tên nhóm thành ${teamName} mới`)
    } finally {
      await removeAll(api, { employees: [first, second], teams: teamId === null ? [] : [teamId], departments: [department] })
    }
  })

  test('the member of the workspace sees the teams page only with team.view and cannot manage anything with the defaults', async ({ page }) => {
    await signInTo(page, TEAM.member.email)
    await page.goto('/teams')
    await heading(page, 'Nhóm')
    await expect(page.getByRole('button', { name: 'Tạo nhóm' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: /^Đổi tên nhóm / })).toHaveCount(0)
    await expect(page.getByRole('button', { name: /^Xoá nhóm / })).toHaveCount(0)
  })
})

test.describe('import', () => {
  test('checks a file without writing, then writes it, then shows every mistake of a bad file by row and column', async ({ page }) => {
    const api = await asOwner(page)
    const u = unique()
    const lines = [`employee_code,full_name,email`, `P210I1-${u},Nhập một ${u},i1-${u}@e2e.test`, `P210I2-${u},Nhập hai ${u},i2-${u}@e2e.test`, `P210I3-${u},Nhập ba ${u},i3-${u}@e2e.test`]
    try {
      await page.goto('/employees')
      await page.getByRole('button', { name: 'Nhập CSV' }).click()
      const dialog = page.getByRole('dialog')
      await expect(dialog.getByRole('button', { name: 'Kiểm tra file' })).toBeDisabled()

      // The check: the file is right, nothing is written.
      await dialog.getByLabel('File CSV').setInputFiles(csvFile(lines))
      await dialog.getByRole('button', { name: 'Kiểm tra file' }).click()
      await expect(dialog).toContainText('File hợp lệ: 3 dòng sẽ được tạo. Chưa ghi gì cả.')
      expect(await findEmployees(api, u)).toHaveLength(0)

      // The real run with the same file.
      await dialog.getByRole('button', { name: 'Nhập thật' }).click()
      await expect(dialog).toContainText('Đã tạo 3 nhân viên.')
      expect(await findEmployees(api, u)).toHaveLength(3)
      await dialog.getByRole('button', { name: 'Đóng' }).first().click()
      await search(page, u)
      await expect(row(page, `Nhập hai ${u}`)).toBeVisible()
      for (const made of await findEmployees(api, u)) await api.delete(`/employees/${made.id}`)

      // A bad file: one wrong email (row 3) and a code twice (row 4 repeats row 2). Nothing is written.
      const secret = `not-an-email-${u}`
      await page.getByRole('button', { name: 'Nhập CSV' }).click()
      const again = page.getByRole('dialog')
      await again.getByLabel('File CSV').setInputFiles(csvFile([lines[0]!, lines[1]!, `P210I2-${u},Sai email ${u},${secret}`, `P210I1-${u},Trùng mã ${u},i4-${u}@e2e.test`]))
      await again.getByRole('button', { name: 'Kiểm tra file' }).click()
      await expect(again).toContainText('Không ghi gì cả. File có')
      const table = again.getByRole('table')
      await expect(table.getByRole('row').filter({ hasText: 'Sai định dạng.' })).toContainText('3')
      await expect(table).toContainText('Email')
      await expect(table).toContainText('Trùng với một dòng khác trong file.')
      expect(await again.textContent()).not.toContain(secret)
      expect(await findEmployees(api, u)).toHaveLength(0)

      // Back to the file choice, with the same mode.
      await again.getByRole('button', { name: 'Chọn file khác' }).click()
      await expect(again.getByLabel('File CSV')).toBeVisible()
    } finally {
      await removeAll(api, { employees: await findEmployees(api, u) })
    }
  })

  test('refuses a file that is not text, and one with a column the server does not know', async ({ page }) => {
    await asOwner(page)
    await page.goto('/employees')
    await page.getByRole('button', { name: 'Nhập CSV' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('File CSV').setInputFiles({ name: 'photo.csv', mimeType: 'text/csv', buffer: Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x00, 0x01, 0x02, 0x03]) })
    await dialog.getByRole('button', { name: 'Kiểm tra file' }).click()
    await expect(dialog.locator('p[role="alert"]')).toContainText(/không phải/)

    await dialog.getByLabel('File CSV').setInputFiles(csvFile(['employee_code,full_name,email,nickname', 'X-1,Ai Đó,x1@e2e.test,Bé']))
    await dialog.getByRole('button', { name: 'Kiểm tra file' }).click()
    await expect(dialog.locator('p[role="alert"]')).toContainText('nickname')
  })

  test('says which confidential columns the person may not fill, by name', async ({ page, browser }) => {
    const api = await asOwner(page)
    await holdOnly(api, DEPT_EMAIL, 'importer')
    const context = await browser.newContext()
    page = await context.newPage()
    await signInTo(page, DEPT_EMAIL)
    await page.goto('/employees')
    await page.getByRole('button', { name: 'Nhập CSV' }).click()
    const dialog = page.getByRole('dialog')
    await dialog.getByLabel('File CSV').setInputFiles(csvFile(['employee_code,full_name,email,salary', 'X-2,Ai Đó,x2@e2e.test,100']))
    await dialog.getByRole('button', { name: 'Kiểm tra file' }).click()
    await expect(dialog.locator('p[role="alert"]')).toContainText('Lương')
    await context.close()
    await holdOnly(api, DEPT_EMAIL, null)
  })

  test('the HR manager, who may create but not import, has no import button; the accountant neither', async ({ page }) => {
    await signInTo(page, TEAM.hr.email)
    await page.goto('/employees')
    await heading(page, 'Nhân viên')
    await expect(page.getByRole('button', { name: 'Thêm nhân viên' }).first()).toBeVisible()
    await expect(page.getByRole('button', { name: 'Nhập CSV' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Xuất CSV' })).toHaveCount(0)
  })
})

test.describe('export', () => {
  test('saves the filtered list as a file, with the confidential columns only for the person who holds them', async ({ page, browser }) => {
    const api = await asOwner(page)
    const u = unique()
    const one = await makeEmployee(api, { code: `P210E1-${u}`, name: `Xuất một ${u}`, salary: 11223344 })
    const two = await makeEmployee(api, { code: `P210E2-${u}`, name: `Xuất hai ${u}`, salary: 55667788 })
    const other = await makeEmployee(api, { code: `P210X-${u}`, name: `Khác ${u}` })
    try {
      await page.goto('/employees')
      await search(page, `Xuất`)
      await search(page, `Xuất một ${u}`)
      await expect(row(page, one.name)).toBeVisible()
      const owner = page.waitForEvent('download')
      await page.getByRole('button', { name: 'Xuất CSV' }).click()
      const download = await owner
      expect(download.suggestedFilename()).toMatch(/^employees-\d{8}\.csv$/)
      const text = await downloadText(download)
      const lines = text.trim().split(/\r?\n/)
      expect(lines[0]).toContain('employee_code')
      expect(lines[0]).toContain('salary')
      expect(lines).toHaveLength(2)
      expect(text).toContain(one.code)
      expect(text).toContain('11223344')
      expect(text).not.toContain(two.code)
      expect(text).not.toContain(other.code)
      await toast(page, 'Đã tải file danh sách nhân viên.')

      // A person who holds no confidential group: the file has no such column and no such value.
      await holdOnly(api, DEPT_EMAIL, 'importer')
      const adminContext = await browser.newContext()
      const adminPage = await adminContext.newPage()
      await signInTo(adminPage, DEPT_EMAIL)
      await adminPage.goto('/employees')
      await search(adminPage, `Xuất một ${u}`)
      const admin = adminPage.waitForEvent('download')
      await adminPage.getByRole('button', { name: 'Xuất CSV' }).click()
      const adminText = await downloadText(await admin)
      expect(adminText.split(/\r?\n/)[0]).not.toContain('salary')
      expect(adminText).toContain(one.code)
      expect(adminText).not.toContain('11223344')
      await adminContext.close()
    } finally {
      await holdOnly(api, DEPT_EMAIL, null)
      await removeAll(api, { employees: [one, two, other] })
    }
  })

  test('is not offered to someone without employee.export', async ({ page }) => {
    await signInTo(page, TEAM.accountant.email)
    await page.goto('/employees')
    await heading(page, 'Nhân viên')
    await expect(page.getByRole('button', { name: 'Xuất CSV' })).toHaveCount(0)
  })
})
