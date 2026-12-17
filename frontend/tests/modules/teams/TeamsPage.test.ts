import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToast } from '@/composables/useToast'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import { departmentsApi } from '@/modules/organization/services/departmentsApi'
import TeamsPage from '@/modules/teams/pages/TeamsPage.vue'
import { teamsApi } from '@/modules/teams/services/teamsApi'
import { ApiError } from '@/services/http'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { dialog, dialogButton, field, optionTexts, pick, TREE, typeInto } from '../../support/organization'
import { employee, pagedEmployees } from '../../support/employees'
import { member, pagedMembers, pagedTeams, team } from '../../support/teams'

vi.mock('@/modules/teams/services/teamsApi', () => ({ teamsApi: { list: vi.fn(), create: vi.fn(), rename: vi.fn(), remove: vi.fn(), members: vi.fn(), addMember: vi.fn(), removeMember: vi.fn() } }))
vi.mock('@/modules/employees/services/employeesApi', () => ({ employeesApi: { list: vi.fn() } }))
vi.mock('@/modules/organization/services/departmentsApi', () => ({ departmentsApi: { tree: vi.fn() } }))

const api = vi.mocked(teamsApi)
const employees = vi.mocked(employeesApi)
const departments = vi.mocked(departmentsApi)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const routes = [{ path: '/teams', name: 'teams', component: TeamsPage, meta: { titleKey: 'teams.title' } }]
const VIEW = ['team.view', 'department.view']
const open = (permissions: string[] = VIEW, path = '/teams') => mountPage(routes, path, permissions)
const apiError = (status: number, code: string, fields: Record<string, string[]> = {}) => new ApiError({ status, code, message: code, fields })

const BE = team()
const OPS = team({ id: 't-ops', name: 'Vận hành', department_id: 'd-hr' })
const AN = employee()
const BINH = employee({ id: 'e-binh', employee_code: 'E-0002', full_name: 'Trần Thị Bình', email: null })

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.list.mockResolvedValue(pagedTeams([BE, OPS]))
  api.members.mockResolvedValue(pagedMembers([member()]))
  departments.tree.mockResolvedValue(TREE)
  employees.list.mockResolvedValue(pagedEmployees([AN, BINH]))
})

afterEach(unmountAll)

describe('TeamsPage: the list', () => {
  it('lists the teams with the department name and the date', async () => {
    const { wrapper } = await open()
    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(2)
    expect(rows[0]?.text()).toContain('Backend')
    expect(rows[0]?.text()).toContain('Kinh doanh')
    expect(rows[0]?.text()).toMatch(/2026/)
    expect(rows[1]?.text()).toContain('Nhân sự')
  })

  it('shows a dash, and asks for no department, without department.view', async () => {
    const { wrapper } = await open(['team.view'])
    expect(departments.tree).not.toHaveBeenCalled()
    expect(wrapper.findAll('tbody tr')[0]?.text()).not.toContain('Kinh doanh')
    expect(wrapper.findAll('tbody tr')[0]?.text()).toContain('—')
    expect(wrapper.findAll('label').map((label) => label.text())).not.toContain('Phòng ban')
  })

  it('asks the API for the page, size, sort and filters of the address, and sorts by name by default', async () => {
    await open(VIEW, '/teams?page=2&per_page=50&sort=-created_at&filter[name]=Backend&filter[department_id]=d-sales')
    expect(api.list).toHaveBeenCalledWith({ page: 2, per_page: 50, sort: '-created_at', 'filter[name]': 'Backend', 'filter[department_id]': 'd-sales' })
    api.list.mockClear()
    unmountAll()
    await open()
    expect(api.list).toHaveBeenCalledWith({ page: 1, per_page: 20, sort: 'name' })
  })

  it('ignores a sort and a filter the API does not know', async () => {
    await open(VIEW, '/teams?sort=department_id&filter[x]=1')
    expect(api.list).toHaveBeenCalledWith({ page: 1, per_page: 20, sort: 'name' })
  })

  it('puts a click on a sortable header into the address', async () => {
    const { wrapper, router } = await open()
    await wrapper.findAll('th button').find((button) => button.text().includes('Ngày tạo'))!.trigger('click')
    await settle()
    expect(router.currentRoute.value.query.sort).toBe('created_at')
  })

  it('pages the list and keeps the page in the address', async () => {
    api.list.mockResolvedValue(pagedTeams([BE], { total: 45, per_page: 20 }))
    const { wrapper, router } = await open()
    await wrapper.get('button[aria-label="Trang sau"]').trigger('click')
    await settle()
    expect(router.currentRoute.value.query.page).toBe('2')
  })

  it('shows an error with a retry, an empty state, and an empty state that blames the filter', async () => {
    api.list.mockRejectedValue(apiError(500, 'server_error'))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được danh sách nhóm')
    api.list.mockResolvedValue(pagedTeams([]))
    await wrapper.findAll('button').find((button) => button.text() === 'Thử lại')!.trigger('click')
    await settle()
    expect(wrapper.text()).toContain('Chưa có nhóm nào')
    unmountAll()
    const filtered = await open(VIEW, '/teams?filter[name]=zzz')
    expect(filtered.wrapper.text()).toContain('Không có nhóm khớp')
  })
})

