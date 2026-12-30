import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToast } from '@/composables/useToast'
import ProjectsPage from '@/modules/projects/pages/ProjectsPage.vue'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { projectWorkspacesApi } from '@/modules/projects/services/projectWorkspacesApi'
import { ApiError } from '@/services/http'
import type { DataScope } from '@/types/auth'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { dialog, dialogButton, field, optionTexts, pick, typeInto } from '../../support/organization'
import { ALL, CAN, CAN_ARCHIVED, paged, project, workspace } from '../../support/projects'

vi.mock('@/modules/projects/services/projectsApi', () => ({ projectsApi: { list: vi.fn(), create: vi.fn(), update: vi.fn(), archive: vi.fn(), restore: vi.fn(), remove: vi.fn() } }))
vi.mock('@/modules/projects/services/projectWorkspacesApi', () => ({ projectWorkspacesApi: { list: vi.fn() } }))

const api = vi.mocked(projectsApi)
const workspaces = vi.mocked(projectWorkspacesApi)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const routes = [
  { path: '/projects', name: 'projects', component: ProjectsPage, meta: { titleKey: 'menu.projects' } },
  { path: '/projects/:id', name: 'project', component: { render: () => null } },
]
const FULL: Record<string, DataScope> = { 'project.view': 'TENANT', 'project.create': 'TENANT', 'project_workspace.view': 'TENANT' }
const open = (path = '/projects', permissions = FULL) => mountPage(routes, path, permissions)
const apiError = (status: number, code: string, fields: Record<string, string[]> = {}) => new ApiError({ status, code, message: code, fields })
const press = async (button: HTMLElement | null | undefined) => {
  if (button == null) throw new Error('No such button')
  button.click()
  await settle()
}
const labelled = (label: string) => document.querySelector<HTMLButtonElement>(`button[aria-label="${label}"]`)

const APP = project({ abilities: CAN })
const OLD = project({ id: 'p-old', code: 'OLD', name: 'Bản cũ', status: 'ARCHIVED', workspace_id: 'w-unseen', abilities: CAN_ARCHIVED })
const MOBILE = workspace({ abilities: ALL })
const WEB = workspace({ id: 'w-web', name: 'Trang web' })
const BASE = { page: 1, per_page: 20, sort: 'name' }

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.list.mockResolvedValue(paged([APP, OLD]))
  workspaces.list.mockResolvedValue(paged([MOBILE, WEB]))
})
afterEach(unmountAll)

