import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import RolesPage from '@/modules/authorization/pages/RolesPage.vue'
import RoleDetailPage from '@/modules/authorization/pages/RoleDetailPage.vue'
import { rolesApi } from '@/modules/authorization/services/rolesApi'
import { ApiError } from '@/services/http'
import { mountPage, settle, unmountAll } from '../../support/mountPage'
import { ADMIN_ROLE, OWNER_ROLE, page, role } from '../../support/roles'

vi.mock('@/modules/authorization/services/rolesApi', () => ({
  rolesApi: { list: vi.fn(), get: vi.fn(), create: vi.fn(), rename: vi.fn(), replacePermissions: vi.fn(), remove: vi.fn(), catalog: vi.fn() },
}))

const api = vi.mocked(rolesApi)
const routes = [
  { path: '/roles', name: 'roles', component: RolesPage, meta: { titleKey: 'roles.title' } },
  { path: '/roles/:id', name: 'role', component: RoleDetailPage, meta: { titleKey: 'roles.title' } },
]
const open = (permissions: string[] = ['role.view'], path = '/roles') => mountPage(routes, path, permissions)

beforeEach(() => {
  vi.resetAllMocks()
  api.list.mockResolvedValue(page([OWNER_ROLE, ADMIN_ROLE, role()]))
})

afterEach(unmountAll)

