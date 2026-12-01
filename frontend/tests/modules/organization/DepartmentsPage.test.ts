import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToast } from '@/composables/useToast'
import DepartmentsPage from '@/modules/organization/pages/DepartmentsPage.vue'
import { departmentsApi } from '@/modules/organization/services/departmentsApi'
import { ApiError } from '@/services/http'
import type { DataScope } from '@/types/auth'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { act, department, dialog, dialogButton, field, hanoi, hq, menuTexts, node, optionTexts, pick, sales, south, TREE, typeInto } from '../../support/organization'

vi.mock('@/modules/organization/services/departmentsApi', () => ({
  departmentsApi: { tree: vi.fn(), create: vi.fn(), update: vi.fn(), move: vi.fn(), remove: vi.fn() },
}))

const api = vi.mocked(departmentsApi)
const toast = useToast()
const routes = [{ path: '/organization/departments', name: 'departments', component: DepartmentsPage, meta: { titleKey: 'organization.departmentsTitle' } }]
const ALL = ['department.view', 'department.create', 'department.update', 'department.delete']
const open = (permissions: string[] | Record<string, DataScope> = ['department.view'], path = '/organization/departments') => mountPage(routes, path, permissions)

const apiError = (status: number, code: string, fields: Record<string, string[]> = {}) => new ApiError({ status, code, message: code, fields })
const treeItems = (wrapper: { findAll: (selector: string) => Array<{ text: () => string; attributes: (name: string) => string | undefined }> }) => wrapper.findAll('[role="treeitem"]')
const names = (wrapper: Parameters<typeof treeItems>[0]) => treeItems(wrapper).map((item) => item.text())

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.tree.mockResolvedValue(TREE)
})

afterEach(unmountAll)

describe('DepartmentsPage: the tree', () => {
  it('shows the first level open, each department with its code and its depth', async () => {
    const { wrapper } = await open()
    const items = treeItems(wrapper)
    expect(items.map((item) => item.attributes('aria-level'))).toEqual(['1', '2', '2', '1'])
    expect(names(wrapper)[0]).toContain('Trụ sở')
    expect(names(wrapper)[0]).toContain('HQ')
    expect(names(wrapper).join('|')).toContain('Kinh doanh')
    // Miền Nam is below Kinh doanh, which is closed.
    expect(names(wrapper).join('|')).not.toContain('Miền Nam')
    expect(items[0]?.attributes('aria-expanded')).toBe('true')
    expect(items[1]?.attributes('aria-expanded')).toBe('false')
  })

  it('opens and closes everything', async () => {
    const { wrapper } = await open()
    await wrapper.findAll('button').find((item) => item.text() === 'Mở hết')!.trigger('click')
    await settle()
    expect(names(wrapper).join('|')).toContain('Miền Nam')
    await wrapper.findAll('button').find((item) => item.text() === 'Thu gọn hết')!.trigger('click')
    await settle()
    expect(treeItems(wrapper)).toHaveLength(2)
  })

  it('opens a department with the Right arrow and closes it with the Left arrow', async () => {
    const { wrapper } = await open()
    const salesItem = treeItems(wrapper)[1]!
    await (salesItem as unknown as { trigger: (event: string, init: object) => Promise<void> }).trigger('keydown', { key: 'ArrowRight' })
    await settle()
    expect(names(wrapper).join('|')).toContain('Miền Nam')
    await (treeItems(wrapper)[1] as unknown as { trigger: (event: string, init: object) => Promise<void> }).trigger('keydown', { key: 'ArrowLeft' })
    await settle()
    expect(names(wrapper).join('|')).not.toContain('Miền Nam')
  })

  it('shows a skeleton while loading, an error with a retry, and an empty state', async () => {
    api.tree.mockRejectedValue(apiError(500, 'server_error'))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được danh sách phòng ban')
    api.tree.mockResolvedValue([])
    await wrapper.findAll('button').find((item) => item.text() === 'Thử lại')!.trigger('click')
    await settle()
    expect(wrapper.text()).toContain('Chưa có phòng ban nào')
  })
})

