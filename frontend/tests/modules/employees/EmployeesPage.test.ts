import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import EmployeesPage from '@/modules/employees/pages/EmployeesPage.vue'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import { departmentsApi } from '@/modules/organization/services/departmentsApi'
import { positionsApi } from '@/modules/organization/services/positionsApi'
import { ApiError } from '@/services/http'
import { mountPage, settle, unmountAll } from '../../support/mountPage'
import { field, optionTexts, pagedPositions, pick, position, TREE } from '../../support/organization'
import { employee, pagedEmployees } from '../../support/employees'

vi.mock('@/modules/employees/services/employeesApi', () => ({ employeesApi: { list: vi.fn() } }))
vi.mock('@/modules/organization/services/departmentsApi', () => ({ departmentsApi: { tree: vi.fn() } }))
vi.mock('@/modules/organization/services/positionsApi', () => ({ positionsApi: { list: vi.fn() } }))

const api = vi.mocked(employeesApi)
const departments = vi.mocked(departmentsApi)
const positions = vi.mocked(positionsApi)
const routes = [{ path: '/employees', name: 'employees', component: EmployeesPage, meta: { titleKey: 'employees.title' } }]
const open = (permissions: string[] = ['employee.view', 'department.view', 'position.view'], path = '/employees') => mountPage(routes, path, permissions)

const NBSP = String.fromCharCode(160)
const AN = employee()
const BINH = employee({ id: 'e-binh', employee_code: 'E-0002', full_name: 'Trần Thị Bình', email: null, status: 'LEAVE', department_id: 'd-hn', position_id: null, joined_date: null })

beforeEach(() => {
  vi.resetAllMocks()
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
