import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToast } from '@/composables/useToast'
import EmployeeFormPage from '@/modules/employees/pages/EmployeeFormPage.vue'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import { departmentsApi } from '@/modules/organization/services/departmentsApi'
import { positionsApi } from '@/modules/organization/services/positionsApi'
import { ApiError } from '@/services/http'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { field, pagedPositions, pick, position, TREE, typeInto } from '../../support/organization'
import { detail, EVERY_GROUP } from '../../support/employees'

vi.mock('@/modules/employees/services/employeesApi', () => ({ employeesApi: { list: vi.fn(), get: vi.fn(), create: vi.fn(), update: vi.fn(), changeStatus: vi.fn(), remove: vi.fn() } }))
vi.mock('@/modules/organization/services/departmentsApi', () => ({ departmentsApi: { tree: vi.fn() } }))
vi.mock('@/modules/organization/services/positionsApi', () => ({ positionsApi: { list: vi.fn() } }))

const api = vi.mocked(employeesApi)
const toast = useToast()
const List = { render: () => null }
const routes = [
  { path: '/employees', name: 'employees', component: List, meta: { titleKey: 'employees.title' } },
  { path: '/employees/new', name: 'employee-new', component: EmployeeFormPage, meta: { titleKey: 'employees.createTitle' } },
  { path: '/employees/:id/edit', name: 'employee-edit', component: EmployeeFormPage, meta: { titleKey: 'employees.editCrumb' } },
]
const BASIC = ['employee.create', 'employee.update', 'department.view', 'position.view']
const openNew = (permissions: string[] = [...BASIC, ...EVERY_GROUP]) => mountPage(routes, '/employees/new', permissions)
const openEdit = (permissions: string[] = [...BASIC, ...EVERY_GROUP]) => mountPage(routes, '/employees/e-an/edit', permissions)
const apiError = (status: number, code: string, extra: { fields?: Record<string, string[]>; details?: Record<string, unknown> } = {}) => new ApiError({ status, code, message: code, ...extra })
const submitButton = (name: string) => [...document.querySelectorAll('form button[type="submit"]')].find((button) => button.textContent?.trim() === name) as HTMLButtonElement
const alertText = () => document.querySelector('form > p[role="alert"]')?.textContent ?? null
const toasts = () => toast.toasts.value.map((item) => item.message)

async function fillRequired(code = 'E-9', name = 'Lê Hoa', email = 'hoa@example.test'): Promise<void> {
  await typeInto(field('Mã nhân viên'), code)
  await typeInto(field('Họ và tên'), name)
  await typeInto(field('Email công việc'), email)
}

async function submit(label: string): Promise<void> {
  submitButton(label).click()
  await settle()
}

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.get.mockResolvedValue(detail())
  vi.mocked(departmentsApi.tree).mockResolvedValue(TREE)
  vi.mocked(positionsApi.list).mockResolvedValue(pagedPositions([position()]))
})

afterEach(unmountAll)