describe('TeamsPage: filters', () => {
  it('tells the person the whole name is needed, because the API matches it exactly', async () => {
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Nhập đúng toàn bộ tên')
  })

  describe('over time', () => {
    beforeEach(() => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] }))
    afterEach(() => vi.useRealTimers())

    it('waits for a pause, writes the name to the address and asks the API once', async () => {
      const { wrapper, router } = await open()
      await wrapper.get('input[type="search"]').setValue('  Backend ')
      expect(api.list).toHaveBeenCalledTimes(1)
      await vi.advanceTimersByTimeAsync(350)
      await settle()
      expect(router.currentRoute.value.query['filter[name]']).toBe('Backend')
      expect(api.list).toHaveBeenLastCalledWith({ page: 1, per_page: 20, sort: 'name', 'filter[name]': 'Backend' })
    })
  })

  it('writes the department to the address from page 1', async () => {
    const { router } = await open(VIEW, '/teams?page=3')
    await pick('Phòng ban', 'Miền Nam')
    expect(router.currentRoute.value.query['filter[department_id]']).toBe('d-south')
    expect(router.currentRoute.value.query.page).toBeUndefined()
    await pick('Phòng ban', 'Tất cả phòng ban')
    expect(router.currentRoute.value.query['filter[department_id]']).toBeUndefined()
  })

  it('offers "Đặt lại" only while a filter is on, and it clears the search, the filters, the sort and the page', async () => {
    const clean = await open()
    expect(clean.wrapper.text()).not.toContain('Đặt lại')
    unmountAll()
    const { wrapper, router } = await open(VIEW, '/teams?page=3&sort=-created_at&filter[name]=Backend&filter[department_id]=d-sales')
    expect((wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('Backend')
    await wrapper.findAll('button').find((button) => button.text() === 'Đặt lại')!.trigger('click')
    await settle()
    expect(router.currentRoute.value.query).toEqual({})
    expect((wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('')
  })
})

describe('TeamsPage: what the person may do', () => {
  it('offers the members of a team to anyone who may view, and nothing else', async () => {
    const { wrapper } = await open()
    expect(wrapper.find('button[aria-label="Thành viên của nhóm Backend"]').exists()).toBe(true)
    expect(wrapper.find('button[aria-label="Đổi tên nhóm Backend"]').exists()).toBe(false)
    expect(wrapper.find('button[aria-label="Xoá nhóm Backend"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Tạo nhóm')
  })

  it('offers rename and delete each with its own permission', async () => {
    const { wrapper } = await open([...VIEW, 'team.update'])
    expect(wrapper.find('button[aria-label="Đổi tên nhóm Backend"]').exists()).toBe(true)
    expect(wrapper.find('button[aria-label="Xoá nhóm Backend"]').exists()).toBe(false)
    unmountAll()
    const deleting = await open([...VIEW, 'team.delete'])
    expect(deleting.wrapper.find('button[aria-label="Đổi tên nhóm Backend"]').exists()).toBe(false)
    expect(deleting.wrapper.find('button[aria-label="Xoá nhóm Backend"]').exists()).toBe(true)
  })

  it('offers "Tạo nhóm" only with team.create AND department.view, since a team cannot be made without a department', async () => {
    const withBoth = await open([...VIEW, 'team.create'])
    expect(withBoth.wrapper.text()).toContain('Tạo nhóm')
    unmountAll()
    const noDepartments = await open(['team.view', 'team.create'])
    expect(noDepartments.wrapper.text()).not.toContain('Tạo nhóm')
  })
})

describe('TeamsPage: create', () => {
  const openCreate = async () => {
    const page = await open([...VIEW, 'team.create'])
    await page.wrapper.findAll('button').find((button) => button.text() === 'Tạo nhóm')!.trigger('click')
    await settle()
    return page
  }

  it('sends the trimmed name and the chosen department, and says so with the name', async () => {
    api.create.mockResolvedValue(BE)
    await openCreate()
    await typeInto(field('Tên nhóm'), '  Backend ')
    await pick('Phòng ban', 'Miền Nam')
    dialogButton('Tạo nhóm')!.click()
    await settle()
    expect(api.create).toHaveBeenCalledWith('Backend', 'd-south')
    expect(toasts()).toContain('Đã tạo nhóm Backend')
    expect(dialog()).toBeNull()
  })

  it('lists the departments of the tree, nested ones indented', async () => {
    await openCreate()
    field('Phòng ban').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await settle()
    expect(optionTexts().map((text) => text.replace(/^\s+/, ''))).toEqual(['Trụ sở (HQ)', 'Kinh doanh (SALES)', 'Miền Nam (SOUTH)', 'Nhân sự (HR)', 'Chi nhánh Hà Nội (HN)'])
  })

  it('checks the name and the department before it sends anything', async () => {
    await openCreate()
    dialogButton('Tạo nhóm')!.click()
    await settle()
    expect(api.create).not.toHaveBeenCalled()
    expect(dialog()?.textContent).toContain('Vui lòng nhập tên nhóm.')
    expect(dialog()?.textContent).toContain('Vui lòng chọn phòng ban.')
  })

  it('refuses a name over 255 characters and one with a control character', async () => {
    await openCreate()
    await pick('Phòng ban', 'Miền Nam')
    await typeInto(field('Tên nhóm'), 'x'.repeat(256))
    dialogButton('Tạo nhóm')!.click()
    await settle()
    expect(dialog()?.textContent).toContain('Tên nhóm tối đa 255 ký tự.')
    await typeInto(field('Tên nhóm'), 'a\u0007b')
    dialogButton('Tạo nhóm')!.click()
    await settle()
    expect(dialog()?.textContent).toContain('không được có ký tự điều khiển')
    expect(api.create).not.toHaveBeenCalled()
  })

  it('puts "name taken" next to the name and keeps what was typed', async () => {
    api.create.mockRejectedValue(apiError(409, 'team_name_taken'))
    await openCreate()
    await typeInto(field('Tên nhóm'), 'Backend')
    await pick('Phòng ban', 'Miền Nam')
    dialogButton('Tạo nhóm')!.click()
    await settle()
    expect(field('Tên nhóm').getAttribute('aria-invalid')).toBe('true')
    expect(dialog()?.textContent).toContain('đã có nhóm trùng tên')
    expect(dialog()?.querySelector('form > p[role="alert"]')).toBeNull()
    expect(field('Tên nhóm').value).toBe('Backend')
  })

  it('puts "department gone" next to the department', async () => {
    api.create.mockRejectedValue(apiError(422, 'team_department_not_found'))
    await openCreate()
    await typeInto(field('Tên nhóm'), 'Backend')
    await pick('Phòng ban', 'Miền Nam')
    dialogButton('Tạo nhóm')!.click()
    await settle()
    expect(dialog()?.textContent).toContain('Phòng ban này không còn nữa')
  })

  it('says a refusal no box took inside the dialog', async () => {
    api.create.mockRejectedValue(apiError(422, 'validation_failed', { other: ['x'] }))
    await openCreate()
    await typeInto(field('Tên nhóm'), 'Backend')
    await pick('Phòng ban', 'Miền Nam')
    dialogButton('Tạo nhóm')!.click()
    await settle()
    expect(dialog()?.querySelector('form > p[role="alert"]')?.textContent).toContain('Không thực hiện được')
  })
})

describe('TeamsPage: rename', () => {
  const openRename = async () => {
    const page = await open([...VIEW, 'team.update'])
    await page.wrapper.get('button[aria-label="Đổi tên nhóm Backend"]').trigger('click')
    await settle()
    return page
  }

  it('asks only for the name, because a team stays in its department, and keeps Save locked until it changes', async () => {
    await openRename()
    expect(field('Tên nhóm').value).toBe('Backend')
    expect(dialog()!.textContent).not.toContain('Phòng ban')
    expect(dialogButton('Lưu thay đổi')!.disabled).toBe(true)
    await typeInto(field('Tên nhóm'), 'Platform')
    expect(dialogButton('Lưu thay đổi')!.disabled).toBe(false)
  })

  it('sends the new name alone', async () => {
    api.rename.mockResolvedValue(team({ name: 'Platform' }))
    await openRename()
    await typeInto(field('Tên nhóm'), ' Platform ')
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(api.rename).toHaveBeenCalledWith('t-be', 'Platform')
    expect(toasts()).toContain('Đã đổi tên nhóm thành Platform')
  })

  it('puts "name taken" next to the name', async () => {
    api.rename.mockRejectedValue(apiError(409, 'team_name_taken'))
    await openRename()
    await typeInto(field('Tên nhóm'), 'Vận hành')
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(field('Tên nhóm').getAttribute('aria-invalid')).toBe('true')
  })

  it('closes with a light message, and catches the list up, when somebody deleted the team meanwhile', async () => {
    api.rename.mockRejectedValue(apiError(404, 'not_found'))
    await openRename()
    await typeInto(field('Tên nhóm'), 'Platform')
    api.list.mockClear()
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(dialog()).toBeNull()
    expect(toasts().some((message) => message.includes('không còn nữa'))).toBe(true)
    expect(api.list).toHaveBeenCalled()
  })
})

describe('TeamsPage: delete', () => {
  const ask = async () => {
    const page = await open([...VIEW, 'team.delete'])
    await page.wrapper.get('button[aria-label="Xoá nhóm Backend"]').trigger('click')
    await settle()
    return page
  }

  it('asks first, naming the team, and does nothing when the person says no', async () => {
    await ask()
    expect(document.body.textContent).toContain('Xoá nhóm Backend?')
    bodyButton('Huỷ')!.click()
    await settle()
    expect(api.remove).not.toHaveBeenCalled()
  })

  it('deletes, says so with the name, and reads the list again', async () => {
    api.remove.mockResolvedValue(undefined)
    await ask()
    api.list.mockClear()
    bodyButton('Xoá nhóm')!.click()
    await settle()
    expect(api.remove).toHaveBeenCalledWith('t-be')
    expect(toasts()).toContain('Đã xoá nhóm Backend')
    expect(api.list).toHaveBeenCalled()
  })

  it('explains that a team with people cannot be deleted, in words', async () => {
    api.remove.mockRejectedValue(apiError(409, 'team_has_members'))
    await ask()
    bodyButton('Xoá nhóm')!.click()
    await settle()
    expect(toasts().some((message) => message.includes('Đưa họ ra khỏi nhóm trước khi xoá'))).toBe(true)
  })

  it('treats "already gone" as news, not as an error, and catches the list up', async () => {
    api.remove.mockRejectedValue(apiError(404, 'not_found'))
    await ask()
    api.list.mockClear()
    bodyButton('Xoá nhóm')!.click()
    await settle()
    expect(toasts().some((message) => message.includes('không còn nữa'))).toBe(true)
    expect(api.list).toHaveBeenCalled()
  })
})

describe('TeamsPage: the members of a team', () => {
  const openMembers = async (permissions: string[] = [...VIEW, 'employee.view']) => {
    const page = await open(permissions)
    await page.wrapper.get('button[aria-label="Thành viên của nhóm Backend"]').trigger('click')
    await settle()
    return page
  }

  it('lists the members by name, looked up in the employee list', async () => {
    api.members.mockResolvedValue(pagedMembers([member(), member({ employee_id: 'e-binh' })]))
    await openMembers()
    expect(api.members).toHaveBeenCalledWith('t-be', { page: 1, per_page: 20, sort: 'created_at' })
    expect(dialog()?.textContent).toContain('Nguyễn Văn An')
    expect(dialog()?.textContent).toContain('Trần Thị Bình')
    expect(employees.list).toHaveBeenCalledWith({ page: 1, per_page: 100, sort: 'full_name' })
  })

  it('shows no id and asks for no employee when the person may not view employees', async () => {
    await openMembers([...VIEW])
    expect(employees.list).not.toHaveBeenCalled()
    expect(dialog()?.textContent).toContain('Không hiện được tên')
    expect(dialog()?.textContent).toContain('không có quyền xem nhân viên')
    expect(dialog()?.textContent).not.toContain('e-an')
  })

  it('says a member whose name is not found has no name to show, and never shows the id', async () => {
    api.members.mockResolvedValue(pagedMembers([member({ employee_id: 'e-stranger' })]))
    await openMembers()
    expect(dialog()?.textContent).toContain('Không hiện được tên')
    expect(dialog()?.textContent).not.toContain('e-stranger')
  })

  it('looks for the names on the next page of employees until every member is found', async () => {
    api.members.mockResolvedValue(pagedMembers([member(), member({ employee_id: 'e-binh' })]))
    employees.list.mockImplementation(async (params) => (params.page === 1 ? pagedEmployees([AN], { total: 150, per_page: 100 }) : pagedEmployees([BINH], { total: 150, per_page: 100 })))
    await openMembers()
    expect(employees.list).toHaveBeenCalledTimes(2)
    expect(employees.list).toHaveBeenLastCalledWith({ page: 2, per_page: 100, sort: 'full_name' })
    expect(dialog()?.textContent).toContain('Trần Thị Bình')
  })

  it('stops looking when the last page of employees is read, though a member was not found', async () => {
    api.members.mockResolvedValue(pagedMembers([member({ employee_id: 'e-stranger' })]))
    await openMembers()
    expect(employees.list).toHaveBeenCalledTimes(1)
  })

  it('shows an error with a retry and an empty state', async () => {
    api.members.mockRejectedValue(apiError(500, 'server_error'))
    await openMembers()
    expect(dialog()?.textContent).toContain('Không tải được thành viên của nhóm')
    api.members.mockResolvedValue(pagedMembers([]))
    bodyButton('Thử lại')!.click()
    await settle()
    expect(dialog()?.textContent).toContain('Nhóm chưa có thành viên')
  })

  it('pages the members', async () => {
    api.members.mockResolvedValue(pagedMembers([member()], { total: 45, per_page: 20 }))
    await openMembers()
    ;(dialog()!.querySelector('button[aria-label="Trang sau"]') as HTMLButtonElement).click()
    await settle()
    expect(api.members).toHaveBeenLastCalledWith('t-be', { page: 2, per_page: 20, sort: 'created_at' })
  })

  it('offers neither adding nor removing without team.manage_members', async () => {
    await openMembers()
    expect(bodyButton('Thêm thành viên')).toBeUndefined()
    expect(dialog()?.querySelector('button[aria-label^="Đưa"]')).toBeNull()
  })

  it('offers adding only to someone who may also view employees, because the picker needs them', async () => {
    await openMembers([...VIEW, 'team.manage_members'])
    expect(bodyButton('Thêm thành viên')).toBeUndefined()
    expect(dialog()?.querySelector('button[aria-label^="Đưa"]')).not.toBeNull()
    unmountAll()
    await openMembers([...VIEW, 'employee.view', 'team.manage_members'])
    expect(bodyButton('Thêm thành viên')).toBeDefined()
  })
})

describe('TeamsPage: take a member out', () => {
  const ask = async () => {
    const page = await open([...VIEW, 'employee.view', 'team.manage_members'])
    await page.wrapper.get('button[aria-label="Thành viên của nhóm Backend"]').trigger('click')
    await settle()
    ;(dialog()!.querySelector('button[aria-label="Đưa Nguyễn Văn An ra khỏi nhóm"]') as HTMLButtonElement).click()
    await settle()
    return page
  }

  it('asks first, naming the person, and does nothing when the person says no', async () => {
    await ask()
    expect(document.body.textContent).toContain('Đưa Nguyễn Văn An ra khỏi nhóm?')
    expect(document.body.textContent).toContain('mất ngay những quyền chỉ có được nhờ ở trong nhóm')
    bodyButton('Huỷ')!.click()
    await settle()
    expect(api.removeMember).not.toHaveBeenCalled()
  })

  it('takes them out, says so with both names, and reads the members again', async () => {
    api.removeMember.mockResolvedValue(undefined)
    await ask()
    api.members.mockClear()
    bodyButton('Đưa ra khỏi nhóm')!.click()
    await settle()
    expect(api.removeMember).toHaveBeenCalledWith('t-be', 'e-an')
    expect(toasts()).toContain('Đã đưa Nguyễn Văn An ra khỏi nhóm Backend')
    expect(api.members).toHaveBeenCalled()
  })

  it('treats "already out" as news, not as an error', async () => {
    api.removeMember.mockRejectedValue(apiError(404, 'not_found'))
    await ask()
    bodyButton('Đưa ra khỏi nhóm')!.click()
    await settle()
    expect(toasts().some((message) => message.includes('không còn trong nhóm'))).toBe(true)
  })
})

describe('TeamsPage: put a member in', () => {
  const PERMS = [...VIEW, 'employee.view', 'team.manage_members']
  const openPicker = async () => {
    const page = await open(PERMS)
    await page.wrapper.get('button[aria-label="Thành viên của nhóm Backend"]').trigger('click')
    await settle()
    bodyButton('Thêm thành viên')!.click()
    await settle()
    return page
  }
  const addButton = (name: string) => (dialog()!.querySelector(`button[aria-label="Thêm ${name} vào nhóm"]`) ?? dialog()!.querySelector(`button[aria-label="${name}: đã trong nhóm"]`)) as HTMLButtonElement

  it('shows the employees, marks the ones already in the team, and lets the others be added', async () => {
    await openPicker()
    expect(addButton('Nguyễn Văn An').disabled).toBe(true)
    expect(addButton('Nguyễn Văn An').textContent).toContain('Đã trong nhóm')
    expect(addButton('Trần Thị Bình').disabled).toBe(false)
  })

  it('names the locked button with the words it shows (a name that lacks the visible words fails assistive technology)', async () => {
    await openPicker()
    const locked = addButton('Nguyễn Văn An')
    expect(locked.textContent).toContain('Đã trong nhóm')
    expect((locked.getAttribute('aria-label') ?? '').toLowerCase()).toContain('đã trong nhóm')
    expect(addButton('Trần Thị Bình').getAttribute('aria-label')).toContain('Thêm')
  })

  it('adds the person, says so with both names, and marks them at once', async () => {
    api.addMember.mockResolvedValue(member({ employee_id: 'e-binh' }))
    await openPicker()
    addButton('Trần Thị Bình').click()
    await settle()
    expect(api.addMember).toHaveBeenCalledWith('t-be', 'e-binh')
    expect(toasts()).toContain('Đã thêm Trần Thị Bình vào nhóm Backend')
    expect(addButton('Trần Thị Bình').disabled).toBe(true)
  })

  describe('over time', () => {
    beforeEach(() => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] }))
    afterEach(() => vi.useRealTimers())

    it('searches after a pause, by name, code or email', async () => {
      await openPicker()
      employees.list.mockClear()
      const input = dialog()!.querySelector('input[type="search"]') as HTMLInputElement
      input.value = '  bình '
      input.dispatchEvent(new Event('input', { bubbles: true }))
      await vi.advanceTimersByTimeAsync(350)
      await settle()
      expect(employees.list).toHaveBeenLastCalledWith({ page: 1, per_page: 20, sort: 'full_name', 'filter[q]': 'bình' })
    })
  })

  it('treats "already in the team" from the server as news and marks the person', async () => {
    api.addMember.mockRejectedValue(apiError(409, 'team_member_exists'))
    await openPicker()
    addButton('Trần Thị Bình').click()
    await settle()
    expect(toasts().some((message) => message.includes('đã ở trong nhóm này rồi'))).toBe(true)
    expect(addButton('Trần Thị Bình').disabled).toBe(true)
  })

  it('says an employee who is gone inside the picker, and lets the person try another', async () => {
    api.addMember.mockRejectedValue(apiError(422, 'team_employee_not_found'))
    await openPicker()
    addButton('Trần Thị Bình').click()
    await settle()
    expect(dialog()?.querySelector('section p[role="alert"]')?.textContent).toContain('Nhân viên này không còn nữa')
    expect(addButton('Trần Thị Bình').disabled).toBe(false)
  })

  it('closes the dialog with a light message when the team itself is gone', async () => {
    api.addMember.mockRejectedValue(apiError(404, 'not_found'))
    await openPicker()
    api.list.mockClear()
    addButton('Trần Thị Bình').click()
    await settle()
    expect(dialog()).toBeNull()
    expect(toasts().some((message) => message.includes('không còn nữa'))).toBe(true)
    expect(api.list).toHaveBeenCalled()
  })

  it('says when no employee matches, and when the list is cut', async () => {
    employees.list.mockResolvedValue(pagedEmployees([], { total: 0 }))
    await openPicker()
    expect(dialog()?.textContent).toContain('Không tìm thấy nhân viên nào')
  })

  it('says only the first people are shown when there are more than a page', async () => {
    employees.list.mockResolvedValue(pagedEmployees([AN, BINH], { total: 57, per_page: 20 }))
    await openPicker()
    expect(dialog()?.textContent).toContain('Chỉ hiện 20 người đầu tiên')
  })
})
