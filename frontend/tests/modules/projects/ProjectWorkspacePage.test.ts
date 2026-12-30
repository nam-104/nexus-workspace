import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuth } from '@/composables/useAuth'
import { useToast } from '@/composables/useToast'
import ProjectWorkspacePage from '@/modules/projects/pages/ProjectWorkspacePage.vue'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { projectWorkspacesApi } from '@/modules/projects/services/projectWorkspacesApi'
import { ApiError } from '@/services/http'
import type { DataScope } from '@/types/auth'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { dialog, dialogButton, field, pick, typeInto } from '../../support/organization'
import { ALL, candidate, paged, project, workspace, workspaceMember } from '../../support/projects'

vi.mock('@/modules/projects/services/projectWorkspacesApi', () => ({
  projectWorkspacesApi: { get: vi.fn(), update: vi.fn(), remove: vi.fn(), members: vi.fn(), candidates: vi.fn(), addMember: vi.fn(), changeRole: vi.fn(), removeMember: vi.fn() },
}))
vi.mock('@/modules/projects/services/projectsApi', () => ({ projectsApi: { list: vi.fn(), create: vi.fn() } }))

const api = vi.mocked(projectWorkspacesApi)
const projects = vi.mocked(projectsApi)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const blank = { render: () => null }
const routes = [
  { path: '/project-workspaces', name: 'project-workspaces', component: blank },
  { path: '/project-workspaces/:id', name: 'project-workspace', component: ProjectWorkspacePage },
  { path: '/projects/:id', name: 'project', component: blank },
]
const FULL: Record<string, DataScope> = { 'project_workspace.view': 'TENANT', 'project.view': 'TENANT' }
const PARTICIPANT: Record<string, DataScope> = { 'project_workspace.view': 'PARTICIPANT', 'project.view': 'PARTICIPANT' }
const PAGE = '/project-workspaces/w-mobile'
const MEMBERS = `${PAGE}?tab=members`
const apiError = (status: number, code: string) => new ApiError({ status, code, message: code, fields: {} })

async function open(path = PAGE, permissions = FULL) {
  const page = await mountPage(routes, path, permissions)
  useAuth().user = { id: 'u-me', email: 'toi@acme.test', full_name: 'Nguyễn Văn Tôi', avatar_url: null, status: 'ACTIVE' }
  await settle()
  return page
}
const labelled = (label: string) => document.querySelector<HTMLButtonElement>(`button[aria-label="${label}"]`)
const press = async (button: HTMLButtonElement | null | undefined) => {
  if (button == null) throw new Error('No such button')
  button.click()
  await settle()
}

const ME = workspaceMember({ user_id: 'u-me', full_name: 'Nguyễn Văn Tôi', role: 'OWNER' })

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.get.mockResolvedValue(workspace({ abilities: ALL }))
  api.members.mockResolvedValue(paged([ME, workspaceMember()]))
  api.candidates.mockResolvedValue(paged([candidate('u-cuong', 'Lê Cường'), candidate('u-dung', 'Phạm Dung')]))
  projects.list.mockResolvedValue(paged([project()]))
})
afterEach(unmountAll)

