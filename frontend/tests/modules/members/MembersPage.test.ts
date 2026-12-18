import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuth } from '@/composables/useAuth'
import { usePermission } from '@/composables/usePermission'
import { rolesApi } from '@/modules/authorization/services/rolesApi'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import MembersPage from '@/modules/members/pages/MembersPage.vue'
import { membersApi } from '@/modules/members/services/membersApi'
import { useToast } from '@/composables/useToast'
import { ApiError } from '@/services/http'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { employee, pagedEmployees } from '../../support/employees'
import { member, ME, OWNER_MEMBER, SUSPENDED_MEMBER } from '../../support/members'
import { ADMIN_ROLE, OWNER_ROLE, page, role } from '../../support/roles'

vi.mock('@/modules/members/services/membersApi', () => ({ membersApi: { list: vi.fn(), replaceRoles: vi.fn(), suspend: vi.fn(), reactivate: vi.fn(), linkEmployee: vi.fn(), unlinkEmployee: vi.fn() } }))
vi.mock('@/modules/employees/services/employeesApi', () => ({ employeesApi: { list: vi.fn() } }))
vi.mock('@/modules/authorization/services/rolesApi', () => ({
  rolesApi: { list: vi.fn(), get: vi.fn(), create: vi.fn(), rename: vi.fn(), replacePermissions: vi.fn(), remove: vi.fn(), catalog: vi.fn() },
}))

const api = vi.mocked(membersApi)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const roles = vi.mocked(rolesApi)
const employees = vi.mocked(employeesApi)
const routes = [{ path: '/members', name: 'members', component: MembersPage, meta: { titleKey: 'members.title' } }]

async function open(permissions: string[] = ['member.view'], path = '/members') {
  const mounted = await mountPage(routes, path, permissions)
  useAuth().user = { id: 'u-me', email: 'toi@acme.test', full_name: 'Nguyễn Văn Tôi', avatar_url: null, status: 'ACTIVE' }
  await settle()
  return mounted
}

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.list.mockResolvedValue(page([OWNER_MEMBER, ME, member(), SUSPENDED_MEMBER]))
  roles.list.mockResolvedValue(page([OWNER_ROLE, ADMIN_ROLE, role()]))
  employees.list.mockResolvedValue(pagedEmployees([employee({ id: 'e1', full_name: 'Hoa Nhân Sự', employee_code: 'NV001' }), employee({ id: 'e2', full_name: 'Cũ Đã Nghỉ', employee_code: 'NV002', status: 'TERMINATED' })]))
})

afterEach(() => {
  vi.useRealTimers()
  unmountAll()
})

