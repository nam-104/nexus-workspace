import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToast } from '@/composables/useToast'
import ProjectWorkspacesPage from '@/modules/projects/pages/ProjectWorkspacesPage.vue'
import { projectWorkspacesApi } from '@/modules/projects/services/projectWorkspacesApi'
import { ApiError } from '@/services/http'
import type { DataScope } from '@/types/auth'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { dialog, dialogButton, field, typeInto } from '../../support/organization'
import { ALL, paged, workspace } from '../../support/projects'

vi.mock('@/modules/projects/services/projectWorkspacesApi', () => ({ projectWorkspacesApi: { list: vi.fn(), create: vi.fn(), update: vi.fn(), remove: vi.fn() } }))

const api = vi.mocked(projectWorkspacesApi)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const routes = [
  { path: '/project-workspaces', name: 'project-workspaces', component: ProjectWorkspacesPage, meta: { titleKey: 'menu.projectWorkspaces' } },
  { path: '/project-workspaces/:id', name: 'project-workspace', component: { render: () => null } },
]
const FULL: Record<string, DataScope> = { 'project_workspace.view': 'TENANT', 'project_workspace.create': 'TENANT' }
const open = (path = '/project-workspaces', permissions = FULL) => mountPage(routes, path, permissions)
const apiError = (status: number, code: string, fields: Record<string, string[]> = {}) => new ApiError({ status, code, message: code, fields })

const MINE = workspace({ abilities: ALL })
const SEEN = workspace({ id: 'w-web', code: 'WEB', name: 'Trang web', description: null })

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.list.mockResolvedValue(paged([MINE, SEEN]))
})
afterEach(unmountAll)

describe('ProjectWorkspacesPage: the list', () => {
  it('links each workspace to its page and offers only the actions the API allows on that row', async () => {
    const { wrapper } = await open()
    expect(wrapper.get('tbody a').attributes('href')).toBe('/project-workspaces/w-mobile')
    expect(wrapper.findAll('tbody button').map((button) => button.attributes('aria-label'))).toEqual(['Sửa không gian Ứng dụng di động', 'Xoá không gian Ứng dụng di động'])
    expect(wrapper.findAll('tbody tr')[1]?.text()).toContain('—')
  })

  it('has no action column when no row allows any, and no create button without the permission', async () => {
    api.list.mockResolvedValue(paged([SEEN]))
    const { wrapper } = await open('/project-workspaces', { 'project_workspace.view': 'PARTICIPANT' })
    expect(wrapper.findAll('thead th')).toHaveLength(4)
    expect(bodyButton('Tạo không gian')).toBeUndefined()
  })

  it('asks for what the address says, ignoring a sort and a filter the API does not know', async () => {
    await open('/project-workspaces?page=2&per_page=50&sort=-code&filter[q]=mob&filter[x]=1')
    expect(api.list).toHaveBeenCalledWith({ page: 2, per_page: 50, sort: '-code', 'filter[q]': 'mob' })
    unmountAll()
    api.list.mockClear()
    await open('/project-workspaces?sort=description')
    expect(api.list).toHaveBeenCalledWith({ page: 1, per_page: 20, sort: 'name' })
  })

  it('tells an empty workspace, one the person was not added to, and a search without a match apart', async () => {
    api.list.mockResolvedValue(paged([]))
    expect((await open()).wrapper.text()).toContain('Tạo không gian đầu tiên')
    unmountAll()
    expect((await open('/project-workspaces', { 'project_workspace.view': 'PARTICIPANT' })).wrapper.text()).toContain('Bạn chưa được thêm vào không gian nào')
    unmountAll()
    expect((await open('/project-workspaces?filter[q]=zz')).wrapper.text()).toContain('Không có không gian khớp')
  })

  it('shows an error with a retry', async () => {
    api.list.mockRejectedValueOnce(apiError(500, 'server_error'))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được danh sách không gian dự án')
    bodyButton('Thử lại')!.click()
    await settle()
    expect(wrapper.text()).toContain('Ứng dụng di động')
  })

  describe('over time', () => {
    beforeEach(() => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] }))
    afterEach(() => vi.useRealTimers())

    it('writes the search to the address once, after a pause and from page 1; the box follows the back button', async () => {
      const { wrapper, router } = await open('/project-workspaces?page=3')
      const box = wrapper.get('input[type="search"]')
      await box.setValue('mo')
      await vi.advanceTimersByTimeAsync(200)
      await box.setValue(' mob ')
      await vi.advanceTimersByTimeAsync(200)
      expect(api.list).toHaveBeenCalledTimes(1)
      await vi.advanceTimersByTimeAsync(150)
      await settle()
      expect(api.list).toHaveBeenCalledTimes(2)
      expect(router.currentRoute.value.query).toEqual({ 'filter[q]': 'mob' })
      await router.replace('/project-workspaces')
      await settle()
      expect((box.element as HTMLInputElement).value).toBe('')
    })

    it('"Đặt lại" clears the search, and a word typed just before does not come back', async () => {
      const { wrapper, router } = await open('/project-workspaces?filter[q]=mob&sort=-code')
      await wrapper.get('input[type="search"]').setValue('mobile')
      bodyButton('Đặt lại')!.click()
      await vi.advanceTimersByTimeAsync(400)
      await settle()
      expect(router.currentRoute.value.query).toEqual({})
      expect(bodyButton('Đặt lại')).toBeUndefined()
    })
  })
})