describe('ProjectsPage: the list', () => {
  it('names the workspace of each project and offers what the API allows on that row', async () => {
    const { wrapper } = await open()
    const rows = wrapper.findAll('tbody tr')
    expect(rows[0]?.get('a').attributes('href')).toBe('/projects/p-app')
    expect(rows[0]?.text()).toContain('Ứng dụng di động')
    expect(rows[1]?.text()).toContain('—')
    expect(rows.map((row) => row.findAll('button').map((button) => button.attributes('aria-label')))).toEqual([
      ['Sửa dự án Ứng dụng khách hàng', 'Lưu trữ dự án Ứng dụng khách hàng', 'Xoá dự án Ứng dụng khách hàng'],
      ['Khôi phục dự án Bản cũ', 'Xoá dự án Bản cũ'],
    ])
  })

  it('leaves archived projects out until a status is chosen, and keeps every choice in the address', async () => {
    const { router } = await open('/projects?page=3')
    expect(api.list).toHaveBeenLastCalledWith({ ...BASE, page: 3, 'filter[archived]': 'false' })
    await pick('Trạng thái', 'Đã lưu trữ')
    await pick('Không gian', 'Trang web')
    expect(router.currentRoute.value.query).toEqual({ 'filter[status]': 'ARCHIVED', 'filter[workspace_id]': 'w-web' })
    expect(api.list).toHaveBeenLastCalledWith({ ...BASE, 'filter[status]': 'ARCHIVED', 'filter[workspace_id]': 'w-web' })
    await press(bodyButton('Đặt lại'))
    expect(router.currentRoute.value.query).toEqual({})
  })

  it('takes a status the API does not know as none', async () => {
    await open('/projects?filter[status]=LOST')
    expect(api.list).toHaveBeenCalledWith({ ...BASE, 'filter[archived]': 'false' })
  })

  it('does without the workspaces when the person may not see them', async () => {
    const { wrapper } = await open('/projects', { 'project.view': 'PARTICIPANT', 'project.create': 'PARTICIPANT' })
    expect(workspaces.list).not.toHaveBeenCalled()
    expect(wrapper.findAll('thead th').map((cell) => cell.text())).not.toContain('Không gian')
    expect(bodyButton('Tạo dự án')).toBeUndefined()
  })

  it('waits for the names of the workspaces instead of saying there is none, and says so when they cannot be read', async () => {
    let fail: (error: unknown) => void = () => {}
    workspaces.list.mockReturnValue(new Promise((_, reject) => (fail = reject)))
    const { wrapper } = await open()
    const cell = () => wrapper.findAll('tbody tr')[0]!.findAll('td')[1]!
    expect(wrapper.findAll('tbody tr')[0]!.text()).toContain('Ứng dụng khách hàng')
    expect(cell().text()).toBe('')
    fail(apiError(403, 'forbidden'))
    await settle()
    expect(cell().text()).toBe('—')
  })

  it('reads every page of the workspaces, to name and offer them all', async () => {
    workspaces.list.mockImplementation(({ page }) => Promise.resolve(paged([page === 1 ? WEB : MOBILE], { total: 101 })))
    const { wrapper } = await open()
    expect(workspaces.list.mock.calls.map(([params]) => params)).toEqual([{ page: 1, per_page: 100, sort: 'name' }, { page: 2, per_page: 100, sort: 'name' }])
    expect(wrapper.find('tbody').text()).toContain('Ứng dụng di động')
  })

  it.each([
    ['who may create', FULL, [MOBILE], '/projects', 'Tạo dự án đầu tiên'],
    ['with no workspace to create in', FULL, [], '/projects', 'Hãy tạo không gian trước'],
    ['who was not added anywhere', { 'project.view': 'PARTICIPANT' }, [], '/projects', 'Bạn chưa được thêm vào dự án nào'],
    ['whose filter fits nothing', FULL, [MOBILE], '/projects?filter[q]=zz', 'Không có dự án khớp'],
  ] as [string, Record<string, DataScope>, (typeof MOBILE)[], string, string][])('explains an empty list to someone %s', async (_who, permissions, seen, path, words) => {
    api.list.mockResolvedValue(paged([]))
    workspaces.list.mockResolvedValue(paged(seen))
    expect((await open(path, permissions)).wrapper.text()).toContain(words)
  })
})

