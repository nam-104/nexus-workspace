import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import { useToast } from '@/composables/useToast'
import RoleDetailPage from '@/modules/authorization/pages/RoleDetailPage.vue'
import RolesPage from '@/modules/authorization/pages/RolesPage.vue'
import { rolesApi } from '@/modules/authorization/services/rolesApi'
import { ApiError } from '@/services/http'
import { bodyButton, buttonByText, mountPage, settle, unmountAll } from '../../support/mountPage'
import { ADMIN_ROLE, CATALOG, OWNER_ROLE, page, role } from '../../support/roles'

vi.mock('@/modules/authorization/services/rolesApi', () => ({
  rolesApi: { list: vi.fn(), get: vi.fn(), create: vi.fn(), rename: vi.fn(), replacePermissions: vi.fn(), remove: vi.fn(), catalog: vi.fn() },
}))

const api = vi.mocked(rolesApi)
const routes = [
  { path: '/roles', name: 'roles', component: RolesPage, meta: { titleKey: 'roles.title' } },
  { path: '/roles/:id', name: 'role', component: RoleDetailPage, meta: { titleKey: 'roles.title' } },
]
const FULL = ['role.view', 'role.update', 'role.delete']
const open = (permissions: string[] = FULL, path = '/roles/r1') => mountPage(routes, path, permissions)
const row = (wrapper: Awaited<ReturnType<typeof open>>['wrapper'], code: string) => wrapper.get(`[data-permission="${code}"]`)
const messages = () => useToast().toasts.value.map((toast) => `${toast.variant}:${toast.message}`)
const click = async (wrapper: Awaited<ReturnType<typeof open>>['wrapper'], text: string) => {
  await wrapper.findAll('button').find((button) => button.text().includes(text))!.trigger('click')
  await settle()
}
// Answers the open question (its own dialog, so a button of the page with the same words is not the one pressed).
const answer = async (text: string) => {
  const dialog = document.body.querySelector('[role="alertdialog"]')
  const button = dialog === null ? bodyButton(text) : [...dialog.querySelectorAll('button')].find((item) => item.textContent?.trim() === text)
  button?.click()
  await settle()
}

beforeEach(() => {
  vi.resetAllMocks()
  useToast().clear()
  api.get.mockResolvedValue(role())
  api.catalog.mockResolvedValue(page(CATALOG))
  api.list.mockResolvedValue(page([role()]))
})

afterEach(unmountAll)