describe('DepartmentsPage: the search', () => {
  beforeEach(() => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] }))
  afterEach(() => vi.useRealTimers())

  it('keeps the departments above a match so it stays in its place, and opens the way to it', async () => {
    const { wrapper } = await open(['department.view'], '/organization/departments')
    const input = wrapper.get('input[type="search"]')
    await input.setValue('mien nam')
    await settle()
    expect(names(wrapper).map((text) => text.replace(/\s+/g, ' '))).toEqual(expect.arrayContaining([expect.stringContaining('Trụ sở'), expect.stringContaining('Kinh doanh'), expect.stringContaining('Miền Nam')]))
    expect(names(wrapper).join('|')).not.toContain('Nhân sự')
    expect(names(wrapper).join('|')).not.toContain('Hà Nội')
  })

  it('finds a department by its code and says so when nothing matches, with a way back', async () => {
    const { wrapper } = await open()
    const input = wrapper.get('input[type="search"]')
    await input.setValue('hn')
    await settle()
    expect(names(wrapper)).toHaveLength(1)
    await input.setValue('zzz')
    await settle()
    expect(wrapper.text()).toContain('Không có phòng ban khớp')
    await wrapper.findAll('button').find((item) => item.text() === 'Xoá tìm kiếm')!.trigger('click')
    await settle()
    expect(treeItems(wrapper).length).toBeGreaterThan(1)
  })

  it('keeps the search in the address after a pause, and reads it back on a reload', async () => {
    const { wrapper, router } = await open()
    await wrapper.get('input[type="search"]').setValue('kinh')
    await vi.advanceTimersByTimeAsync(350)
    expect(router.currentRoute.value.query.search).toBe('kinh')
    unmountAll()
    const second = await open(['department.view'], '/organization/departments?search=hr')
    expect((second.wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('hr')
    expect(names(second.wrapper).join('|')).toContain('Nhân sự')
    expect(names(second.wrapper).join('|')).not.toContain('Kinh doanh')
  })
})

describe('DepartmentsPage: what the person may do', () => {
  it('offers no action menu to someone who may only view', async () => {
    const { wrapper } = await open()
    expect(wrapper.findAll('button[aria-label^="Thao tác với phòng ban"]')).toHaveLength(0)
    expect(wrapper.text()).not.toContain('Tạo phòng ban')
  })

  it('puts in the menu of a row only the actions the person has the permission for', async () => {
    const update = await open(['department.view', 'department.update'])
    await update.wrapper.get('button[aria-label="Thao tác với phòng ban Trụ sở"]').trigger('keydown', { key: 'Enter' })
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(menuTexts()).toEqual(['Sửa', 'Chuyển'])
    unmountAll()

    const all = await open(ALL)
    await all.wrapper.get('button[aria-label="Thao tác với phòng ban Trụ sở"]').trigger('keydown', { key: 'Enter' })
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(menuTexts()).toEqual(['Thêm phòng ban con', 'Sửa', 'Chuyển', 'Xoá'])
  })
  it('says the tree is only part of the company for a narrow scope, and not for the whole workspace', async () => {
    const narrow = await open({ 'department.view': 'DEPARTMENT' })
    expect(narrow.wrapper.text()).toContain('Bạn chỉ thấy các phòng ban trong phạm vi của mình')
    unmountAll()
    const wide = await open()
    expect(wide.wrapper.text()).not.toContain('Bạn chỉ thấy các phòng ban trong phạm vi của mình')
  })

  it('offers "no parent" when creating only to someone whose create reaches the whole workspace', async () => {
    const narrow = await open({ 'department.view': 'DEPARTMENT', 'department.create': 'DEPARTMENT' })
    await narrow.wrapper.findAll('button').find((item) => item.text() === 'Tạo phòng ban')!.trigger('click')
    await settle()
    field('Phòng ban cha').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(optionTexts().join('|')).not.toContain('Không có (phòng ban gốc)')
    expect(optionTexts().join('|')).toContain('Trụ sở')
    unmountAll()

    const wide = await open(['department.view', 'department.create'])
    await wide.wrapper.findAll('button').find((item) => item.text() === 'Tạo phòng ban')!.trigger('click')
    await settle()
    expect(dialog()?.textContent).toContain('Không có (phòng ban gốc)')
  })

  it('offers no root when moving to someone whose update reaches only a department', async () => {
    const { wrapper } = await open({ 'department.view': 'DEPARTMENT', 'department.update': 'DEPARTMENT' })
    await act(wrapper, 'Kinh doanh', 'Chuyển')
    await settle()
    field('Phòng ban cha mới').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(optionTexts().join('|')).not.toContain('Không có (phòng ban gốc)')
    // The department itself is not offered as its own parent.
    expect(optionTexts().join('|')).not.toContain('Kinh doanh (SALES)')
    expect(optionTexts().join('|')).toContain('Miền Nam (SOUTH)')
  })

  it('hides the create button for a narrow scope with nothing in reach, since there is nowhere to add', async () => {
    api.tree.mockResolvedValue([])
    const { wrapper } = await open({ 'department.view': 'OWN', 'department.create': 'DEPARTMENT' })
    expect(wrapper.text()).toContain('Không có phòng ban nào trong phạm vi của bạn')
    expect(wrapper.text()).not.toContain('Tạo phòng ban')
  })
})

