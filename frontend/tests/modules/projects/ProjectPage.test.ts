import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuth } from '@/composables/useAuth'
import { useToast } from '@/composables/useToast'
import ProjectPage from '@/modules/projects/pages/ProjectPage.vue'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { projectWorkspacesApi } from '@/modules/projects/services/projectWorkspacesApi'
import { tasksApi } from '@/modules/projects/services/tasksApi'
import type { ProjectStatus } from '@/modules/projects/types'
import { ApiError } from '@/services/http'
import type { DataScope } from '@/types/auth'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { dialog, dialogButton, menuTexts, optionTexts, pick } from '../../support/organization'
import { CAN, CAN_ARCHIVED, candidate, paged, project, projectMember, workspace } from '../../support/projects'

vi.mock('@/modules/projects/services/projectsApi', () => ({
  projectsApi: { get: vi.fn(), update: vi.fn(), changeStatus: vi.fn(), archive: vi.fn(), restore: vi.fn(), remove: vi.fn(), members: vi.fn(), candidates: vi.fn(), addMember: vi.fn(), changeRole: vi.fn(), removeMember: vi.fn(), columns: vi.fn(), sprints: vi.fn() },
}))
vi.mock('@/modules/projects/services/tasksApi', () => ({ tasksApi: { list: vi.fn() } }))
vi.mock('@/modules/projects/services/projectWorkspacesApi', () => ({ projectWorkspacesApi: { list: vi.fn() } }))

const api = vi.mocked(projectsApi)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const blank = { render: () => null }
const routes = [
  { path: '/projects', name: 'projects', component: blank },
  { path: '/projects/:id', name: 'project', component: ProjectPage },
  { path: '/project-workspaces/:id', name: 'project-workspace', component: blank },
]
const FULL: Record<string, DataScope> = { 'project.view': 'TENANT', 'project_workspace.view': 'TENANT' }
const PARTICIPANT: Record<string, DataScope> = { 'project.view': 'PARTICIPANT', 'project.manage_members': 'PARTICIPANT' }
const apiError = (status: number, code: string) => new ApiError({ status, code, message: code, fields: {} })

async function open(permissions = FULL, query = '?tab=members') {
  const page = await mountPage(routes, `/projects/p-app${query}`, permissions)
  useAuth().user = { id: 'u-me', email: 'toi@acme.test', full_name: 'Nguyễn Văn Tôi', avatar_url: null, status: 'ACTIVE' }
  await settle()
  return page
}
const labelled = (label: string) => document.querySelector<HTMLButtonElement>(`button[aria-label="${label}"]`)
const press = async (button: HTMLElement | null | undefined) => {
  if (button == null) throw new Error('No such button')
  button.click()
  await settle()
}
const tick = () => new Promise((resolve) => setTimeout(resolve, 0))
async function openMenu(trigger: HTMLElement | null | undefined): Promise<void> {
  if (trigger == null) throw new Error('No such menu')
  trigger.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
  await tick()
  await settle()
}
async function choose(text: string): Promise<void> {
  await press([...document.querySelectorAll<HTMLElement>('[role="menuitem"]')].find((item) => item.textContent?.trim() === text))
  await tick()
  await settle()
}

const ME = projectMember({ user_id: 'u-me', full_name: 'Nguyễn Văn Tôi', role: 'MANAGER' })

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.get.mockResolvedValue(project({ status: 'ACTIVE', description: 'Bản 2.0', abilities: CAN }))
  api.members.mockResolvedValue(paged([ME, projectMember()]))
  api.candidates.mockResolvedValue(paged([candidate('u-cuong', 'Lê Cường')]))
  api.sprints.mockResolvedValue(paged([]))
  vi.mocked(tasksApi).list.mockResolvedValue(paged([]))
  vi.mocked(projectWorkspacesApi).list.mockResolvedValue(paged([workspace()]))
})
afterEach(unmountAll)