describe('RoleDetailPage, reading', () => {
  it('shows who the role is and what it holds, read only until "edit"', async () => {
    const { wrapper } = await open()
    expect(wrapper.get('h1').text()).toBe('Quản lý nhân sự')
    expect(wrapper.text()).toContain('hr_manager')
    expect(wrapper.text()).toContain('Tuỳ chỉnh')
    expect(row(wrapper, 'employee.view').text()).toContain('Trong phòng ban')
    expect(row(wrapper, 'member.view').text()).toContain('Bật')
    expect(row(wrapper, 'role.view').text()).toContain('Tắt')
    expect(wrapper.find('input[role="switch"]').exists()).toBe(false)
  })

  it('has a breadcrumb back to the list', async () => {
    const { wrapper } = await open()
    expect(wrapper.get('nav a').attributes('href')).toBe('/roles')
  })

  it('shows a skeleton while the role is on its way', async () => {
    api.get.mockReturnValue(new Promise(() => {}))
    const { wrapper } = await open()
    expect(wrapper.find('[aria-busy="true"]').exists()).toBe(true)
    expect(wrapper.find('h1').exists()).toBe(false)
  })

  it('says the role is not there on a 404, with the way back', async () => {
    api.get.mockRejectedValue(new ApiError({ status: 404, code: 'not_found', message: 'x' }))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tìm thấy vai trò')
    expect(wrapper.get('a[href="/roles"]').text()).toBe('Quay lại danh sách')
  })

  it('says it could not load on a server error, and tries again on request', async () => {
    api.get.mockRejectedValueOnce(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được vai trò')
    api.get.mockResolvedValue(role())
    await click(wrapper, 'Thử lại')
    expect(wrapper.get('h1').text()).toBe('Quản lý nhân sự')
  })

  it('says the owner role holds everything and cannot be changed, even for a person who may change roles', async () => {
    api.get.mockResolvedValue(OWNER_ROLE)
    const { wrapper } = await open(FULL, '/roles/r-owner')
    expect(wrapper.text()).toContain('luôn có mọi quyền')
    expect(wrapper.findAll('button').map((button) => button.text())).not.toContain('Chỉnh sửa quyền')
    expect(wrapper.findAll('button').map((button) => button.text())).not.toContain('Xoá vai trò')
  })
})

describe('RoleDetailPage, who sees which button', () => {
  it.each([
    ['role.view only', ['role.view'], { edit: false, rename: false, del: false, note: true }],
    ['role.update', ['role.view', 'role.update'], { edit: true, rename: true, del: false, note: false }],
    ['role.delete', ['role.view', 'role.delete'], { edit: false, rename: false, del: true, note: true }],
    ['everything', FULL, { edit: true, rename: true, del: true, note: false }],
  ])('%s', async (_name, permissions, expected) => {
    const { wrapper } = await open(permissions)
    const texts = wrapper.findAll('button').map((button) => button.text())
    expect(texts.some((text) => text.includes('Chỉnh sửa quyền'))).toBe(expected.edit)
    expect(texts.includes('Đổi tên')).toBe(expected.rename)
    expect(texts.some((text) => text.includes('Xoá vai trò'))).toBe(expected.del)
    expect(wrapper.text().includes('Bạn chỉ có quyền xem vai trò này.')).toBe(expected.note)
  })

  it('does not offer to delete a built-in role', async () => {
    api.get.mockResolvedValue(ADMIN_ROLE)
    const { wrapper } = await open(FULL, '/roles/r-admin')
    expect(wrapper.findAll('button').some((button) => button.text().includes('Xoá vai trò'))).toBe(false)
    expect(wrapper.findAll('button').some((button) => button.text().includes('Chỉnh sửa quyền'))).toBe(true)
  })
})

describe('RoleDetailPage, editing the permissions', () => {
  it('turns the matrix into controls on "edit", with nothing marked as changed and "save" waiting for a change', async () => {
    const { wrapper } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    expect(wrapper.findAll('input[role="switch"]')).toHaveLength(3)
    expect(wrapper.findAllComponents(BaseSelect)).toHaveLength(2)
    expect(wrapper.text()).toContain('Đã thay đổi 0 quyền')
    expect(buttonByText(wrapper, 'Lưu thay đổi')?.disabled).toBe(true)
  })

  it('counts and marks what was changed, and sends exactly the permissions that are on, with a scope for scoped ones', async () => {
    api.replacePermissions.mockResolvedValue(role({ permissions: [{ code: 'employee.view', data_scope: 'TENANT' }, { code: 'role.view', data_scope: 'TENANT' }] }))
    const { wrapper } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')

    await row(wrapper, 'member.view').get('input').setValue(false)
    await row(wrapper, 'role.view').get('input').setValue(true)
    row(wrapper, 'employee.view').findComponent(BaseSelect).vm.$emit('update:modelValue', 'TENANT')
    await settle()

    expect(wrapper.text()).toContain('Đã thay đổi 3 quyền')
    expect(row(wrapper, 'role.view').text()).toContain('Đã đổi')

    await click(wrapper, 'Lưu thay đổi')
    expect(api.replacePermissions).toHaveBeenCalledWith('r1', [
      { code: 'employee.view', data_scope: 'TENANT' },
      { code: 'role.view' },
    ])
  })

  it('goes back to reading, says it saved, and shows what the server now holds', async () => {
    api.replacePermissions.mockResolvedValue(role({ permissions: [{ code: 'role.view', data_scope: 'TENANT' }] }))
    const { wrapper } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    await row(wrapper, 'role.view').get('input').setValue(true)
    api.get.mockResolvedValue(role({ permissions: [{ code: 'employee.view', data_scope: 'DEPARTMENT' }, { code: 'member.view', data_scope: 'TENANT' }, { code: 'role.view', data_scope: 'TENANT' }] }))
    await click(wrapper, 'Lưu thay đổi')

    expect(messages()).toEqual(['success:Đã lưu quyền của vai trò.'])
    expect(wrapper.find('input[role="switch"]').exists()).toBe(false)
    expect(row(wrapper, 'role.view').text()).toContain('Bật')
  })

  it('does not send the same save twice while it is being sent', async () => {
    api.replacePermissions.mockReturnValue(new Promise(() => {}))
    const { wrapper } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    await row(wrapper, 'role.view').get('input').setValue(true)
    await click(wrapper, 'Lưu thay đổi')
    await click(wrapper, 'Lưu thay đổi')
    expect(api.replacePermissions).toHaveBeenCalledTimes(1)
  })

  it('keeps the draft and lists the permissions the person is missing when the role reaches further than they do', async () => {
    api.replacePermissions.mockRejectedValue(new ApiError({ status: 403, code: 'role_exceeds_your_permissions', message: 'x', details: { permissions: ['employee.salary.view'] } }))
    const { wrapper } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    await row(wrapper, 'role.view').get('input').setValue(true)
    await click(wrapper, 'Lưu thay đổi')

    const alert = wrapper.get('[role="alert"]')
    expect(alert.text()).toContain('vượt quá quyền của bạn')
    expect(alert.text()).toContain('Xem lương')
    expect(wrapper.findAll('input[role="switch"]')).toHaveLength(3)
    expect((row(wrapper, 'role.view').get('input').element as HTMLInputElement).checked).toBe(true)
    expect(wrapper.text()).toContain('Đã thay đổi 1 quyền')
  })

  it.each([
    ['role_owner_only', 403, 'Chỉ chủ sở hữu'],
    ['role_held_by_you', 403, 'Bạn đang giữ vai trò này'],
    ['system_role_protected', 409, 'không xoá hoặc sửa được'],
  ])('puts %s into words and keeps the draft', async (code, status, text) => {
    api.replacePermissions.mockRejectedValue(new ApiError({ status, code, message: 'x' }))
    const { wrapper } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    await row(wrapper, 'role.view').get('input').setValue(true)
    await click(wrapper, 'Lưu thay đổi')
    expect(wrapper.get('[role="alert"]').text()).toContain(text)
    expect(wrapper.text()).toContain('Đã thay đổi 1 quyền')
  })

  it('says a refused save was not saved when the server only called it invalid', async () => {
    api.replacePermissions.mockRejectedValue(new ApiError({ status: 422, code: 'validation_failed', message: 'x' }))
    const { wrapper } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    await row(wrapper, 'role.view').get('input').setValue(true)
    await click(wrapper, 'Lưu thay đổi')
    expect(wrapper.get('[role="alert"]').text()).toContain('Không lưu được thay đổi')
  })

  it('leaves without a question when nothing was changed', async () => {
    const { wrapper, router } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    await router.push('/roles')
    await settle()
    expect(router.currentRoute.value.path).toBe('/roles')
    expect(document.body.textContent).not.toContain('Bỏ các thay đổi chưa lưu?')
    expect(wrapper.exists()).toBe(true)
  })

  it('asks before it leaves with changes that are not saved, and stays when the answer is "stay"', async () => {
    const { wrapper, router } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    await row(wrapper, 'role.view').get('input').setValue(true)

    const left = router.push('/roles')
    await settle()
    expect(document.body.textContent).toContain('Bỏ các thay đổi chưa lưu?')
    await answer('Ở lại')
    await left
    expect(router.currentRoute.value.path).toBe('/roles/r1')
    expect(wrapper.text()).toContain('Đã thay đổi 1 quyền')
  })

  it('leaves, and drops the changes, when the answer is "drop"', async () => {
    const { wrapper, router } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    await row(wrapper, 'role.view').get('input').setValue(true)

    const left = router.push('/roles')
    await settle()
    await answer('Bỏ thay đổi')
    await left
    await settle()
    expect(router.currentRoute.value.path).toBe('/roles')
    expect(api.replacePermissions).not.toHaveBeenCalled()
  })

  it('asks before "discard" drops changes, and drops them on "drop"', async () => {
    const { wrapper } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    await row(wrapper, 'role.view').get('input').setValue(true)

    await click(wrapper, 'Huỷ chỉnh sửa')
    expect(document.body.textContent).toContain('Bỏ các thay đổi chưa lưu?')
    await answer('Bỏ thay đổi')
    expect(wrapper.find('input[role="switch"]').exists()).toBe(false)
    expect(row(wrapper, 'role.view').text()).toContain('Tắt')
  })

  it('discards at once when nothing was changed', async () => {
    const { wrapper } = await open()
    await click(wrapper, 'Chỉnh sửa quyền')
    await click(wrapper, 'Huỷ chỉnh sửa')
    expect(document.body.textContent).not.toContain('Bỏ các thay đổi chưa lưu?')
    expect(wrapper.find('input[role="switch"]').exists()).toBe(false)
  })

  it('warns before the tab is closed with changes that are not saved, and not otherwise', async () => {
    const { wrapper } = await open()
    const closing = () => {
      const event = new Event('beforeunload', { cancelable: true })
      window.dispatchEvent(event)
      return event.defaultPrevented
    }
    expect(closing()).toBe(false)
    await click(wrapper, 'Chỉnh sửa quyền')
    expect(closing()).toBe(false)
    await row(wrapper, 'role.view').get('input').setValue(true)
    expect(closing()).toBe(true)
    wrapper.unmount()
    expect(closing()).toBe(false)
  })
})

describe('RoleDetailPage, renaming and deleting', () => {
  it('renames the role, says so, and shows the new name', async () => {
    api.rename.mockResolvedValue(role({ name: 'Nhân sự' }))
    const { wrapper } = await open()
    await click(wrapper, 'Đổi tên')
    const input = document.body.querySelector('[role="dialog"] input') as HTMLInputElement
    expect(input.value).toBe('Quản lý nhân sự')
    input.value = 'Nhân sự'
    input.dispatchEvent(new Event('input'))
    api.get.mockResolvedValue(role({ name: 'Nhân sự' }))
    document.body.querySelector('[role="dialog"] form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await settle(5)

    expect(api.rename).toHaveBeenCalledWith('r1', 'Nhân sự')
    expect(messages()).toEqual(['success:Đã đổi tên vai trò.'])
    expect(wrapper.get('h1').text()).toBe('Nhân sự')
  })

  it('refuses an empty name before it asks the server', async () => {
    const { wrapper } = await open()
    await click(wrapper, 'Đổi tên')
    const input = document.body.querySelector('[role="dialog"] input') as HTMLInputElement
    input.value = '  '
    input.dispatchEvent(new Event('input'))
    document.body.querySelector('[role="dialog"] form')!.dispatchEvent(new Event('submit', { cancelable: true }))
    await settle(3)
    expect(document.body.textContent).toContain('Vui lòng nhập tên vai trò')
    expect(api.rename).not.toHaveBeenCalled()
    expect(wrapper.exists()).toBe(true)
  })

  it('asks before it deletes, and deletes on "yes", then returns to the list', async () => {
    api.remove.mockResolvedValue(undefined)
    const { wrapper, router } = await open()
    await click(wrapper, 'Xoá vai trò')
    expect(document.body.textContent).toContain('Xoá vai trò Quản lý nhân sự?')
    expect(api.remove).not.toHaveBeenCalled()

    await answer('Xoá vai trò')
    expect(api.remove).toHaveBeenCalledWith('r1')
    expect(messages()).toEqual(['success:Đã xoá vai trò Quản lý nhân sự.'])
    expect(router.currentRoute.value.path).toBe('/roles')
    expect(wrapper.exists()).toBe(true)
  })

  it('does not delete when the question is answered with cancel', async () => {
    const { wrapper, router } = await open()
    await click(wrapper, 'Xoá vai trò')
    await answer('Huỷ')
    expect(api.remove).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/roles/r1')
    expect(wrapper.exists()).toBe(true)
  })

  it('says people still hold the role when it cannot be deleted, and stays on the role', async () => {
    api.remove.mockRejectedValue(new ApiError({ status: 409, code: 'role_in_use', message: 'x' }))
    const { wrapper, router } = await open()
    await click(wrapper, 'Xoá vai trò')
    await answer('Xoá vai trò')
    await flushPromises()
    expect(messages()).toEqual(['error:Không thể xoá: vẫn còn thành viên đang giữ vai trò này. Hãy gỡ vai trò khỏi họ trước.'])
    expect(router.currentRoute.value.path).toBe('/roles/r1')
    expect(wrapper.exists()).toBe(true)
  })
})