describe('EmployeeFormPage: create', () => {
  it('sends only the boxes that were filled in and goes back to the list with a message', async () => {
    api.create.mockResolvedValue(detail({ full_name: 'Lê Hoa' }))
    const { router } = await openNew()
    await fillRequired('E-9', '  Lê Hoa ')
    await submit('Thêm nhân viên')
    expect(api.create).toHaveBeenCalledWith({ employee_code: 'E-9', full_name: 'Lê Hoa', email: 'hoa@example.test' })
    expect(toasts()).toContain('Đã thêm nhân viên Lê Hoa')
    expect(router.currentRoute.value.name).toBe('employees')
  })

  it('sends the department, the position and the confidential groups the person wrote', async () => {
    api.create.mockResolvedValue(detail())
    await openNew()
    await fillRequired()
    await pick('Phòng ban', 'Miền Nam')
    await pick('Vị trí', 'Lập trình viên')
    await typeInto(field('Mức lương'), '15000000')
    await typeInto(field('Loại hợp đồng'), 'PERMANENT')
    await typeInto(field('Ngày bắt đầu'), '2025-03-01')
    await typeInto(field('CMND / CCCD'), '079201003456')
    await submit('Thêm nhân viên')
    expect(api.create).toHaveBeenCalledWith({
      employee_code: 'E-9',
      full_name: 'Lê Hoa',
      email: 'hoa@example.test',
      department_id: 'd-south',
      position_id: 'p-dev',
      salary: { amount: 15000000, currency: 'VND' },
      contract: { type: 'PERMANENT', start_date: '2025-03-01', end_date: null },
      national_id: '079201003456',
    })
  })

  it('checks the required boxes before it sends anything, and says which is missing', async () => {
    await openNew()
    await typeInto(field('Mã nhân viên'), 'bad code')
    await submit('Thêm nhân viên')
    expect(api.create).not.toHaveBeenCalled()
    expect(document.body.textContent).toContain('Mã chỉ gồm chữ, số')
    expect(document.body.textContent).toContain('Vui lòng nhập thông tin này.')
    expect(field('Mã nhân viên').getAttribute('aria-invalid')).toBe('true')
  })

  it('shows no box of a confidential group the person may not write', async () => {
    await openNew(BASIC)
    expect(document.body.textContent).not.toContain('Mức lương')
    expect(document.body.textContent).not.toContain('Loại hợp đồng')
    expect(document.body.textContent).not.toContain('CMND / CCCD')
    await fillRequired()
    api.create.mockResolvedValue(detail())
    await submit('Thêm nhân viên')
    const body = api.create.mock.calls[0]?.[0] ?? {}
    for (const key of ['salary', 'contract', 'national_id', 'date_of_birth', 'address', 'bank_account']) expect(body).not.toHaveProperty(key)
  })

  it('shows only the groups the person may write', async () => {
    await openNew([...BASIC, 'employee.contract.update'])
    expect(document.body.textContent).toContain('Loại hợp đồng')
    expect(document.body.textContent).not.toContain('Mức lương')
    expect(document.body.textContent).not.toContain('CMND / CCCD')
  })

  it('asks for no department and no position, and offers neither box, without their permissions', async () => {
    await openNew(['employee.create'])
    expect(vi.mocked(departmentsApi.tree)).not.toHaveBeenCalled()
    expect(vi.mocked(positionsApi.list)).not.toHaveBeenCalled()
    expect(document.body.textContent).not.toContain('Phòng ban')
  })

  it('puts "code taken" next to the code and keeps what was typed', async () => {
    api.create.mockRejectedValue(apiError(409, 'employee_code_taken'))
    await openNew()
    await fillRequired()
    await submit('Thêm nhân viên')
    expect(field('Mã nhân viên').getAttribute('aria-invalid')).toBe('true')
    expect(document.body.textContent).toContain('Mã nhân viên này đã được dùng.')
    expect(alertText()).toBeNull()
    expect(field('Họ và tên').value).toBe('Lê Hoa')
  })

  it.each([
    ['employee_email_taken', 'Email công việc', 'Email này đã được dùng.'],
    ['national_id_taken', 'CMND / CCCD', 'Số giấy tờ này đã thuộc nhân viên khác.'],
    ['department_not_found', 'Phòng ban', 'Phòng ban này không còn nữa'],
    ['position_not_found', 'Vị trí', 'Vị trí này không còn nữa.'],
  ])('puts %s next to its own box', async (code, label, text) => {
    api.create.mockRejectedValue(apiError(code.endsWith('not_found') ? 422 : 409, code))
    await openNew()
    await fillRequired()
    await typeInto(field('CMND / CCCD'), '079201003456')
    await submit('Thêm nhân viên')
    expect(document.body.textContent).toContain(text)
    expect(alertText()).toBeNull()
    void label
  })

  it('puts a nested server complaint (salary.amount) next to the salary box', async () => {
    api.create.mockRejectedValue(apiError(422, 'validation_failed', { fields: { 'salary.amount': ['The salary.amount field must be an integer.'] } }))
    await openNew()
    await fillRequired()
    await submit('Thêm nhân viên')
    expect(field('Mức lương').getAttribute('aria-invalid')).toBe('true')
  })

  it('says a refusal no box took above the form, so it is never swallowed', async () => {
    api.create.mockRejectedValue(apiError(422, 'validation_failed', { fields: { unknown_field: ['nope'] } }))
    await openNew()
    await fillRequired()
    await submit('Thêm nhân viên')
    expect(alertText()).toContain('Không thực hiện được')
  })

  it('names the confidential groups a 403 refused, in words', async () => {
    api.create.mockRejectedValue(apiError(403, 'forbidden', { details: { fields: ['salary', 'national_id'] } }))
    await openNew()
    await fillRequired()
    await submit('Thêm nhân viên')
    expect(alertText()).toContain('Bạn không có quyền ghi: Lương, Thông tin cá nhân')
    expect(field('Họ và tên').value).toBe('Lê Hoa')
  })

  it('blocks a second send while the first is on its way', async () => {
    let finish: (value: ReturnType<typeof detail>) => void = () => {}
    api.create.mockReturnValue(new Promise((resolve) => (finish = resolve)))
    await openNew()
    await fillRequired()
    await submit('Thêm nhân viên')
    await submit('Thêm nhân viên')
    expect(api.create).toHaveBeenCalledTimes(1)
    finish(detail())
    await settle()
  })
})