describe('ProjectsPage: create and edit', () => {
  it('creates straight in the one workspace that is open to the person, then shows the project', async () => {
    api.create.mockResolvedValue(project({ id: 'p-new', name: 'Mới' }))
    const { router } = await open()
    await press(bodyButton('Tạo dự án'))
    expect(dialog()!.textContent).toContain('trong không gian Ứng dụng di động')
    await typeInto(field('Tên'), 'Mới')
    await typeInto(field('Mã'), 'new')
    await press(dialogButton('Tạo dự án'))
    expect(api.create).toHaveBeenCalledWith({ workspace_id: 'w-mobile', code: 'NEW', name: 'Mới', description: null })
    expect(router.currentRoute.value.fullPath).toBe('/projects/p-new')
    expect(toasts()).toEqual(['Đã tạo dự án Mới'])
  })

  it('asks which workspace when several are open, offering only those, and says what is missing or taken', async () => {
    workspaces.list.mockResolvedValue(paged([MOBILE, WEB, workspace({ id: 'w-ops', name: 'Vận hành', abilities: ALL })]))
    api.create.mockRejectedValueOnce(apiError(409, 'project_code_taken'))
    await open()
    await press(bodyButton('Tạo dự án'))
    await press(dialogButton('Tạo dự án'))
    for (const words of ['Vui lòng chọn không gian dự án', 'Vui lòng nhập tên dự án', 'Vui lòng nhập mã']) expect(dialog()!.textContent).toContain(words)
    expect(api.create).not.toHaveBeenCalled()
    field('Không gian dự án').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await settle()
    expect(optionTexts()).toEqual(['Ứng dụng di động', 'Vận hành'])
    await pick('Không gian dự án', 'Vận hành').catch(() => undefined)
    await typeInto(field('Tên'), 'Mới')
    await typeInto(field('Mã'), 'APP')
    await press(dialogButton('Tạo dự án'))
    expect(api.create).toHaveBeenCalledWith({ workspace_id: 'w-ops', code: 'APP', name: 'Mới', description: null })
    expect(field('Mã').getAttribute('aria-invalid')).toBe('true')
    expect(dialog()!.textContent).toContain('Mã này đã được một dự án khác dùng')
  })

  it('edits the name and description only, sending what changed', async () => {
    api.update.mockResolvedValue(APP)
    await open()
    await press(labelled('Sửa dự án Ứng dụng khách hàng'))
    expect([...dialog()!.querySelectorAll('label')].map((label) => label.textContent?.replace('*', '').trim())).toEqual(['Tên', 'Mô tả'])
    expect(dialogButton('Lưu thay đổi')!.disabled).toBe(true)
    await typeInto(field('Mô tả'), 'Ghi chú')
    await press(dialogButton('Lưu thay đổi'))
    expect(api.update).toHaveBeenCalledWith('p-app', { description: 'Ghi chú' })
  })

  it('explains in the dialog that the project was archived meanwhile', async () => {
    api.update.mockRejectedValue(apiError(409, 'project_archived'))
    await open()
    await press(labelled('Sửa dự án Ứng dụng khách hàng'))
    await typeInto(field('Tên'), 'Khác')
    await press(dialogButton('Lưu thay đổi'))
    expect(dialog()!.querySelector('[role="alert"]')!.textContent).toContain('Hãy khôi phục trước')
  })
})

describe('ProjectsPage: archive, restore, delete', () => {
  it('archives only after the question', async () => {
    await open()
    await press(labelled('Lưu trữ dự án Ứng dụng khách hàng'))
    await press(bodyButton('Huỷ'))
    expect(api.archive).not.toHaveBeenCalled()
    await press(labelled('Lưu trữ dự án Ứng dụng khách hàng'))
    await press(bodyButton('Lưu trữ'))
    expect(api.archive).toHaveBeenCalledWith('p-app')
    expect(api.list).toHaveBeenCalledTimes(2)
    expect(toasts()).toEqual(['Đã lưu trữ dự án Ứng dụng khách hàng'])
  })

  it('restores at once; when someone was first, says so and shows the state it is in', async () => {
    api.restore.mockRejectedValue(apiError(409, 'project_not_archived'))
    await open()
    await press(labelled('Khôi phục dự án Bản cũ'))
    expect(api.restore).toHaveBeenCalledWith('p-old')
    expect(toasts()).toEqual(['Dự án không còn ở trạng thái lưu trữ.'])
    expect(api.list).toHaveBeenCalledTimes(2)
  })

  it('deletes only after the question, going back a page with the last row of it', async () => {
    api.list.mockResolvedValue(paged([APP], { total: 21, current_page: 2 }))
    const { router } = await open('/projects?page=2')
    await press(labelled('Xoá dự án Ứng dụng khách hàng'))
    await press(bodyButton('Huỷ'))
    expect(api.remove).not.toHaveBeenCalled()
    await press(labelled('Xoá dự án Ứng dụng khách hàng'))
    await press(bodyButton('Xoá dự án'))
    expect(api.remove).toHaveBeenCalledWith('p-app')
    expect(router.currentRoute.value.query.page).toBeUndefined()
  })

  it('catches up when someone else deleted it first', async () => {
    api.remove.mockRejectedValue(apiError(404, 'not_found'))
    await open()
    await press(labelled('Xoá dự án Ứng dụng khách hàng'))
    await press(bodyButton('Xoá dự án'))
    expect(toasts()[0]).toContain('không còn nữa')
    expect(api.list).toHaveBeenCalledTimes(2)
  })
})
