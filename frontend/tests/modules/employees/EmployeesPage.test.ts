import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import EmployeesPage from '@/modules/employees/pages/EmployeesPage.vue'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import { departmentsApi } from '@/modules/organization/services/departmentsApi'
import { positionsApi } from '@/modules/organization/services/positionsApi'
import { useToast } from '@/composables/useToast'
import { ApiError } from '@/services/http'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { field, optionTexts, pagedPositions, pick, position, TREE, typeInto } from '../../support/organization'
import { detail, employee, pagedEmployees } from '../../support/employees'

vi.mock('@/modules/employees/services/employeesApi', () => ({ employeesApi: { list: vi.fn(), get: vi.fn(), create: vi.fn(), update: vi.fn(), changeStatus: vi.fn(), remove: vi.fn() } }))
vi.mock('@/modules/organization/services/departmentsApi', () => ({ departmentsApi: { tree: vi.fn() } }))
vi.mock('@/modules/organization/services/positionsApi', () => ({ positionsApi: { list: vi.fn() } }))

const api = vi.mocked(employeesApi)
const departments = vi.mocked(departmentsApi)
const positions = vi.mocked(positionsApi)
const Stub = { render: () => null }
const routes = [
  { path: '/employees', name: 'employees', component: EmployeesPage, meta: { titleKey: 'employees.title' } },
  { path: '/employees/new', name: 'employee-new', component: Stub },
  { path: '/employees/:id/edit', name: 'employee-edit', component: Stub },
]
const open = (permissions: string[] = ['employee.view', 'department.view', 'position.view'], path = '/employees') => mountPage(routes, path, permissions)

const NBSP = String.fromCharCode(160)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const apiError = (status: number, code: string) => new ApiError({ status, code, message: code })
const VIEW = ['employee.view', 'department.view', 'position.view']
const AN = employee()
const BINH = employee({ id: 'e-binh', employee_code: 'E-0002', full_name: 'Trần Thị Bình', email: null, status: 'LEAVE', department_id: 'd-hn', position_id: null, joined_date: null })

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.list.mockResolvedValue(pagedEmployees([AN, BINH]))
  departments.tree.mockResolvedValue(TREE)
  positions.list.mockResolvedValue(pagedPositions([position()]))
})

afterEach(unmountAll)