describe('ProjectWorkspacePage: the workspace', () => {
  it('shows what it is, and its projects that are not archived', async () => {
    const { wrapper } = await open()
    expect(wrapper.get('h1').text()).toBe('Ứng dụng di động')
    expect(wrapper.text()).toContain('MOBILE')
    expect(projects.list).toHaveBeenCalledWith({ page: 1, per_page: 20, sort: 'name', 'filter[workspace_id]': 'w-mobile', 'filter[archived]': 'false' })
    expect(wrapper.get('tbody a').attributes('href')).toBe('/projects/p-app')
    expect(wrapper.get('tbody').text()).toContain('Tạm dừng')
    expect(api.members).not.toHaveBeenCalled()
  })

  it('shows archived projects when asked, and keeps that in the address', async () => {
    const { router } = await open()
    await pick('Hiển thị', 'Dự án đã lưu trữ')
    expect(router.currentRoute.value.query['filter[archived]']).toBe('true')
    expect(projects.list).toHaveBeenLastCalledWith(expect.objectContaining({ 'filter[archived]': 'true' }))
  })

  it('says the list holds only what the person may see when their scope is narrower', async () => {
    projects.list.mockResolvedValue(paged([]))
    expect((await open(PAGE, PARTICIPANT)).wrapper.text()).toContain('Chỉ hiện các dự án bạn được xem')
    unmountAll()
    expect((await open()).wrapper.text()).not.toContain('Chỉ hiện các dự án bạn được xem')
  })

  it('creates a project in this workspace and opens it, only when the API allows', async () => {
    projects.create.mockResolvedValue(project({ id: 'p-new', name: 'Mới' }))
    const { router } = await open()
    await press(bodyButton('Tạo dự án'))
    await typeInto(field('Tên'), 'Mới')
    await typeInto(field('Mã'), 'NEW')
    await press(dialogButton('Tạo dự án'))
    expect(projects.create).toHaveBeenCalledWith({ workspace_id: 'w-mobile', code: 'NEW', name: 'Mới', description: null })
    expect(router.currentRoute.value.fullPath).toBe('/projects/p-new')
    unmountAll()
    api.get.mockResolvedValue(workspace())
    await open()
    expect(bodyButton('Tạo dự án')).toBeUndefined()
  })

  it('has only the people without project.view, and asks for no project', async () => {
    const { wrapper } = await open(PAGE, { 'project_workspace.view': 'TENANT' })
    expect(wrapper.findAll('[role="tab"]').map((tab) => tab.text())).toEqual(['Thành viên'])
    expect(projects.list).not.toHaveBeenCalled()
    expect(api.members).toHaveBeenCalled()
  })

  it('drops the page and filters of one tab when the other opens', async () => {
    const { wrapper, router } = await open(`${PAGE}?page=2&filter[q]=app`)
    await wrapper.findAll('[role="tab"]')[1]!.trigger('mousedown', { button: 0 })
    await settle()
    expect(router.currentRoute.value.query).toEqual({ tab: 'members' })
    expect(api.members).toHaveBeenCalledWith('w-mobile', { page: 1, per_page: 20, sort: 'created_at' })
  })

  it('offers no action the API does not allow', async () => {
    api.get.mockResolvedValue(workspace())
    await open(MEMBERS)
    for (const text of ['Sửa', 'Xoá', 'Thêm người']) expect(bodyButton(text), text).toBeUndefined()
    expect(document.querySelectorAll('tbody button')).toHaveLength(0)
  })

  it.each([
    [404, 'Không tìm thấy không gian dự án'],
    [403, 'Bạn không xem được không gian này'],
  ])('answers a %i with words and a way back', async (status, words) => {
    api.get.mockRejectedValue(apiError(status, 'x'))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain(words)
    expect(wrapper.get('a').attributes('href')).toBe('/project-workspaces')
  })

  it('offers a retry when the server is in trouble', async () => {
    api.get.mockRejectedValueOnce(apiError(500, 'server_error'))
    const { wrapper } = await open()
    await press(bodyButton('Thử lại'))
    expect(wrapper.get('h1').text()).toBe('Ứng dụng di động')
  })

  it('goes back to the list after deleting, without asking for the workspace again', async () => {
    const { router } = await open()
    await press(bodyButton('Xoá'))
    await press(bodyButton('Xoá không gian'))
    expect(api.remove).toHaveBeenCalledWith('w-mobile')
    expect(router.currentRoute.value.name).toBe('project-workspaces')
    expect(api.get).toHaveBeenCalledTimes(1)
  })
})