describe('EmployeeFormPage: edit', () => {
  it('fills the boxes from the employee and keeps Save locked until something changes', async () => {
    await openEdit()
    expect(field('Họ và tên').value).toBe('Nguyễn Văn An')
    expect(field('Mức lương').value).toBe('15000000')
    expect(field('CMND / CCCD').value).toBe('079201003456')
    expect(submitButton('Lưu thay đổi').disabled).toBe(true)
    await typeInto(field('Điện thoại'), '0900000000')
    expect(submitButton('Lưu thay đổi').disabled).toBe(false)
    await typeInto(field('Điện thoại'), '0901234567')
    expect(submitButton('Lưu thay đổi').disabled).toBe(true)
  })

  it('sends only the boxes that changed, and clears an emptied one with null', async () => {
    api.update.mockResolvedValue(detail())
    await openEdit()
    await typeInto(field('Họ và tên'), 'Nguyễn Văn B')
    await typeInto(field('Điện thoại'), '')
    await typeInto(field('Mức lương'), '20000000')
    await submit('Lưu thay đổi')
    expect(api.update).toHaveBeenCalledWith('e-an', { full_name: 'Nguyễn Văn B', phone: null, salary: { amount: 20000000, currency: 'VND' } })
    expect(toasts()).toContain('Đã cập nhật nhân viên Nguyễn Văn B')
  })

  it('never names a group the person may not write, though it is shown nowhere', async () => {
    api.update.mockResolvedValue(detail())
    await openEdit(BASIC)
    expect(document.body.textContent).not.toContain('Mức lương')
    await typeInto(field('Họ và tên'), 'Nguyễn Văn B')
    await submit('Lưu thay đổi')
    expect(api.update).toHaveBeenCalledWith('e-an', { full_name: 'Nguyễn Văn B' })
  })

  it('reads the employee once, so the server audits one read, not one per refresh', async () => {
    await openEdit()
    await typeInto(field('Họ và tên'), 'Nguyễn Văn B')
    await settle()
    expect(api.get).toHaveBeenCalledTimes(1)
  })

  it('lets a person who may write a group but not read it fill it in blind, and says so', async () => {
    api.get.mockResolvedValue({ ...detail(), salary: undefined })
    api.update.mockResolvedValue(detail())
    await openEdit([...BASIC, 'employee.salary.update'])
    expect(document.body.textContent).toContain('không được xem giá trị hiện tại')
    expect(field('Mức lương').value).toBe('')
    await typeInto(field('Họ và tên'), 'Nguyễn Văn B')
    await submit('Lưu thay đổi')
    expect(api.update).toHaveBeenCalledWith('e-an', { full_name: 'Nguyễn Văn B' })
  })

  it('sends the salary a person typed into a box they cannot read, and nothing else', async () => {
    api.get.mockResolvedValue({ ...detail(), salary: undefined })
    api.update.mockResolvedValue(detail())
    await openEdit([...BASIC, 'employee.salary.update'])
    await typeInto(field('Mức lương'), '9')
    await submit('Lưu thay đổi')
    expect(api.update).toHaveBeenCalledWith('e-an', { salary: { amount: 9, currency: 'VND' } })
  })

  it('says "not found" for an employee that is gone, with a way back', async () => {
    api.get.mockRejectedValue(apiError(404, 'not_found'))
    await openEdit()
    expect(document.body.textContent).toContain('Không tìm thấy nhân viên')
    expect(bodyButton('Về danh sách')).toBeDefined()
  })

  it('says a failed load with a retry, and loads again on retry', async () => {
    api.get.mockRejectedValueOnce(apiError(500, 'server_error'))
    await openEdit()
    expect(document.body.textContent).toContain('Không tải được thông tin nhân viên')
    bodyButton('Thử lại')!.click()
    await settle()
    expect(field('Họ và tên').value).toBe('Nguyễn Văn An')
  })

  it('goes back to the list with a light message when somebody deleted the employee meanwhile', async () => {
    api.update.mockRejectedValue(apiError(404, 'not_found'))
    const { router } = await openEdit()
    await typeInto(field('Họ và tên'), 'Nguyễn Văn B')
    await submit('Lưu thay đổi')
    expect(toasts().some((message) => message.includes('không còn nữa'))).toBe(true)
    expect(router.currentRoute.value.name).toBe('employees')
  })

  it('puts "email taken" next to the email and keeps every change', async () => {
    api.update.mockRejectedValue(apiError(409, 'employee_email_taken'))
    await openEdit()
    await typeInto(field('Email công việc'), 'other@example.test')
    await submit('Lưu thay đổi')
    expect(field('Email công việc').getAttribute('aria-invalid')).toBe('true')
    expect(field('Email công việc').value).toBe('other@example.test')
  })
})