describe('ProjectPage: the project', () => {
  it('shows what it is, with the way to its workspace, and its people', async () => {
    const { wrapper } = await open()
    expect(wrapper.get('h1').text()).toBe('Ứng dụng khách hàng')
    expect(wrapper.get('dl').text()).toContain('Đang hoạt động')
    expect(wrapper.get('dl a').attributes('href')).toBe('/project-workspaces/w-mobile')
    expect(api.members).toHaveBeenCalledWith('p-app', { page: 1, per_page: 20, sort: 'created_at' })
    expect(wrapper.get('tbody').text()).toContain('Quản lý dự án')
  })

  it.each([
    ['PLANNED', ['Bắt đầu dự án']],
    ['ACTIVE', ['Tạm dừng', 'Đánh dấu hoàn thành']],
    ['ON_HOLD', ['Tiếp tục dự án']],
    ['COMPLETED', ['Mở lại dự án']],
  ] as [ProjectStatus, string[]][])('offers from %s only the statuses it can go to', async (status, moves) => {
    api.get.mockResolvedValue(project({ status, abilities: CAN }))
    await open()
    await openMenu(bodyButton('Đổi trạng thái'))
    expect(menuTexts()).toEqual(moves)
  })

  it('moves it and reads it again; a refusal says the status had changed and shows the new one', async () => {
    await open()
    await openMenu(bodyButton('Đổi trạng thái'))
    await choose('Tạm dừng')
    expect(api.changeStatus).toHaveBeenCalledWith('p-app', 'ON_HOLD')
    expect(api.get).toHaveBeenCalledTimes(2)
    expect(toasts()).toEqual(['Ứng dụng khách hàng chuyển sang trạng thái Tạm dừng'])
    toast.clear()
    api.changeStatus.mockRejectedValue(apiError(409, 'project_status_invalid'))
    await openMenu(bodyButton('Đổi trạng thái'))
    await choose('Đánh dấu hoàn thành')
    expect(toasts()[0]).toContain('vừa được người khác đổi')
    expect(api.get).toHaveBeenCalledTimes(3)
  })

  it('archives from the other actions, after the question', async () => {
    await open()
    await openMenu(labelled('Thao tác khác'))
    expect(menuTexts()).toEqual(['Lưu trữ', 'Xoá'])
    await choose('Lưu trữ')
    expect(api.archive).not.toHaveBeenCalled()
    await press(bodyButton('Lưu trữ'))
    expect(api.archive).toHaveBeenCalledWith('p-app')
  })

  it('only lets an archived project be looked at, restored or deleted', async () => {
    api.get.mockResolvedValue(project({ status: 'ARCHIVED', status_before_archive: 'COMPLETED', abilities: CAN_ARCHIVED }))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Khôi phục sẽ đưa về trạng thái Hoàn thành')
    for (const text of ['Đổi trạng thái', 'Sửa', 'Thêm người']) expect(bodyButton(text), text).toBeUndefined()
    expect(document.querySelectorAll('tbody button')).toHaveLength(0)
    await openMenu(labelled('Thao tác khác'))
    expect(menuTexts()).toEqual(['Xoá'])
    await press(bodyButton('Khôi phục'))
    expect(api.restore).toHaveBeenCalledWith('p-app')
  })

  it('offers no action to someone who only looks', async () => {
    api.get.mockResolvedValue(project())
    await open()
    for (const text of ['Đổi trạng thái', 'Sửa', 'Thêm người']) expect(bodyButton(text), text).toBeUndefined()
    expect(labelled('Thao tác khác')).toBeNull()
  })

  it('goes to the list after deleting, without asking for the project again', async () => {
    const { router } = await open()
    await openMenu(labelled('Thao tác khác'))
    await choose('Xoá')
    await press(bodyButton('Xoá dự án'))
    expect(api.remove).toHaveBeenCalledWith('p-app')
    expect(router.currentRoute.value.name).toBe('projects')
    expect(api.get).toHaveBeenCalledTimes(1)
  })

  it.each([
    [404, 'Không tìm thấy dự án'],
    [403, 'Bạn không xem được dự án này'],
  ])('answers a %i with words and a way back', async (status, words) => {
    api.get.mockRejectedValue(apiError(status, 'x'))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain(words)
    expect(wrapper.get('a').attributes('href')).toBe('/projects')
  })
})