describe('EmployeesPage: the list', () => {
  it('lists the employees with code, name, email, department, position, status and joined date', async () => {
    const { wrapper } = await open()
    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(2)
    expect(rows[0]?.text()).toContain('E-0001')
    expect(rows[0]?.text()).toContain('Nguyễn Văn An')
    expect(rows[0]?.text()).toContain('an@example.test')
    expect(rows[0]?.text()).toContain('Kinh doanh')
    expect(rows[0]?.text()).toContain('Lập trình viên')
    expect(rows[0]?.text()).toContain('Đang hoạt động')
    expect(rows[0]?.text()).toMatch(/2025/)
    expect(rows[1]?.text()).toContain('Nghỉ phép')
    expect(rows[1]?.text()).toContain('Chi nhánh Hà Nội')
  })

  it('shows a dash for what an employee has not got, and for a name the person may not look up', async () => {
    const { wrapper } = await open()
    const cells = wrapper.findAll('tbody tr')[1]!.findAll('td')
    expect(cells.some((cell) => cell.text() === '—')).toBe(true)
    unmountAll()
    const second = await open(['employee.view'])
    expect(second.wrapper.findAll('tbody tr')[0]?.text()).not.toContain('Kinh doanh')
  })

  it('asks the API for the page, size, sort and filters of the address, and sorts by name by default', async () => {
    await open(undefined, '/employees?page=2&per_page=50&sort=-joined_date&filter[q]=an&filter[status]=LEAVE&filter[department_id]=d-hn&filter[position_id]=p-dev')
    expect(api.list).toHaveBeenCalledWith({
      page: 2,
      per_page: 50,
      sort: '-joined_date',
      'filter[q]': 'an',
      'filter[status]': 'LEAVE',
      'filter[department_id]': 'd-hn',
      'filter[position_id]': 'p-dev',
    })
    api.list.mockClear()
    unmountAll()
    await open()
    expect(api.list).toHaveBeenCalledWith({ page: 1, per_page: 20, sort: 'full_name' })
  })

  it('ignores a sort and a filter the API does not know, instead of sending them', async () => {
    await open(undefined, '/employees?sort=salary&filter[salary]=1')
    expect(api.list).toHaveBeenCalledWith({ page: 1, per_page: 20, sort: 'full_name' })
  })

  it('puts a click on a sortable header into the address', async () => {
    const { wrapper, router } = await open()
    await wrapper.findAll('th button').find((button) => button.text().includes('Ngày vào làm'))!.trigger('click')
    await settle()
    expect(router.currentRoute.value.query.sort).toBe('joined_date')
    expect(api.list).toHaveBeenLastCalledWith({ page: 1, per_page: 20, sort: 'joined_date' })
  })

  it('pages the list and keeps the page in the address', async () => {
    api.list.mockResolvedValue(pagedEmployees([AN], { total: 45, per_page: 20 }))
    const { wrapper, router } = await open()
    await wrapper.get('button[aria-label="Trang sau"]').trigger('click')
    await settle()
    expect(router.currentRoute.value.query.page).toBe('2')
  })

  it('shows an error with a retry, an empty state, and an empty state that says the filter is the reason', async () => {
    api.list.mockRejectedValue(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được danh sách nhân viên')
    api.list.mockResolvedValue(pagedEmployees([]))
    await wrapper.findAll('button').find((button) => button.text() === 'Thử lại')!.trigger('click')
    await settle()
    expect(wrapper.text()).toContain('Chưa có nhân viên nào')
    unmountAll()
    const filtered = await open(undefined, '/employees?filter[q]=zzz')
    expect(filtered.wrapper.text()).toContain('Không có nhân viên khớp')
  })
})

describe('EmployeesPage: search and filters', () => {
  describe('over time', () => {
    beforeEach(() => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] }))
    afterEach(() => vi.useRealTimers())

    it('waits for a pause, writes the text to the address as filter[q] and asks the API once', async () => {
      const { wrapper, router } = await open()
      await wrapper.get('input[type="search"]').setValue('  binh ')
      expect(api.list).toHaveBeenCalledTimes(1)
      await vi.advanceTimersByTimeAsync(350)
      await settle()
      expect(router.currentRoute.value.query['filter[q]']).toBe('binh')
      expect(api.list).toHaveBeenLastCalledWith({ page: 1, per_page: 20, sort: 'full_name', 'filter[q]': 'binh' })
    })
  })

  it('fills the box from the address after a reload', async () => {
    const { wrapper } = await open(undefined, '/employees?filter[q]=binh')
    expect((wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('binh')
  })

  it('writes the status, the department and the position to the address and starts again from page 1', async () => {
    const { router } = await open(undefined, '/employees?page=3')
    await pick('Trạng thái', 'Nghỉ phép')
    expect(router.currentRoute.value.query['filter[status]']).toBe('LEAVE')
    expect(router.currentRoute.value.query.page).toBeUndefined()
    await pick('Phòng ban', 'Miền Nam')
    expect(router.currentRoute.value.query['filter[department_id]']).toBe('d-south')
    await pick('Vị trí', 'Lập trình viên')
    expect(router.currentRoute.value.query['filter[position_id]']).toBe('p-dev')
    await pick('Trạng thái', 'Tất cả trạng thái')
    expect(router.currentRoute.value.query['filter[status]']).toBeUndefined()
  })

  it('offers every status, and the departments of the tree in reading order with the nested ones indented', async () => {
    await open()
    field('Trạng thái').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await settle()
    expect(optionTexts()).toEqual(['Tất cả trạng thái', 'Đang hoạt động', 'Nghỉ phép', 'Đã nghỉ việc'])
    document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    unmountAll()
    await open()
    field('Phòng ban').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await settle()
    const raw = [...document.querySelectorAll('[role="option"]')].map((item) => (item.textContent ?? '').replaceAll(NBSP, '_'))
    expect(raw).toEqual([
      'Tất cả phòng ban',
      'Trụ sở (HQ)',
      '__Kinh doanh (SALES)',
      '____Miền Nam (SOUTH)',
      '__Nhân sự (HR)',
      'Chi nhánh Hà Nội (HN)',
    ])
  })
})

describe('EmployeesPage: what the person may see', () => {
  it('asks for no department and no position, and offers neither filter, without their permissions', async () => {
    const { wrapper } = await open(['employee.view'])
    expect(departments.tree).not.toHaveBeenCalled()
    expect(positions.list).not.toHaveBeenCalled()
    expect(wrapper.findAll('label').map((label) => label.text())).not.toContain('Phòng ban')
    expect(wrapper.findAll('label').map((label) => label.text())).not.toContain('Vị trí')
    expect(wrapper.findAll('label').map((label) => label.text())).toContain('Trạng thái')
  })

  it('asks for the departments and positions when the person may view them', async () => {
    await open()
    expect(departments.tree).toHaveBeenCalledTimes(1)
    expect(positions.list).toHaveBeenCalledWith({ page: 1, per_page: 100, sort: 'name' })
  })

  it('never reads or shows a confidential field in the list', async () => {
    api.list.mockResolvedValue(pagedEmployees([{ ...AN, salary: { amount: 1, currency: 'VND' }, national_id: '079201003456' } as never]))
    const { wrapper } = await open()
    expect(wrapper.text()).not.toContain('079201003456')
  })
})