describe('MembersPage', () => {
  it('lists the members with their name, e-mail, roles, status and date', async () => {
    const { wrapper } = await open()
    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(4)
    expect(rows[0]?.text()).toContain('Trần Văn Chủ')
    expect(rows[0]?.text()).toContain('chu@acme.test')
    expect(rows[2]?.text()).toContain('Quản lý nhân sự')
    expect(rows[2]?.text()).toContain('Đang hoạt động')
    expect(rows[2]?.text()).toMatch(/2026/)
    expect(rows[3]?.text()).toContain('Tạm khoá')
    expect(rows[3]?.text()).toContain('Chưa có vai trò')
  })

  it('shows the owner once, as a badge, and not also as the owner role', async () => {
    const { wrapper } = await open()
    expect(wrapper.findAll('tbody tr')[0]!.text().match(/Chủ sở hữu/g)).toHaveLength(1)
  })

  it('asks the API for the page, sort, size, search and filter of the address, newest first by default', async () => {
    await open(['member.view'], '/members?page=2&per_page=50&search=hoa&filter[membership_status]=INVITED')
    expect(api.list).toHaveBeenCalledWith({ page: 2, per_page: 50, sort: '-created_at', search: 'hoa', 'filter[membership_status]': 'INVITED' })
  })

  it('searches after a pause, once, from page 1, and puts the text into the address', async () => {
    const { wrapper, router } = await open(['member.view'], '/members?page=3')
    api.list.mockClear()
    vi.useFakeTimers()
    const input = wrapper.get('input[type="search"]')
    await input.setValue('h')
    await input.setValue('ho')
    await input.setValue('hoa')
    expect(api.list).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(300)
    vi.useRealTimers()
    await settle()
    expect(router.currentRoute.value.query).toEqual({ search: 'hoa' })
    expect(api.list).toHaveBeenCalledTimes(1)
    expect(api.list).toHaveBeenCalledWith({ page: 1, per_page: 20, sort: '-created_at', search: 'hoa' })
  })

  it('fills the box from the address', async () => {
    const { wrapper } = await open(['member.view'], '/members?search=hoa')
    expect((wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('hoa')
  })

  it('follows the back button: the box shows the earlier search', async () => {
    const { wrapper, router } = await open(['member.view'], '/members?search=hoa')
    await router.push('/members')
    await settle()
    expect((wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('')
  })

  it('says nobody matched, and not that the workspace is empty, when a search finds nothing', async () => {
    api.list.mockResolvedValue(page([]))
    const { wrapper } = await open(['member.view'], '/members?search=zzz')
    expect(wrapper.text()).toContain('Không có thành viên phù hợp')
    expect(wrapper.text()).not.toContain('Chưa có thành viên nào')
  })

  it('says there are no members when there is nothing and nothing was asked', async () => {
    api.list.mockResolvedValue(page([]))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Chưa có thành viên nào')
  })

  it('says it could not load, and tries again on request', async () => {
    api.list.mockRejectedValueOnce(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được danh sách thành viên')
    api.list.mockResolvedValue(page([member()]))
    await wrapper.findAll('button').find((button) => button.text() === 'Thử lại')!.trigger('click')
    await settle()
    expect(wrapper.findAll('tbody tr')).toHaveLength(1)
  })

  it('pages the list and keeps the page in the address', async () => {
    api.list.mockResolvedValue(page([member()], { total: 45, per_page: 20 }))
    const { wrapper, router } = await open()
    await wrapper.get('button[aria-label="Trang sau"]').trigger('click')
    await settle()
    expect(router.currentRoute.value.query.page).toBe('2')
  })

  it('has no actions column for a person without role.assign or member.update', async () => {
    const { wrapper } = await open(['member.view'])
    expect(wrapper.find('button[aria-label^="Đổi vai trò"]').exists()).toBe(false)
    expect(wrapper.find('thead th:last-child').text()).not.toBe('Hành động')
    expect(wrapper.find('button[aria-label^="Tạm khoá"]').exists()).toBe(false)
  })

  it('says whether a suspended member was suspended by hand or by their employee leaving', async () => {
    api.list.mockResolvedValue(page([SUSPENDED_MEMBER, member({ id: 'u-left', full_name: 'Đã Nghỉ', email: 'nghi@acme.test', membership_status: 'SUSPENDED', suspension_reason: 'EMPLOYEE_TERMINATED' }), member()]))
    const { wrapper } = await open()
    const rows = wrapper.findAll('tbody tr')
    expect(rows[0]?.text()).toContain('Tạm khoá thủ công')
    expect(rows[1]?.text()).toContain('Do nghỉ việc')
    expect(rows[2]?.text()).not.toContain('Tạm khoá thủ công')
  })
})

describe('changing the roles of a member', () => {
  const change = async (permissions = ['member.view', 'role.view', 'role.assign']) => {
    const mounted = await open(permissions)
    await mounted.wrapper.get('button[aria-label="Đổi vai trò của Lê Thị Hoa"]').trigger('click')
    await settle()
    return mounted
  }
  const dialog = () => document.body.querySelector('[role="dialog"]') as HTMLElement
  const switchOf = (name: string) => [...dialog().querySelectorAll('input[role="switch"]')].find((input) => dialog().querySelector(`label[for="${input.id}"]`)?.textContent === name) as HTMLInputElement
  const flip = async (name: string) => {
    switchOf(name).click()
    await settle()
  }
  const save = async () => {
    bodyButton('Lưu vai trò')!.click()
    await settle()
  }

  it('locks the row of the person themselves, the owner and a suspended member, and says why', async () => {
    const { wrapper } = await open(['member.view', 'role.assign'])
    const button = (label: string) => wrapper.get(`button[aria-label="${label}"]`)
    expect(button('Bạn không thể tự thay đổi vai trò của chính mình').attributes('disabled')).toBeDefined()
    expect(button('Chủ sở hữu không đổi vai trò ở đây').attributes('disabled')).toBeDefined()
    expect(button('Thành viên đang bị tạm khoá, không đổi được vai trò').attributes('disabled')).toBeDefined()
    expect(button('Đổi vai trò của Lê Thị Hoa').attributes('disabled')).toBeUndefined()
  })

  it('offers every role but the owner role, with the roles the member holds on', async () => {
    await change()
    expect(dialog().textContent).toContain('Vai trò của Lê Thị Hoa')
    expect(switchOf('Chủ sở hữu')).toBeUndefined()
    expect(switchOf('Quản lý nhân sự').checked).toBe(true)
    expect(switchOf('Quản trị').checked).toBe(false)
  })

  it('keeps "save" off until something is changed', async () => {
    await change()
    expect(bodyButton('Lưu vai trò')!.disabled).toBe(true)
    await flip('Quản lý nhân sự')
    expect(bodyButton('Lưu vai trò')!.disabled).toBe(false)
    await flip('Quản lý nhân sự')
    expect(bodyButton('Lưu vai trò')!.disabled).toBe(true)
  })

  it('shows the admin role locked to everybody but the owner', async () => {
    await change()
    expect(switchOf('Quản trị').disabled).toBe(true)
    expect(dialog().textContent).toContain('Chỉ chủ sở hữu mới gán hoặc gỡ được vai trò này.')
  })

  it('lets the owner switch the admin role', async () => {
    const { wrapper } = await open(['member.view', 'role.view', 'role.assign'])
    usePermission().isOwner = true
    await wrapper.get('button[aria-label="Đổi vai trò của Lê Thị Hoa"]').trigger('click')
    await settle()
    expect(switchOf('Quản trị').disabled).toBe(false)
  })

  it('sends every role the member should hold', async () => {
    api.replaceRoles.mockResolvedValue()
    const { wrapper } = await open(['member.view', 'role.view', 'role.assign'])
    usePermission().isOwner = true
    await wrapper.get('button[aria-label="Đổi vai trò của Lê Thị Hoa"]').trigger('click')
    await settle()
    await flip('Quản lý nhân sự')
    await flip('Quản trị')
    await save()
    expect(api.replaceRoles).toHaveBeenCalledWith('u-hr', ['r-admin'])
  })

  it('keeps the roles the member already holds when one is added', async () => {
    api.replaceRoles.mockResolvedValue()
    const { wrapper } = await open(['member.view', 'role.view', 'role.assign'])
    usePermission().isOwner = true
    await wrapper.get('button[aria-label="Đổi vai trò của Lê Thị Hoa"]').trigger('click')
    await settle()
    await flip('Quản trị')
    await save()
    expect(api.replaceRoles).toHaveBeenCalledWith('u-hr', ['r1', 'r-admin'])
  })

  it('sends an empty list when every role is taken away, then closes and reads the list again', async () => {
    api.replaceRoles.mockResolvedValue()
    await change()
    api.list.mockClear()
    await flip('Quản lý nhân sự')
    await save()
    expect(api.replaceRoles).toHaveBeenCalledWith('u-hr', [])
    expect(document.body.querySelector('[role="dialog"]')).toBeNull()
    expect(api.list).toHaveBeenCalled()
  })

  it('lists what is missing when the roles reach further than the person, and keeps the choice', async () => {
    api.replaceRoles.mockRejectedValue(new ApiError({ status: 403, code: 'role_exceeds_your_permissions', message: 'm', details: { permissions: ['member.view'] } }))
    await change()
    await flip('Quản lý nhân sự')
    await save()
    expect(dialog().textContent).toContain('vượt quá quyền của bạn')
    expect(dialog().textContent).toContain('Xem danh sách thành viên')
    expect(switchOf('Quản lý nhân sự').checked).toBe(false)
  })

  it.each([
    ['own_roles', 403, 'không thể tự thay đổi vai trò'],
    ['owner_role_not_assignable', 422, 'Vai trò Chủ sở hữu không gán'],
    ['not_found', 404, 'không còn trong không gian'],
  ])('puts %s into words in the dialog', async (code, status, text) => {
    api.replaceRoles.mockRejectedValue(new ApiError({ status, code, message: 'm' }))
    await change()
    await flip('Quản lý nhân sự')
    await save()
    expect(dialog().textContent).toContain(text)
  })

  it('says the roles could not be loaded, and tries again', async () => {
    roles.list.mockRejectedValue(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    await change()
    expect(dialog().textContent).toContain('Không tải được danh sách vai trò')
    expect(bodyButton('Lưu vai trò')!.disabled).toBe(true)
    roles.list.mockResolvedValue(page([OWNER_ROLE, ADMIN_ROLE, role()]))
    bodyButton('Thử lại')!.click()
    await settle()
    expect(switchOf('Quản lý nhân sự')).toBeDefined()
  })

  it('shows what the member holds again each time the dialog opens', async () => {
    const { wrapper } = await change()
    await flip('Quản lý nhân sự')
    bodyButton('Huỷ')!.click()
    await settle()
    await wrapper.get('button[aria-label="Đổi vai trò của Lê Thị Hoa"]').trigger('click')
    await settle()
    expect(switchOf('Quản lý nhân sự').checked).toBe(true)
  })
})

describe('suspending and letting back a member', () => {
  const dialog = () => document.body.querySelector('[role="dialog"], [role="alertdialog"]') as HTMLElement
  const openWith = (permissions = ['member.view', 'member.update']) => open(permissions)
  const suspendHoa = async (wrapper: Awaited<ReturnType<typeof open>>['wrapper']) => {
    await wrapper.get('button[aria-label="Tạm khoá Lê Thị Hoa"]').trigger('click')
    await settle()
  }

  it('locks the owner, the person themselves and an invited member, and says why', async () => {
    api.list.mockResolvedValue(page([OWNER_MEMBER, ME, member({ id: 'u-inv', full_name: 'Mời Chưa Nhận', email: 'moi@acme.test', membership_status: 'INVITED', roles: [] }), member()]))
    const { wrapper } = await openWith()
    const locked = (label: string) => wrapper.get(`button[aria-label="${label}"]`).attributes('disabled')
    expect(locked('Không tạm khoá được chủ sở hữu')).toBeDefined()
    expect(locked('Bạn không thể tự tạm khoá chính mình')).toBeDefined()
    expect(locked('Người này chưa nhận lời mời')).toBeDefined()
    expect(locked('Tạm khoá Lê Thị Hoa')).toBeUndefined()
  })

  it('asks first, naming the member, and sends nothing when the answer is no', async () => {
    const { wrapper } = await openWith()
    await suspendHoa(wrapper)
    expect(document.body.textContent).toContain('Tạm khoá Lê Thị Hoa?')
    bodyButton('Huỷ')!.click()
    await settle()
    expect(api.suspend).not.toHaveBeenCalled()
  })

  it('suspends once confirmed and reads the list again', async () => {
    api.suspend.mockResolvedValue()
    const { wrapper } = await openWith()
    await suspendHoa(wrapper)
    api.list.mockClear()
    bodyButton('Tạm khoá')!.click()
    await settle()
    expect(api.suspend).toHaveBeenCalledWith('u-hr', null)
    expect(api.list).toHaveBeenCalled()
  })

  it.each([
    ['member_already_suspended', 409, 'đã bị tạm khoá'],
    ['member_not_active', 409, 'chưa nhận lời mời'],
    ['owner_cannot_be_suspended', 409, 'chuyển giao không gian'],
  ])('puts %s into words and still reads the list again', async (code, status, text) => {
    api.suspend.mockRejectedValue(new ApiError({ status, code, message: 'm' }))
    const { wrapper } = await openWith()
    await suspendHoa(wrapper)
    api.list.mockClear()
    bodyButton('Tạm khoá')!.click()
    await settle()
    expect(toasts().some((message) => message.includes(text))).toBe(true)
    expect(api.list).toHaveBeenCalled()
  })

  it('shows "let back" instead of "suspend" on a suspended member, and sends it without asking', async () => {
    api.reactivate.mockResolvedValue()
    const { wrapper } = await openWith()
    expect(wrapper.find('button[aria-label="Tạm khoá Phạm Tạm Khoá"]').exists()).toBe(false)
    await wrapper.get('button[aria-label="Kích hoạt lại Phạm Tạm Khoá"]').trigger('click')
    await settle()
    expect(api.reactivate).toHaveBeenCalledWith('u-sus')
    expect(dialog()).toBeNull()
  })

  it('says the employee has left when the member cannot be let back', async () => {
    api.reactivate.mockRejectedValue(new ApiError({ status: 409, code: 'member_employee_terminated', message: 'm' }))
    const { wrapper } = await openWith()
    await wrapper.get('button[aria-label="Kích hoạt lại Phạm Tạm Khoá"]').trigger('click')
    await settle()
    expect(toasts().some((message) => message.includes('đã nghỉ việc'))).toBe(true)
  })
})

describe('linking a member to an employee', () => {
  const dialog = () => document.body.querySelector('[role="dialog"]') as HTMLElement
  const openLink = async (permissions = ['member.view', 'member.update', 'employee.view'], name = 'Lê Thị Hoa') => {
    const mounted = await open(permissions)
    await mounted.wrapper.get(`button[aria-label="Liên kết nhân viên của ${name}"]`).trigger('click')
    await settle()
    return mounted
  }

  it('hides the action from a person who cannot also view employees', async () => {
    const { wrapper } = await open(['member.view', 'member.update'])
    expect(wrapper.find('button[aria-label^="Liên kết nhân viên"]').exists()).toBe(false)
  })

  it('locks the action on an invited member', async () => {
    api.list.mockResolvedValue(page([member({ membership_status: 'INVITED' })]))
    const { wrapper } = await open(['member.view', 'member.update', 'employee.view'])
    expect(wrapper.get('button[aria-label="Người này chưa nhận lời mời"]').attributes('disabled')).toBeDefined()
  })

  it('offers the employees found by a search and marks the ones who left', async () => {
    await openLink()
    expect(dialog().textContent).toContain('Hoa Nhân Sự')
    expect(dialog().querySelector('button[aria-label="Liên kết với nhân viên Hoa Nhân Sự"]')).not.toBeNull()
    expect((dialog().querySelector('button[aria-label="Nhân viên Cũ Đã Nghỉ đã nghỉ việc, không liên kết được"]') as HTMLButtonElement).disabled).toBe(true)
  })

  it('links the chosen employee, closes and reads the list again', async () => {
    api.linkEmployee.mockResolvedValue()
    await openLink()
    api.list.mockClear()
    ;(dialog().querySelector('button[aria-label="Liên kết với nhân viên Hoa Nhân Sự"]') as HTMLButtonElement).click()
    await settle()
    expect(api.linkEmployee).toHaveBeenCalledWith('u-hr', 'e1')
    expect(document.body.querySelector('[role="dialog"]')).toBeNull()
    expect(api.list).toHaveBeenCalled()
  })

  it('says the employee already has a member, and keeps the dialog open', async () => {
    api.linkEmployee.mockRejectedValue(new ApiError({ status: 409, code: 'employee_already_linked', message: 'm' }))
    await openLink()
    ;(dialog().querySelector('button[aria-label="Liên kết với nhân viên Hoa Nhân Sự"]') as HTMLButtonElement).click()
    await settle()
    expect(dialog().textContent).toContain('đã liên kết với một thành viên khác')
  })

  it('shows only "unlink" for a member who is linked, and asks before removing it', async () => {
    api.list.mockResolvedValue(page([member({ employee_id: 'e1' })]))
    api.unlinkEmployee.mockResolvedValue()
    await openLink()
    expect(dialog().textContent).toContain('đã liên kết với một nhân viên')
    expect(employees.list).not.toHaveBeenCalled()
    bodyButton('Gỡ liên kết')!.click()
    await settle()
    expect(document.body.textContent).toContain('Gỡ liên kết nhân viên của Lê Thị Hoa?')
    expect(api.unlinkEmployee).not.toHaveBeenCalled()
    // The question is teleported before the dialog it was asked from, and its confirm button sits right after "Huỷ".
    ;(bodyButton('Huỷ')!.nextElementSibling as HTMLButtonElement).click()
    await settle()
    expect(api.unlinkEmployee).toHaveBeenCalledWith('u-hr')
  })

  it('keeps the link when the question is answered no', async () => {
    api.list.mockResolvedValue(page([member({ employee_id: 'e1' })]))
    await openLink()
    bodyButton('Gỡ liên kết')!.click()
    await settle()
    bodyButton('Huỷ')!.click()
    await settle()
    expect(api.unlinkEmployee).not.toHaveBeenCalled()
  })
})