describe('DepartmentsPage: create', () => {
  it('creates a department at the top and says so', async () => {
    api.create.mockResolvedValue(department({ ...hanoi, id: 'd-new', name: 'Chi nhánh Huế', code: 'HUE' }))
    const { wrapper } = await open(ALL)
    await wrapper.findAll('button').find((item) => item.text() === 'Tạo phòng ban')!.trigger('click')
    await settle()
    await typeInto(field('Tên phòng ban'), '  Chi nhánh Huế ')
    await typeInto(field('Mã phòng ban'), 'hue')
    expect(field('Mã phòng ban').value).toBe('HUE')
    dialogButton('Tạo phòng ban')!.click()
    await settle()
    expect(api.create).toHaveBeenCalledWith('Chi nhánh Huế', 'HUE', null)
    expect(toast.toasts.value.map((item) => item.message)).toContain('Đã tạo phòng ban Chi nhánh Huế')
    expect(dialog()).toBeNull()
  })

  it('creates under the department whose button was used', async () => {
    api.create.mockResolvedValue(department(south))
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Nhân sự', 'Thêm phòng ban con')
    await settle()
    expect(field('Phòng ban cha').textContent).toContain('Nhân sự')
    await typeInto(field('Tên phòng ban'), 'Tuyển dụng')
    await typeInto(field('Mã phòng ban'), 'REC')
    dialogButton('Tạo phòng ban')!.click()
    await settle()
    expect(api.create).toHaveBeenCalledWith('Tuyển dụng', 'REC', 'd-hr')
  })

  it('checks the fields before sending anything', async () => {
    const { wrapper } = await open(ALL)
    await wrapper.findAll('button').find((item) => item.text() === 'Tạo phòng ban')!.trigger('click')
    await settle()
    await typeInto(field('Mã phòng ban'), 'bad code!')
    dialogButton('Tạo phòng ban')!.click()
    await settle()
    expect(api.create).not.toHaveBeenCalled()
    expect(dialog()?.textContent).toContain('Vui lòng nhập tên')
    expect(dialog()?.textContent).toContain('Mã gồm chữ hoa, chữ số')
  })

  it('puts "code taken" next to the code and keeps what was typed', async () => {
    api.create.mockRejectedValue(apiError(409, 'department_code_taken'))
    const { wrapper } = await open(ALL)
    await wrapper.findAll('button').find((item) => item.text() === 'Tạo phòng ban')!.trigger('click')
    await settle()
    await typeInto(field('Tên phòng ban'), 'Kế toán')
    await typeInto(field('Mã phòng ban'), 'HR')
    dialogButton('Tạo phòng ban')!.click()
    await settle()
    expect(dialog()?.textContent).toContain('Mã này đã được phòng ban khác dùng')
    // On the code field itself, not in the banner at the top of the form.
    expect(field('Mã phòng ban').getAttribute('aria-invalid')).toBe('true')
    expect(field('Tên phòng ban').getAttribute('aria-invalid')).toBeNull()
    expect(dialog()?.querySelector('form > p[role="alert"]')).toBeNull()
    expect(field('Tên phòng ban').value).toBe('Kế toán')
  })

  it('explains a parent that is gone, in the dialog', async () => {
    api.create.mockRejectedValue(apiError(422, 'department_parent_not_found'))
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Nhân sự', 'Thêm phòng ban con')
    await settle()
    await typeInto(field('Tên phòng ban'), 'Tuyển dụng')
    await typeInto(field('Mã phòng ban'), 'REC')
    dialogButton('Tạo phòng ban')!.click()
    await settle()
    expect(dialog()?.querySelector('[role="alert"]')?.textContent).toContain('Phòng ban cha đã không còn')
  })
})