// Opens the "..." menu of an employee's row and chooses an action (the menu is teleported to the body).
async function more(wrapper: { get: (selector: string) => { trigger: (event: string, init?: object) => Promise<void> } }, name: string, action: string): Promise<void> {
  await wrapper.get(`button[aria-label="Thao tác khác với nhân viên ${name}"]`).trigger('keydown', { key: 'Enter' })
  await new Promise((resolve) => setTimeout(resolve, 0))
  const item = [...document.querySelectorAll<HTMLElement>('[role="menuitem"]')].find((entry) => entry.textContent?.trim() === action)
  if (item === undefined) throw new Error(`No action "${action}"`)
  item.click()
  await new Promise((resolve) => setTimeout(resolve, 0))
  await settle()
}
const menuTexts = (): string[] => [...document.querySelectorAll('[role="menuitem"]')].map((item) => item.textContent?.trim() ?? '')

describe('EmployeesPage: create and reset', () => {
  it('offers "Thêm nhân viên" only with employee.create, and opens the form', async () => {
    const plain = await open(VIEW)
    expect(plain.wrapper.text()).not.toContain('Thêm nhân viên')
    unmountAll()
    const { wrapper, router } = await open([...VIEW, 'employee.create'])
    await wrapper.findAll('button').find((button) => button.text() === 'Thêm nhân viên')!.trigger('click')
    await settle()
    expect(router.currentRoute.value.name).toBe('employee-new')
  })

  it('offers "Đặt lại" only while a filter is on, and it clears the search, the filters, the sort and the page together', async () => {
    const clean = await open(VIEW)
    expect(clean.wrapper.text()).not.toContain('Đặt lại')
    unmountAll()
    const { wrapper, router } = await open(VIEW, '/employees?page=3&sort=-joined_date&filter[q]=an&filter[status]=LEAVE')
    expect((wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('an')
    await wrapper.findAll('button').find((button) => button.text() === 'Đặt lại')!.trigger('click')
    await settle()
    expect(router.currentRoute.value.query).toEqual({})
    expect((wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('')
    expect(api.list).toHaveBeenLastCalledWith({ page: 1, per_page: 20, sort: 'full_name' })
    expect(wrapper.text()).not.toContain('Đặt lại')
  })
})

describe('EmployeesPage: what the person may do on a row', () => {
  it('offers only the eye to someone who may only view', async () => {
    const { wrapper } = await open(VIEW)
    expect(wrapper.find('button[aria-label="Xem nhân viên Nguyễn Văn An"]').exists()).toBe(true)
    expect(wrapper.find('button[aria-label="Sửa nhân viên Nguyễn Văn An"]').exists()).toBe(false)
    expect(wrapper.find('button[aria-label="Thao tác khác với nhân viên Nguyễn Văn An"]').exists()).toBe(false)
  })

  it('offers each action in the menu with its own permission', async () => {
    const updating = await open([...VIEW, 'employee.update'])
    await updating.wrapper.get('button[aria-label="Thao tác khác với nhân viên Nguyễn Văn An"]').trigger('keydown', { key: 'Enter' })
    await settle()
    expect(menuTexts()).toEqual(['Đổi trạng thái'])
    unmountAll()
    const deleting = await open([...VIEW, 'employee.delete'])
    expect(deleting.wrapper.find('button[aria-label="Sửa nhân viên Nguyễn Văn An"]').exists()).toBe(false)
    await deleting.wrapper.get('button[aria-label="Thao tác khác với nhân viên Nguyễn Văn An"]').trigger('keydown', { key: 'Enter' })
    await settle()
    expect(menuTexts()).toEqual(['Xoá nhân viên'])
  })

  it('opens the edit form of the row', async () => {
    const { wrapper, router } = await open([...VIEW, 'employee.update'])
    await wrapper.get('button[aria-label="Sửa nhân viên Nguyễn Văn An"]').trigger('click')
    await settle()
    expect(router.currentRoute.value.name).toBe('employee-edit')
    expect(router.currentRoute.value.params.id).toBe('e-an')
  })
})

describe('EmployeesPage: the quick look', () => {
  const look = async (permissions: string[]) => {
    const page = await open(permissions)
    await page.wrapper.get('button[aria-label="Xem nhân viên Nguyễn Văn An"]').trigger('click')
    await settle()
    return page
  }

  it('shows the row, and asks the server for nothing more, to someone who may see no confidential field', async () => {
    await look(VIEW)
    expect(api.get).not.toHaveBeenCalled()
    expect(document.body.textContent).toContain('an@example.test')
    expect(document.body.textContent).toContain('Kinh doanh')
    expect(document.querySelector('[role="dialog"]')?.textContent).not.toContain('Lương')
    expect(document.querySelector('[role="dialog"]')?.textContent).not.toContain('Hợp đồng')
    expect(document.querySelector('[role="dialog"]')?.textContent).not.toContain('Thông tin cá nhân')
  })

  it('reads the employee once for someone who may see a confidential group, and shows that group', async () => {
    api.get.mockResolvedValue({ ...detail(), contract: undefined, national_id: undefined, date_of_birth: undefined, address: undefined, bank_account: undefined })
    await look([...VIEW, 'employee.salary.view'])
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(api.get).toHaveBeenCalledWith('e-an')
    expect(document.body.textContent).toContain('15.000.000 VND')
    expect(document.querySelector('[role="dialog"]')?.textContent).not.toContain('Hợp đồng')
    expect(document.body.textContent).not.toContain('079201003456')
  })

  it('shows every group the answer carries and a dash for what is recorded as nothing', async () => {
    api.get.mockResolvedValue(detail({ contract: null, address: null }))
    await look([...VIEW, 'employee.salary.view', 'employee.contract.view', 'employee.personal_data.view'])
    expect(document.body.textContent).toContain('079201003456')
    expect(document.body.textContent).toContain('9704221234567890')
    expect(document.querySelector('[role="dialog"]')?.textContent).toContain('Hợp đồng')
  })

  it('still shows the row, with a message, when the read fails', async () => {
    api.get.mockRejectedValue(apiError(500, 'server_error'))
    await look([...VIEW, 'employee.salary.view'])
    expect(document.body.textContent).toContain('Không tải được thông tin nhân viên')
    expect(document.body.textContent).toContain('an@example.test')
  })

  it('offers the edit button only with employee.update, and it opens the form', async () => {
    await look(VIEW)
    expect(bodyButton('Sửa')).toBeUndefined()
    unmountAll()
    const { router } = await look([...VIEW, 'employee.update'])
    bodyButton('Sửa')!.click()
    await settle()
    expect(router.currentRoute.value.name).toBe('employee-edit')
  })
})

describe('EmployeesPage: delete', () => {
  const ask = async (permissions = [...VIEW, 'employee.delete']) => {
    const page = await open(permissions)
    await more(page.wrapper, 'Nguyễn Văn An', 'Xoá nhân viên')
    return page
  }

  it('asks first, naming the employee, and does nothing when the person says no', async () => {
    await ask()
    expect(document.body.textContent).toContain('Xoá nhân viên Nguyễn Văn An?')
    bodyButton('Huỷ')!.click()
    await settle()
    expect(api.remove).not.toHaveBeenCalled()
  })

  it('deletes, says so with the name, and reads the list again', async () => {
    api.remove.mockResolvedValue(undefined)
    await ask()
    api.list.mockClear()
    bodyButton('Xoá nhân viên')!.click()
    await settle()
    expect(api.remove).toHaveBeenCalledWith('e-an')
    expect(toasts()).toContain('Đã xoá nhân viên Nguyễn Văn An')
    expect(api.list).toHaveBeenCalled()
  })

  it('explains that a linked member stops the delete, in words', async () => {
    api.remove.mockRejectedValue(apiError(409, 'employee_linked_to_member'))
    await ask()
    bodyButton('Xoá nhân viên')!.click()
    await settle()
    expect(toasts().some((message) => message.includes('đang liên kết với nhân viên này'))).toBe(true)
  })

  it('treats "already gone" as news, not as an error, and catches the list up', async () => {
    api.remove.mockRejectedValue(apiError(404, 'not_found'))
    await ask()
    api.list.mockClear()
    bodyButton('Xoá nhân viên')!.click()
    await settle()
    expect(toasts().some((message) => message.includes('không còn nữa'))).toBe(true)
    expect(api.list).toHaveBeenCalled()
  })
})

describe('EmployeesPage: change the status', () => {
  const openStatus = async (target = AN, name = 'Nguyễn Văn An') => {
    api.list.mockResolvedValue(pagedEmployees([target]))
    const page = await open([...VIEW, 'employee.update'])
    await more(page.wrapper, name, 'Đổi trạng thái')
    return page
  }
  const statusDialog = () => document.querySelector('[role="dialog"]') as HTMLElement
  const send = () => [...statusDialog().querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Đổi trạng thái') as HTMLButtonElement

  it('starts on the current status with the button locked, and sends nothing until it differs', async () => {
    await openStatus()
    expect(statusDialog().textContent).toContain('Đổi trạng thái của Nguyễn Văn An')
    expect(send().disabled).toBe(true)
    send().click()
    await settle()
    expect(api.changeStatus).not.toHaveBeenCalled()
  })

  it('sends nothing when the form itself is submitted with the status unchanged, though the button is locked', async () => {
    await openStatus()
    statusDialog().querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await settle()
    expect(api.changeStatus).not.toHaveBeenCalled()
  })

  it('warns, before it is sent, that leaving suspends the linked member and revokes their tokens', async () => {
    await openStatus()
    await pick('Trạng thái mới', 'Đã nghỉ việc')
    expect(statusDialog().textContent).toContain('tạm khoá thành viên đang liên kết')
    expect(statusDialog().textContent).toContain('thu hồi các token tích hợp')
    expect(send().disabled).toBe(false)
  })

  it('does not warn about leaving when the change is to leave of absence', async () => {
    await openStatus()
    await pick('Trạng thái mới', 'Nghỉ phép')
    expect(statusDialog().textContent).not.toContain('tạm khoá thành viên')
  })

  it('sends the status with the reason, trimmed, and says it was done', async () => {
    api.changeStatus.mockResolvedValue(detail({ status: 'TERMINATED' }))
    await openStatus()
    await pick('Trạng thái mới', 'Đã nghỉ việc')
    await typeInto(field('Lý do'), '  Nghỉ việc theo đơn ')
    send().click()
    await settle()
    expect(api.changeStatus).toHaveBeenCalledWith('e-an', 'TERMINATED', 'Nghỉ việc theo đơn')
    expect(toasts()).toContain('Đã chuyển Nguyễn Văn An sang "Đã nghỉ việc"')
    expect(document.querySelector('[role="dialog"]')).toBeNull()
  })

  it('sends no reason when the box is empty', async () => {
    api.changeStatus.mockResolvedValue(detail({ status: 'LEAVE' }))
    await openStatus()
    await pick('Trạng thái mới', 'Nghỉ phép')
    send().click()
    await settle()
    expect(api.changeStatus).toHaveBeenCalledWith('e-an', 'LEAVE', null)
  })

  it('says that coming back reopens a member who was suspended for leaving', async () => {
    await openStatus(employee({ status: 'TERMINATED' }))
    await pick('Trạng thái mới', 'Đang hoạt động')
    expect(statusDialog().textContent).toContain('mở lại thành viên đã bị tạm khoá vì nghỉ việc')
  })

  it('refuses a reason over 500 characters before it is sent', async () => {
    await openStatus()
    await pick('Trạng thái mới', 'Nghỉ phép')
    await typeInto(field('Lý do'), 'x'.repeat(501))
    send().click()
    await settle()
    expect(api.changeStatus).not.toHaveBeenCalled()
    expect(statusDialog().textContent).toContain('Lý do tối đa 500 ký tự.')
  })

  it.each([
    ['owner_cannot_be_offboarded', 'là chủ sở hữu workspace'],
    ['employee_status_conflict', 'liên kết hoặc gỡ liên kết cùng lúc'],
  ])('explains %s inside the dialog and keeps it open', async (code, text) => {
    api.changeStatus.mockRejectedValue(apiError(409, code))
    await openStatus()
    await pick('Trạng thái mới', 'Đã nghỉ việc')
    send().click()
    await settle()
    expect(statusDialog().querySelector('form > p[role="alert"]')?.textContent).toContain(text)
  })

  it('closes with a light message, and catches the list up, when the employee is gone', async () => {
    api.changeStatus.mockRejectedValue(apiError(404, 'not_found'))
    await openStatus()
    await pick('Trạng thái mới', 'Nghỉ phép')
    api.list.mockClear()
    send().click()
    await settle()
    expect(document.querySelector('[role="dialog"]')).toBeNull()
    expect(toasts().some((message) => message.includes('không còn nữa'))).toBe(true)
    expect(api.list).toHaveBeenCalled()
  })
})