describe('RolesPage', () => {
  it('lists the roles with their kind, their number of permissions and their date', async () => {
    const { wrapper } = await open()
    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(3)
    expect(rows[0]?.text()).toContain('Chủ sở hữu')
    expect(rows[0]?.text()).toContain('Tất cả quyền')
    expect(rows[0]?.text()).toContain('Hệ thống')
    expect(rows[2]?.text()).toContain('Quản lý nhân sự')
    expect(rows[2]?.text()).toContain('hr_manager')
    expect(rows[2]?.text()).toContain('Tuỳ chỉnh')
    expect(rows[2]?.text()).toContain('2 quyền')
    expect(rows[2]?.text()).toMatch(/2026/)
  })

  it('links each role to its own page', async () => {
    const { wrapper } = await open()
    expect(wrapper.findAll('tbody a').map((link) => link.attributes('href'))).toEqual(['/roles/r-owner', '/roles/r-admin', '/roles/r1'])
  })

  it('asks the API for the page, sort and size of the address, and sorts by name by default', async () => {
    await open(['role.view'], '/roles?page=2&per_page=50&sort=-created_at')
    expect(api.list).toHaveBeenCalledWith({ page: 2, per_page: 50, sort: '-created_at' })
    api.list.mockClear()
    await open()
    expect(api.list).toHaveBeenCalledWith({ page: 1, per_page: 20, sort: 'name' })
  })

  it('puts a click on a sortable header into the address', async () => {
    const { wrapper, router } = await open()
    await wrapper.findAll('th button').find((button) => button.text().includes('Ngày tạo'))!.trigger('click')
    await settle()
    expect(router.currentRoute.value.query.sort).toBe('created_at')
    expect(api.list).toHaveBeenLastCalledWith({ page: 1, per_page: 20, sort: 'created_at' })
  })

  it('pages the list and keeps the page in the address', async () => {
    api.list.mockResolvedValue(page([role()], { total: 45, per_page: 20 }))
    const { wrapper, router } = await open()
    expect(wrapper.text()).toContain('trên 45')
    await wrapper.get('button[aria-label="Trang sau"]').trigger('click')
    await settle()
    expect(router.currentRoute.value.query.page).toBe('2')
  })

  it('shows a skeleton while the first page is on its way', async () => {
    api.list.mockReturnValue(new Promise(() => {}))
    const { wrapper } = await open()
    expect(wrapper.find('[aria-busy="true"]').exists()).toBe(true)
    expect(wrapper.find('tbody tr td a').exists()).toBe(false)
  })

  it('says there are no roles, and offers to create one to a person who may', async () => {
    api.list.mockResolvedValue(page([]))
    const { wrapper } = await open(['role.view', 'role.create'])
    expect(wrapper.text()).toContain('Chưa có vai trò nào')
    expect(wrapper.findAll('button').some((button) => button.text().includes('Tạo vai trò'))).toBe(true)
  })

  it('says it could not load, and tries again on request', async () => {
    api.list.mockRejectedValueOnce(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được danh sách vai trò')
    api.list.mockResolvedValue(page([role()]))
    await wrapper.findAll('button').find((button) => button.text() === 'Thử lại')!.trigger('click')
    await settle()
    expect(wrapper.findAll('tbody tr')).toHaveLength(1)
  })

  it('has no create button for a person without role.create', async () => {
    const { wrapper } = await open(['role.view'])
    expect(wrapper.findAll('button').some((button) => button.text().includes('Tạo vai trò'))).toBe(false)
  })
})

describe('creating a role', () => {
  const create = async () => {
    const mounted = await open(['role.view', 'role.create'])
    await mounted.wrapper.findAll('button').find((button) => button.text().includes('Tạo vai trò'))!.trigger('click')
    await settle()
    return mounted
  }
  const dialog = () => document.body.querySelector('[role="dialog"]') as HTMLElement
  const fill = async (label: string, value: string) => {
    const input = [...dialog().querySelectorAll('label')].find((item) => item.textContent?.includes(label))
    const field = dialog().querySelector(`#${CSS.escape(input!.getAttribute('for')!)}`) as HTMLInputElement
    field.value = value
    field.dispatchEvent(new Event('input'))
    await settle()
  }

  it('opens a dialog with the name and the code', async () => {
    await create()
    expect(dialog().textContent).toContain('Tên vai trò')
    expect(dialog().textContent).toContain('Mã vai trò')
  })

  it('proposes the code from the name until the person types in the code', async () => {
    await create()
    await fill('Tên vai trò', 'Quản lý kho')
    const code = () => (dialog().querySelectorAll('input')[1] as HTMLInputElement).value
    expect(code()).toBe('quan_ly_kho')
    await fill('Mã vai trò', 'kho_chinh')
    await fill('Tên vai trò', 'Quản lý kho hàng')
    expect(code()).toBe('kho_chinh')
  })

  it('checks the name and the code before it asks the server', async () => {
    await create()
    ;[...dialog().querySelectorAll('button')].find((button) => button.textContent?.trim() === 'Tạo vai trò')?.click()
    await settle()
    expect(dialog().textContent).toContain('Vui lòng nhập tên vai trò')
    expect(dialog().textContent).toContain('Mã chỉ gồm chữ thường')
    expect(api.create).not.toHaveBeenCalled()
  })

  it('creates the role and opens it', async () => {
    api.create.mockResolvedValue(role({ id: 'new-id', name: 'Quản lý kho', code: 'quan_ly_kho', permissions: [] }))
    api.get.mockResolvedValue(role({ id: 'new-id', name: 'Quản lý kho', code: 'quan_ly_kho', permissions: [] }))
    api.catalog.mockResolvedValue(page([]))
    const { router } = await create()
    await fill('Tên vai trò', 'Quản lý kho')
    dialog().querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await settle(5)
    expect(api.create).toHaveBeenCalledWith('Quản lý kho', 'quan_ly_kho')
    expect(router.currentRoute.value.path).toBe('/roles/new-id')
  })

  it('says a code is taken next to the code field, and keeps the dialog open', async () => {
    api.create.mockRejectedValue(new ApiError({ status: 409, code: 'role_code_taken', message: 'x' }))
    await create()
    await fill('Tên vai trò', 'Quản lý kho')
    dialog().querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await settle(4)
    expect(dialog().textContent).toContain('Mã vai trò này đã được dùng.')
  })

  it('explains the limit of roles in the dialog', async () => {
    api.create.mockRejectedValue(new ApiError({ status: 409, code: 'role_limit_reached', message: 'x' }))
    await create()
    await fill('Tên vai trò', 'Quản lý kho')
    dialog().querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await settle(4)
    expect(dialog().querySelector('[role="alert"]')?.textContent).toContain('giới hạn 100 vai trò')
  })

  it('shows the field messages of a validation answer', async () => {
    api.create.mockRejectedValue(new ApiError({ status: 422, code: 'validation_failed', message: 'x', fields: { name: ['Tên không hợp lệ'] } }))
    await create()
    await fill('Tên vai trò', 'Quản lý kho')
    dialog().querySelector('form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await settle(4)
    expect(dialog().textContent).toContain('Tên không hợp lệ')
  })
})