describe('DepartmentsPage: edit', () => {
  it('sends only what changed and keeps Save off until something changed', async () => {
    api.update.mockResolvedValue(department({ ...hq, name: 'Văn phòng chính' }))
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Trụ sở', 'Sửa')
    await settle()
    expect(dialogButton('Lưu thay đổi')!.disabled).toBe(true)
    await typeInto(field('Tên phòng ban'), 'Văn phòng chính')
    expect(dialogButton('Lưu thay đổi')!.disabled).toBe(false)
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(api.update).toHaveBeenCalledWith('d-hq', { name: 'Văn phòng chính' })
    expect(toast.toasts.value.map((item) => item.message)).toContain('Đã cập nhật phòng ban Văn phòng chính')
  })
})

describe('DepartmentsPage: a narrow scope creating from the header', () => {
  const NARROW = { 'department.view': 'DEPARTMENT', 'department.create': 'DEPARTMENT' } as const

  it('starts with no parent chosen, since there is no "top" to fall back on, and asks for one', async () => {
    const { wrapper } = await open({ ...NARROW })
    await wrapper.findAll('button').find((item) => item.text() === 'Tạo phòng ban')!.trigger('click')
    await settle()
    expect(field('Phòng ban cha').textContent).toContain('Chọn phòng ban cha')
    await typeInto(field('Tên phòng ban'), 'Tuyển dụng')
    await typeInto(field('Mã phòng ban'), 'REC')
    dialogButton('Tạo phòng ban')!.click()
    await settle()
    expect(api.create).not.toHaveBeenCalled()
    expect(dialog()?.textContent).toContain('Vui lòng chọn phòng ban cha')
  })

  it('sends the parent that was picked, never a null parent', async () => {
    api.create.mockResolvedValue(department(south))
    const { wrapper } = await open({ ...NARROW })
    await wrapper.findAll('button').find((item) => item.text() === 'Tạo phòng ban')!.trigger('click')
    await settle()
    await typeInto(field('Tên phòng ban'), 'Tuyển dụng')
    await typeInto(field('Mã phòng ban'), 'REC')
    await pick('Phòng ban cha', 'Nhân sự (HR)')
    dialogButton('Tạo phòng ban')!.click()
    await settle()
    expect(api.create).toHaveBeenCalledWith('Tuyển dụng', 'REC', 'd-hr')
  })
})