describe('ProjectWorkspacesPage: create and edit', () => {
  it('creates with a code in capitals and no description, then opens the people of the new workspace', async () => {
    api.create.mockResolvedValue(workspace({ id: 'w-new', name: 'Mới' }))
    const { router } = await open()
    bodyButton('Tạo không gian')!.click()
    await settle()
    dialogButton('Tạo không gian')!.click()
    await settle()
    expect(dialog()!.textContent).toContain('Vui lòng nhập mã')
    expect(dialog()!.textContent).toContain('Vui lòng nhập tên không gian')
    expect(api.create).not.toHaveBeenCalled()
    await typeInto(field('Tên'), ' Mới ')
    await typeInto(field('Mã'), 'new-1')
    dialogButton('Tạo không gian')!.click()
    await settle()
    expect(api.create).toHaveBeenCalledWith({ code: 'NEW-1', name: 'Mới', description: null })
    expect(router.currentRoute.value.fullPath).toBe('/project-workspaces/w-new?tab=members')
    expect(toasts()).toEqual(['Đã tạo không gian Mới'])
  })

  it('refuses a code with other characters before asking the API', async () => {
    await open()
    bodyButton('Tạo không gian')!.click()
    await settle()
    await typeInto(field('Tên'), 'Mới')
    await typeInto(field('Mã'), '-mã')
    dialogButton('Tạo không gian')!.click()
    await settle()
    expect(dialog()!.textContent).toContain('Mã bắt đầu bằng chữ hoặc số')
    expect(api.create).not.toHaveBeenCalled()
  })

  const edit = async () => {
    const page = await open()
    await page.wrapper.get('button[aria-label="Sửa không gian Ứng dụng di động"]').trigger('click')
    await settle()
    return page
  }

  it('saves only what changed, and an emptied description as none', async () => {
    api.update.mockResolvedValue(MINE)
    await edit()
    expect(dialogButton('Lưu thay đổi')!.disabled).toBe(true)
    await typeInto(field('Mô tả'), ' ')
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(api.update).toHaveBeenCalledWith('w-mobile', { description: null })
    expect(dialog()).toBeNull()
  })

  it('puts a taken code under the code box and the refusals of the API under theirs', async () => {
    api.update.mockRejectedValueOnce(apiError(409, 'workspace_code_taken'))
    await edit()
    await typeInto(field('Mã'), 'WEB')
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(field('Mã').getAttribute('aria-invalid')).toBe('true')
    expect(dialog()!.textContent).toContain('Mã này đã được một không gian khác dùng')
    api.update.mockRejectedValueOnce(apiError(422, 'validation_failed', { name: ['Tên sai'] }))
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(field('Tên').getAttribute('aria-invalid')).toBe('true')
    expect(field('Mã').getAttribute('aria-invalid')).toBeNull()
  })

  it('closes and reads the list again when the workspace is gone', async () => {
    api.update.mockRejectedValueOnce(apiError(404, 'not_found'))
    await edit()
    await typeInto(field('Tên'), 'Khác')
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(dialog()).toBeNull()
    expect(toasts()[0]).toContain('không còn nữa')
    expect(api.list).toHaveBeenCalledTimes(2)
  })
})

describe('ProjectWorkspacesPage: delete', () => {
  const remove = async (path?: string) => {
    const page = await open(path)
    await page.wrapper.get('button[aria-label="Xoá không gian Ứng dụng di động"]').trigger('click')
    await settle()
    return page
  }

  it('deletes only after the question, then reads the list again', async () => {
    await remove()
    expect(api.remove).not.toHaveBeenCalled()
    bodyButton('Xoá không gian')!.click()
    await settle()
    expect(api.remove).toHaveBeenCalledWith('w-mobile')
    expect(api.list).toHaveBeenCalledTimes(2)
    expect(toasts()).toEqual(['Đã xoá không gian Ứng dụng di động'])
  })

  it('deletes nothing when the question is answered with no', async () => {
    await remove()
    bodyButton('Huỷ')!.click()
    await settle()
    expect(api.remove).not.toHaveBeenCalled()
    expect(toasts()).toEqual([])
  })

  it('explains that projects are still inside, archived ones too', async () => {
    api.remove.mockRejectedValue(apiError(409, 'workspace_has_projects'))
    await remove()
    bodyButton('Xoá không gian')!.click()
    await settle()
    expect(toasts()[0]).toContain('dự án đã lưu trữ')
    expect(api.list).toHaveBeenCalledTimes(1)
  })

  it('goes back a page with the last row of it, and catches up when someone else deleted it first', async () => {
    api.list.mockResolvedValue(paged([MINE], { total: 21, current_page: 2 }))
    api.remove.mockRejectedValue(apiError(404, 'not_found'))
    const { router } = await remove('/project-workspaces?page=2')
    bodyButton('Xoá không gian')!.click()
    await settle()
    expect(router.currentRoute.value.query.page).toBeUndefined()
    expect(toasts()[0]).toContain('không còn nữa')
  })
})