describe('ProjectPage: tabs', () => {
  const TASKS = { ...FULL, 'task.view': 'TENANT' } as Record<string, DataScope>
  const tabs = () => [...document.querySelectorAll('[role="tab"]')].map((tab) => `${tab.getAttribute('aria-selected') === 'true' ? '*' : ''}${tab.textContent?.trim()}`)
  const go = async (name: string) => {
    const tab = [...document.querySelectorAll<HTMLElement>('[role="tab"]')].find((item) => item.textContent?.trim() === name)
    tab!.dispatchEvent(new MouseEvent('mousedown', { bubbles: true, button: 0 }))
    await settle()
  }

  it.each(['', '?tab=nonsense'])('opens the list of the tasks first (%s)', async (query) => {
    await open(TASKS, query)
    expect(tabs()).toEqual(['*Danh sách', 'Bảng', 'Sprint', 'Thành viên'])
    expect(api.members).not.toHaveBeenCalledWith('p-app', expect.objectContaining({ per_page: 20 }))
  })

  it('still opens the people from a link to them', async () => {
    await open(TASKS, '?tab=members')
    expect(tabs()).toContain('*Thành viên')
  })

  it('has no tasks for someone who may not see any, and opens the people', async () => {
    await open(FULL, '?tab=list')
    expect(tabs()).toEqual(['Sprint', '*Thành viên'])
    expect(tasksApi.list).not.toHaveBeenCalled()
  })

  it('keeps the filters of the tasks from tab to tab, but not the page and the sort', async () => {
    const { router } = await open(TASKS, '?filter[status]=DONE&page=2&sort=title')
    await go('Thành viên')
    expect(router.currentRoute.value.query).toEqual({ tab: 'members', 'filter[status]': 'DONE' })
    await press([...document.querySelectorAll<HTMLElement>('th button')].find((item) => item.textContent?.trim() === 'Vai trò'))
    expect(router.currentRoute.value.query).toEqual({ tab: 'members', sort: 'role', 'filter[status]': 'DONE' })
    await go('Danh sách')
    expect(router.currentRoute.value.query).toEqual({ 'filter[status]': 'DONE' })
    expect(vi.mocked(tasksApi).list).toHaveBeenLastCalledWith({ page: 1, per_page: 20, sort: '-number', 'filter[status]': 'DONE', 'filter[project_id]': 'p-app' })
  })
})

describe('ProjectPage: people', () => {
  it('adds people of the workspace with a role of the project, and leads to the workspace for the others', async () => {
    api.addMember.mockResolvedValue(projectMember())
    await open()
    await press(bodyButton('Thêm người'))
    expect(api.candidates).toHaveBeenCalledWith('p-app', { page: 1, per_page: 20 })
    expect(dialog()!.querySelector('a')!.getAttribute('href')).toBe('/project-workspaces/w-mobile?tab=members')
    await pick('Vai trò của người được thêm', 'Quản lý dự án')
    await press(labelled('Thêm Lê Cường'))
    expect(api.addMember).toHaveBeenCalledWith('p-app', 'u-cuong', 'MANAGER')
    expect(dialog()!.textContent).toContain('Đã thêm: Quản lý dự án')
  })

  it.each([
    ['project_member_exists', 'Lê Cường: đã ở trong dự án này.'],
    ['project_member_not_in_workspace', 'Lê Cường: không còn hoạt động trong không gian của dự án.'],
    ['project_archived', 'Lê Cường: Dự án đã được lưu trữ'],
  ])('explains %s next to the name', async (code, words) => {
    api.addMember.mockRejectedValue(apiError(409, code))
    await open()
    await press(bodyButton('Thêm người'))
    await press(labelled('Thêm Lê Cường'))
    expect(dialog()!.querySelector('[role="alert"]')!.textContent).toContain(words)
  })

  it('changes a role among those of the project, warning a manager who steps down', async () => {
    api.changeRole.mockResolvedValue(projectMember())
    await open(PARTICIPANT)
    await press(labelled('Đổi vai trò của Nguyễn Văn Tôi'))
    document.querySelector('[role="dialog"] [role="combobox"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await tick()
    expect(optionTexts()).toEqual(['Quản lý dự án', 'Thành viên', 'Người xem'])
    await pick('Vai trò', 'Người xem')
    expect(dialog()!.textContent).toContain('Nếu không phải chủ không gian')
    await press(dialogButton('Lưu thay đổi'))
    expect(api.changeRole).toHaveBeenCalledWith('p-app', 'u-me', 'VIEWER')
  })

  it('does not warn someone who manages every project of the tenant', async () => {
    await open({ ...FULL, 'project.manage_members': 'TENANT' })
    await press(labelled('Đổi vai trò của Nguyễn Văn Tôi'))
    await pick('Vai trò', 'Người xem')
    expect(dialog()!.textContent).not.toContain('Nếu không phải chủ không gian')
  })

  it.each([
    ['PARTICIPANT', PARTICIPANT, 'projects', 1],
    ['TENANT', FULL, 'project', 2],
  ] as const)('after leaving with the scope %s, opens %s and does not ask for what may no longer be theirs', async (_scope, permissions, name, reads) => {
    const { router } = await open(permissions)
    await press(labelled('Rời dự án'))
    await press(bodyButton('Rời dự án'))
    expect(api.removeMember).toHaveBeenCalledWith('p-app', 'u-me')
    expect(router.currentRoute.value.name).toBe(name)
    expect(api.get).toHaveBeenCalledTimes(reads)
  })
})