describe('ProjectWorkspacePage: people', () => {
  it('lists them with role and status, marks the person themselves, and gives no address', async () => {
    api.members.mockResolvedValue(paged([ME, workspaceMember({ status: 'SUSPENDED' })]))
    const { wrapper } = await open(MEMBERS)
    const rows = wrapper.findAll('tbody tr')
    expect(rows[0]?.text()).toContain('(bạn)')
    expect(rows[0]?.text()).toContain('Chủ không gian')
    expect(rows[1]?.text()).not.toContain('(bạn)')
    expect(rows[1]?.text()).toContain('Tạm khoá')
    expect(wrapper.text()).not.toContain('@')
  })

  it('adds several in a row with the role chosen, and marks them without moving the list', async () => {
    api.addMember.mockResolvedValue(workspaceMember())
    await open(MEMBERS)
    await press(bodyButton('Thêm người'))
    expect(api.candidates).toHaveBeenCalledWith('w-mobile', { page: 1, per_page: 20 })
    await press(labelled('Thêm Lê Cường'))
    await pick('Vai trò của người được thêm', 'Người xem')
    await press(labelled('Thêm Phạm Dung'))
    expect(api.addMember.mock.calls).toEqual([['w-mobile', 'u-cuong', 'MEMBER'], ['w-mobile', 'u-dung', 'VIEWER']])
    expect(dialog()!.textContent).toContain('Đã thêm: Thành viên')
    expect(dialog()!.textContent).toContain('Đã thêm: Người xem')
    expect(api.candidates).toHaveBeenCalledTimes(1)
    expect(api.members.mock.calls.length).toBeGreaterThan(1)
  })

  it('names the person a refusal is about and asks for the list again', async () => {
    api.addMember.mockRejectedValue(apiError(409, 'workspace_member_exists'))
    await open(MEMBERS)
    await press(bodyButton('Thêm người'))
    await press(labelled('Thêm Lê Cường'))
    expect(dialog()!.querySelector('[role="alert"]')!.textContent).toBe('Lê Cường: đã ở trong không gian này.')
    expect(api.candidates).toHaveBeenCalledTimes(2)
  })

  describe('over time', () => {
    beforeEach(() => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] }))
    afterEach(() => vi.useRealTimers())

    it('searches people by name after a pause and says when there are more than shown', async () => {
      api.candidates.mockResolvedValue(paged([candidate('u-cuong', 'Lê Cường')], { total: 45 }))
      await open(MEMBERS)
      await press(bodyButton('Thêm người'))
      expect(dialog()!.textContent).toContain('Đang hiện 20 trong 45 người')
      await typeInto(field('Tìm theo họ tên'), ' cường ')
      expect(api.candidates).toHaveBeenCalledTimes(1)
      await vi.advanceTimersByTimeAsync(350)
      await settle()
      expect(api.candidates).toHaveBeenLastCalledWith('w-mobile', { page: 1, per_page: 20, 'filter[q]': 'cường' })
    })
  })

  it('changes a role only to another one', async () => {
    api.changeRole.mockResolvedValue(workspaceMember({ role: 'VIEWER' }))
    await open(MEMBERS)
    await press(labelled('Đổi vai trò của Trần Thị Bình'))
    expect(dialogButton('Lưu thay đổi')!.disabled).toBe(true)
    await pick('Vai trò', 'Người xem')
    await press(dialogButton('Lưu thay đổi'))
    expect(api.changeRole).toHaveBeenCalledWith('w-mobile', 'u-binh', 'VIEWER')
    expect(toasts()).toEqual(['Trần Thị Bình giờ có vai trò Người xem'])
  })

  it('warns an owner who steps down, and explains in the dialog that the last one cannot', async () => {
    api.changeRole.mockRejectedValue(apiError(409, 'workspace_last_owner'))
    await open(MEMBERS)
    await press(labelled('Đổi vai trò của Nguyễn Văn Tôi'))
    expect(dialog()!.textContent).not.toContain('Bạn sẽ không còn quản lý được')
    await pick('Vai trò', 'Thành viên')
    expect(dialog()!.textContent).toContain('Bạn sẽ không còn quản lý được')
    await press(dialogButton('Lưu thay đổi'))
    expect(dialog()!.querySelector('[role="alert"]')!.textContent).toContain('ít nhất một chủ')
  })

  it('does not warn someone who manages every workspace of the tenant: they keep doing so without the role', async () => {
    await open(MEMBERS, { ...FULL, 'project_workspace.manage_members': 'TENANT' })
    await press(labelled('Đổi vai trò của Nguyễn Văn Tôi'))
    await pick('Vai trò', 'Thành viên')
    expect(dialog()!.textContent).not.toContain('Bạn sẽ không còn quản lý được')
    await press(dialogButton('Huỷ'))
    await press(labelled('Rời không gian'))
    expect(document.body.textContent).toContain('Bạn cũng rời mọi dự án')
    expect(document.body.textContent).not.toContain('nhờ người khác thêm')
  })

  it('takes someone out after saying they leave every project too', async () => {
    const { router } = await open(MEMBERS)
    await press(labelled('Đưa Trần Thị Bình ra khỏi không gian'))
    expect(document.body.textContent).toContain('mọi dự án trong không gian')
    expect(api.removeMember).not.toHaveBeenCalled()
    await press(bodyButton('Đưa ra'))
    expect(api.removeMember).toHaveBeenCalledWith('w-mobile', 'u-binh')
    expect(api.members).toHaveBeenCalledTimes(2)
    expect(router.currentRoute.value.name).toBe('project-workspace')
  })

  it('explains that the last owner cannot leave', async () => {
    api.removeMember.mockRejectedValue(apiError(409, 'workspace_last_owner'))
    await open(MEMBERS)
    await press(labelled('Rời không gian'))
    await press(bodyButton('Rời không gian'))
    expect(toasts()[0]).toContain('ít nhất một chủ')
  })

  it.each([
    ['PARTICIPANT', PARTICIPANT, 'project-workspaces', 1],
    ['TENANT', FULL, 'project-workspace', 2],
  ] as const)('after leaving with the scope %s, opens %s and does not ask for what is no longer theirs', async (_scope, permissions, name, reads) => {
    const { router } = await open(MEMBERS, permissions)
    await press(labelled('Rời không gian'))
    await press(bodyButton('Rời không gian'))
    expect(api.removeMember).toHaveBeenCalledWith('w-mobile', 'u-me')
    expect(router.currentRoute.value.name).toBe(name)
    expect(api.get).toHaveBeenCalledTimes(reads)
  })

  it('catches up when the person was already taken out', async () => {
    api.removeMember.mockRejectedValue(apiError(404, 'not_found'))
    await open(MEMBERS)
    await press(labelled('Đưa Trần Thị Bình ra khỏi không gian'))
    await press(bodyButton('Đưa ra'))
    expect(toasts()[0]).toContain('không còn trong không gian')
    expect(api.members).toHaveBeenCalledTimes(2)
  })
})