describe('DepartmentsPage: a dialog the server refuses with something the screen did not expect', () => {
  it.each([
    ['edit', 'Sửa'],
    ['move', 'Chuyển'],
  ])('takes a department that is gone as news in the %s dialog: it closes, says so and reads the tree again', async (kind, action) => {
    const error = apiError(404, 'not_found')
    api.update.mockRejectedValue(error)
    api.move.mockRejectedValue(error)
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Nhân sự', action)
    if (kind === 'edit') await typeInto(field('Tên phòng ban'), 'Nhân lực')
    else await pick('Phòng ban cha mới', 'Chi nhánh Hà Nội')
    dialogButton(kind === 'edit' ? 'Lưu thay đổi' : 'Chuyển')!.click()
    await settle()
    expect(dialog()).toBeNull()
    expect(toast.toasts.value.map((item) => [item.variant, item.message])).toEqual([['info', 'Phòng ban Nhân sự đã được xoá trước đó.']])
    expect(api.tree).toHaveBeenCalledTimes(2)
  })

  it.each([
    ['edit', 409, 'something_new'],
    ['edit', 422, 'something_new'],
    ['move', 409, 'something_new'],
  ])('says something in the %s dialog for a %i with a code it does not know', async (kind, status, code) => {
    api.update.mockRejectedValue(apiError(status, code))
    api.move.mockRejectedValue(apiError(status, code))
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Nhân sự', kind === 'edit' ? 'Sửa' : 'Chuyển')
    if (kind === 'edit') await typeInto(field('Tên phòng ban'), 'Nhân lực')
    else await pick('Phòng ban cha mới', 'Chi nhánh Hà Nội')
    dialogButton(kind === 'edit' ? 'Lưu thay đổi' : 'Chuyển')!.click()
    await settle()
    expect(dialog()?.querySelector('[role="alert"]')?.textContent).toMatch(/Không thực hiện được thao tác này|Không chuyển được phòng ban này/)
    expect(dialog()).not.toBeNull()
  })
})

describe('DepartmentTree: a long and deep tree', () => {
  const chain = (depth: number, parent: string | null = null): ReturnType<typeof node> => node(`n${depth}`, `Cấp ${depth}`, `L${depth}`, parent, depth > 1 ? [chain(depth - 1, `n${depth}`)] : [])

  it('has one button in each row, so the Tab stops do not grow with the actions', async () => {
    const { wrapper } = await open(ALL)
    const rows = treeItems(wrapper)
    expect(wrapper.findAll('[role="treeitem"] button')).toHaveLength(rows.length)
  })

  it('stops moving a department to the right after a few levels, and still tells its real depth', async () => {
    // A chain of eight departments, each inside the one before (the deepest is the first built).
    const top = chain(8)
    const renamed = JSON.parse(JSON.stringify(top)) as typeof top
    api.tree.mockResolvedValue([renamed])
    const { wrapper } = await open()
    await wrapper.findAll('button').find((item) => item.text() === 'Mở hết')!.trigger('click')
    await settle()
    const items = treeItems(wrapper) as unknown as Array<{ attributes: (name: string) => string | undefined }>
    expect(items).toHaveLength(8)
    const padding = items.map((item) => item.attributes('style') ?? '')
    expect(items.map((item) => item.attributes('aria-level'))).toEqual(['1', '2', '3', '4', '5', '6', '7', '8'])
    expect(new Set(padding.slice(-3)).size).toBe(1)
    expect(padding[0]).not.toBe(padding[7])
  })
})

describe('DepartmentsPage: focus after a dialog opened from a row menu', () => {
  const rowButton = () => document.querySelector<HTMLElement>('button[aria-label="Thao tác với phòng ban Nhân sự"]')

  it('goes back to the menu button of the row when the dialog is cancelled', async () => {
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Nhân sự', 'Sửa')
    expect(document.activeElement).not.toBe(rowButton())
    dialogButton('Huỷ')!.click()
    await settle()
    expect(document.activeElement).toBe(rowButton())
  })

  it('goes back to the row after the question about deleting is answered no', async () => {
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Nhân sự', 'Xoá')
    bodyButton('Huỷ')!.click()
    await settle()
    expect(document.activeElement).toBe(rowButton())
  })

  it('goes to the tree when the department is gone, instead of to nothing', async () => {
    api.remove.mockResolvedValue(undefined)
    const { wrapper, queryClient } = await open(ALL)
    await act(wrapper, 'Nhân sự', 'Xoá')
    api.tree.mockResolvedValue([{ ...hq, children: [sales] }, hanoi])
    bodyButton('Xoá phòng ban')!.click()
    await settle()
    await queryClient.invalidateQueries({ queryKey: ['departments'] })
    await settle()
    expect(document.activeElement).not.toBe(document.body)
    expect(document.activeElement?.getAttribute('role')).toBe('treeitem')
  })
})