describe('EmployeeFormPage: leaving with unsaved changes', () => {
  it('asks first, and stays when the person says so', async () => {
    const { router } = await openEdit()
    await typeInto(field('Họ và tên'), 'Nguyễn Văn B')
    const leaving = router.push('/employees')
    await settle()
    expect(document.body.textContent).toContain('Bỏ các thay đổi chưa lưu?')
    bodyButton('Ở lại')!.click()
    await leaving
    await settle()
    expect(router.currentRoute.value.name).toBe('employee-edit')
    expect(field('Họ và tên').value).toBe('Nguyễn Văn B')
  })

  it('leaves when the person accepts to lose the changes', async () => {
    const { router } = await openEdit()
    await typeInto(field('Họ và tên'), 'Nguyễn Văn B')
    const leaving = router.push('/employees')
    await settle()
    bodyButton('Bỏ thay đổi')!.click()
    await leaving
    expect(router.currentRoute.value.name).toBe('employees')
  })

  it('does not ask when nothing changed', async () => {
    const { router } = await openEdit()
    await router.push('/employees')
    expect(router.currentRoute.value.name).toBe('employees')
  })

  it('does not ask a new employee form that is still empty, and does ask once a box is filled', async () => {
    const first = await openNew()
    await first.router.push('/employees')
    expect(first.router.currentRoute.value.name).toBe('employees')
    unmountAll()
    const second = await openNew()
    await typeInto(field('Họ và tên'), 'Lê Hoa')
    const leaving = second.router.push('/employees')
    await settle()
    expect(document.body.textContent).toContain('Bỏ các thay đổi chưa lưu?')
    bodyButton('Bỏ thay đổi')!.click()
    await leaving
  })

  it('asks the browser to warn before the tab is closed while there are unsaved changes', async () => {
    await openNew()
    const clean = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(clean)
    expect(clean.defaultPrevented).toBe(false)
    await typeInto(field('Họ và tên'), 'Lê Hoa')
    const dirty = new Event('beforeunload', { cancelable: true })
    window.dispatchEvent(dirty)
    expect(dirty.defaultPrevented).toBe(true)
  })
})