describe('DepartmentsPage: edit the code only', () => {
  it('leaves the name out of the request when only the code changed', async () => {
    api.update.mockResolvedValue(department({ ...hq, code: 'HEAD' }))
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Trụ sở', 'Sửa')
    await settle()
    await typeInto(field('Mã phòng ban'), 'head')
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(api.update).toHaveBeenCalledWith('d-hq', { code: 'HEAD' })
  })
})

describe('DepartmentsPage: move', () => {
  it('moves a department under another and says so', async () => {
    api.move.mockResolvedValue(department({ ...sales, parent_id: 'd-hn' }))
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Kinh doanh', 'Chuyển')
    await settle()
    expect(dialogButton('Chuyển')!.disabled).toBe(true)
    await pick('Phòng ban cha mới', 'Chi nhánh Hà Nội')
    dialogButton('Chuyển')!.click()
    await settle()
    expect(api.move).toHaveBeenCalledWith('d-sales', 'd-hn')
    expect(toast.toasts.value.map((item) => item.message)).toContain('Đã chuyển phòng ban Kinh doanh')
  })

  it('sends parent_id null to put a department at the top', async () => {
    api.move.mockResolvedValue(department({ ...sales, parent_id: null }))
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Kinh doanh', 'Chuyển')
    await settle()
    await pick('Phòng ban cha mới', 'Không có (phòng ban gốc)')
    dialogButton('Chuyển')!.click()
    await settle()
    expect(api.move).toHaveBeenCalledWith('d-sales', null)
  })

  it('explains a move into its own sub-department and leaves the dialog open', async () => {
    api.move.mockRejectedValue(apiError(422, 'department_cycle'))
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Kinh doanh', 'Chuyển')
    await settle()
    await pick('Phòng ban cha mới', 'Miền Nam')
    dialogButton('Chuyển')!.click()
    await settle()
    expect(dialog()?.querySelector('[role="alert"]')?.textContent).toContain('Không thể chuyển phòng ban vào chính nó hoặc phòng ban con của nó')
    expect(dialog()).not.toBeNull()
  })
})

describe('DepartmentsPage: delete', () => {
  it('asks first, naming the department, and does nothing when the answer is no', async () => {
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Nhân sự', 'Xoá')
    await settle()
    expect(document.body.textContent).toContain('Xoá phòng ban Nhân sự?')
    bodyButton('Huỷ')!.click()
    await settle()
    expect(api.remove).not.toHaveBeenCalled()
  })

  it('deletes after the answer yes and says so', async () => {
    api.remove.mockResolvedValue(undefined)
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Nhân sự', 'Xoá')
    await settle()
    bodyButton('Xoá phòng ban')!.click()
    await settle()
    expect(api.remove).toHaveBeenCalledWith('d-hr')
    expect(toast.toasts.value.map((item) => item.message)).toContain('Đã xoá phòng ban Nhân sự')
    expect(api.tree).toHaveBeenCalledTimes(2)
  })

  it.each([
    ['department_has_children', 'Phòng ban còn phòng ban con'],
    ['department_has_employees', 'Phòng ban còn nhân viên'],
  ])('tells why a department cannot be deleted (%s)', async (code, words) => {
    api.remove.mockRejectedValue(apiError(409, code))
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Trụ sở', 'Xoá')
    await settle()
    bodyButton('Xoá phòng ban')!.click()
    await settle()
    expect(toast.toasts.value.find((item) => item.variant === 'error')?.message).toContain(words)
  })

  it('takes a department someone else deleted as news, not as an error, and reads the tree again', async () => {
    api.remove.mockRejectedValue(apiError(404, 'not_found'))
    const { wrapper } = await open(ALL)
    await act(wrapper, 'Nhân sự', 'Xoá')
    await settle()
    bodyButton('Xoá phòng ban')!.click()
    await settle()
    expect(toast.toasts.value.map((item) => item.variant)).toEqual(['info'])
    expect(api.tree).toHaveBeenCalledTimes(2)
  })
})
