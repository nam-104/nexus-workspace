import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuth } from '@/composables/useAuth'
import { FILTER_DELAY } from '@/composables/useFilterText'
import { useToast } from '@/composables/useToast'
import ProjectPage from '@/modules/projects/pages/ProjectPage.vue'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { projectWorkspacesApi } from '@/modules/projects/services/projectWorkspacesApi'
import { tasksApi } from '@/modules/projects/services/tasksApi'
import { ApiError } from '@/services/http'
import type { DataScope } from '@/types/auth'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { dialog, dialogButton, field, menuTexts, optionTexts, pick, typeInto } from '../../support/organization'
import { CAN, CAN_ARCHIVED, column, paged, project, projectMember, sprint, SPRINT_3, task, workspace } from '../../support/projects'

vi.mock('@/modules/projects/services/projectsApi', () => ({ projectsApi: { get: vi.fn(), members: vi.fn(), columns: vi.fn(), sprints: vi.fn() } }))
vi.mock('@/modules/projects/services/projectWorkspacesApi', () => ({ projectWorkspacesApi: { list: vi.fn() } }))
vi.mock('@/modules/projects/services/tasksApi', () => ({ tasksApi: { list: vi.fn(), create: vi.fn(), update: vi.fn(), move: vi.fn() } }))

const api = vi.mocked(projectsApi)
const tasks = vi.mocked(tasksApi)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const routes = [
  { path: '/projects', name: 'projects', component: { render: () => null } },
  { path: '/projects/:id', name: 'project', component: ProjectPage },
  { path: '/project-workspaces/:id', name: 'project-workspace', component: { render: () => null } },
]
const apiError = (status: number, code: string, fields: Record<string, string[]> = {}) => new ApiError({ status, code, message: code, fields })
const DONE_SPRINT = '0198a1c2-0000-7000-8000-0000000000b2'
const NEXT_SPRINT = '0198a1c2-0000-7000-8000-0000000000b4'
const BINH = '0198a1c2-0000-7000-8000-000000000012'
const BASE = { page: 1, per_page: 20, sort: '-number', 'filter[project_id]': 'p-app' }
// What the list asked for last, leaving out the look at the end of a column.
const asked = () => tasks.list.mock.calls.map(([params]) => params).filter((params) => params.per_page !== 1).at(-1)

async function open(query = '', scope: DataScope = 'TENANT') {
  const page = await mountPage(routes, `/projects/p-app${query}`, { 'project.view': 'TENANT', 'project_workspace.view': 'TENANT', 'task.view': scope })
  useAuth().user = { id: BINH, email: 'binh@acme.test', full_name: 'Trần Thị Bình', avatar_url: null, status: 'ACTIVE' }
  await settle()
  return page
}
const tick = () => new Promise((resolve) => setTimeout(resolve, 0))
const press = async (button: HTMLElement | null | undefined) => {
  if (button == null) throw new Error('No such button')
  button.click()
  await tick()
  await settle()
}
async function act(code: string, action: string): Promise<void> {
  document.querySelector(`button[aria-label="Thao tác với ${code}"]`)!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
  await tick()
  await press([...document.querySelectorAll<HTMLElement>('[role="menuitem"]')].find((item) => item.textContent?.trim() === action))
}
const places = () => [...dialog()!.querySelectorAll<HTMLButtonElement>('li button')]
const place = (name: string) => places().find((item) => item.textContent?.includes(name))
const said = () => places().map((item) => item.textContent?.trim().replace(/\s+/g, ' '))
const cells = () => [...document.querySelectorAll('tbody tr')].map((row) => [...row.children].map((cell) => cell.textContent?.trim() ?? ''))

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.get.mockResolvedValue(project({ status: 'ACTIVE', abilities: CAN }))
  api.members.mockResolvedValue(paged([projectMember({ user_id: BINH }), projectMember({ user_id: '0198a1c2-0000-7000-8000-000000000013', full_name: 'Lê Chi' })]))
  api.sprints.mockResolvedValue(paged([sprint({ id: NEXT_SPRINT, name: 'Sprint 4', status: 'PLANNED' }), sprint(), sprint({ id: DONE_SPRINT, name: 'Sprint 2', status: 'COMPLETED' })]))
  api.columns.mockResolvedValue(paged([column('c-todo', 'Cần làm', 'TODO', 1), column('c-review', 'Chờ duyệt', 'IN_REVIEW', 2), column('c-done', 'Xong', 'DONE', 3)]))
  tasks.list.mockResolvedValue(paged([task(), task({ id: 't-3', number: 3, code: 'APP-3', title: 'Đăng nhập', status: 'TODO', priority: 'LOW', sprint_id: null, due_date: null, assignee_id: null, assignee_name: null, abilities: { update: false, delete: false } })]))
  vi.mocked(projectWorkspacesApi).list.mockResolvedValue(paged([workspace()]))
})
afterEach(unmountAll)

describe('TaskList: the table', () => {
  it('shows the tasks of the project, the newest first', async () => {
    await open()
    expect(asked()).toEqual(BASE)
    expect([...document.querySelectorAll('thead th')].map((cell) => cell.textContent?.trim())).toEqual(['Mã', 'Công việc', 'Trạng thái', 'Ưu tiên', 'Người làm', 'Hạn', 'Sprint', 'Thao tác'])
    expect(cells()).toEqual([
      ['APP-7', 'Thanh toán khi nhận hàng', 'Đang duyệt', 'Cao', 'Trần Thị Bình', '4 thg 1, 2027', 'Sprint 3', ''],
      ['APP-3', 'Đăng nhập', 'Cần làm', 'Thấp', 'Chưa giao', '—', 'Backlog', ''],
    ])
  })

  it('tells a person without a name from nobody', async () => {
    tasks.list.mockResolvedValue(paged([task({ assignee_name: null })]))
    await open()
    expect(cells()[0]![4]).toBe('Không rõ tên')
  })

  it('gives actions only on the tasks the person may change', async () => {
    await open()
    expect([...document.querySelectorAll('tbody button')].map((item) => item.getAttribute('aria-label'))).toEqual(['Thao tác với APP-7'])
  })

  it('has no column of actions when nothing may be changed', async () => {
    tasks.list.mockResolvedValue(paged([task({ abilities: { update: false, delete: false } })]))
    await open()
    expect(document.querySelectorAll('thead th')).toHaveLength(7)
  })

  it.each([
    ['?filter[status]=DONE', 'TENANT', 'Không có công việc khớp'],
    ['', 'TENANT', 'Tạo công việc đầu tiên để bắt đầu.'],
    ['', 'OWN', 'Bạn chỉ thấy những việc mình tạo hoặc được giao.'],
  ] as const)('explains an empty list (%s, %s)', async (query, scope, words) => {
    tasks.list.mockResolvedValue(paged([]))
    const { wrapper } = await open(query, scope)
    expect(wrapper.text()).toContain(words)
  })

  it('says a failure and tries again', async () => {
    tasks.list.mockRejectedValueOnce(apiError(500, 'server_error'))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được danh sách công việc')
    await press(bodyButton('Thử lại'))
    expect(cells()).toHaveLength(2)
  })
})

describe('TaskList: filters in the address', () => {
  it('sends those of a link and shows them in the boxes', async () => {
    await open(`?filter[q]=APP&filter[sprint_id]=${SPRINT_3}&filter[status]=IN_REVIEW&filter[assignee_id]=${BINH}&filter[priority]=HIGH&sort=due_date&page=2&per_page=50`)
    expect(asked()).toEqual({ page: 2, per_page: 50, sort: 'due_date', 'filter[project_id]': 'p-app', 'filter[q]': 'APP', 'filter[sprint_id]': SPRINT_3, 'filter[status]': 'IN_REVIEW', 'filter[assignee_id]': BINH, 'filter[priority]': 'HIGH' })
    expect(field('Tìm công việc').value).toBe('APP')
    expect(['Sprint', 'Trạng thái', 'Người làm', 'Ưu tiên'].map((label) => field(label).textContent?.trim())).toEqual(['Sprint 3', 'Đang duyệt', 'Trần Thị Bình (bạn)', 'Cao'])
  })

  it.each(['filter[sprint_id]=abc', 'filter[status]=NOPE', 'filter[assignee_id]=1', 'filter[priority]=high', `filter[q]=${'a'.repeat(101)}`, 'sort=priority'])('leaves out what the API would refuse (%s)', async (query) => {
    const { wrapper } = await open(`?${query}`)
    expect(asked()).toEqual(BASE)
    expect(wrapper.text()).not.toContain('Đặt lại')
  })

  it('says so when a link names a sprint that is not there', async () => {
    await open(`?filter[sprint_id]=0198a1c2-0000-7000-8000-0000000000ff`)
    expect(field('Sprint').textContent).toContain('Không còn trong dự án')
  })

  it('does not call a sprint gone before the sprints are read', async () => {
    api.sprints.mockReturnValue(new Promise(() => {}))
    await open(`?filter[sprint_id]=${SPRINT_3}`)
    expect(field('Sprint').textContent?.trim()).toBe('—')
  })

  it('writes a choice in the address, from the first page, and takes it out again', async () => {
    const { router } = await open('?page=3')
    await pick('Sprint', 'Backlog')
    expect(router.currentRoute.value.query).toEqual({ 'filter[sprint_id]': 'none' })
    expect(asked()).toEqual({ ...BASE, 'filter[sprint_id]': 'none' })
    await pick('Ưu tiên', 'Khẩn cấp')
    expect(asked()).toEqual({ ...BASE, 'filter[sprint_id]': 'none', 'filter[priority]': 'URGENT' })
    await pick('Sprint', 'Tất cả')
    expect(router.currentRoute.value.query).toEqual({ 'filter[priority]': 'URGENT' })
    await press(bodyButton('Đặt lại'))
    expect(router.currentRoute.value.query).toEqual({})
  })

  it('searches after a pause', async () => {
    const { router } = await open()
    await typeInto(field('Tìm công việc'), ' đơn hàng ')
    expect(router.currentRoute.value.query).toEqual({})
    await new Promise((resolve) => setTimeout(resolve, FILTER_DELAY + 30))
    await settle()
    expect(router.currentRoute.value.query).toEqual({ 'filter[q]': 'đơn hàng' })
  })

  it('offers everybody of a large project to filter by', async () => {
    api.members.mockImplementation((_id, params) => Promise.resolve(paged([projectMember({ user_id: `u-${params.page}`, full_name: `Người ${params.page}` })], { total: 150 })))
    await open()
    field('Người làm').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await tick()
    expect(optionTexts()).toEqual(['Tất cả', 'Người 1', 'Người 2'])
  })
})

describe('TaskList: quick create', () => {
  const create = async (title: string) => {
    await typeInto(field('Tên công việc'), title)
    await press(dialogButton('Tạo'))
  }

  it('creates several in a row by their title alone, into the backlog', async () => {
    tasks.create.mockResolvedValueOnce(task({ id: 'n1', code: 'APP-8', title: 'Một' })).mockResolvedValueOnce(task({ id: 'n2', code: 'APP-9', title: 'Hai' }))
    await open()
    const before = tasks.list.mock.calls.length
    await press(bodyButton('Tạo công việc'))
    expect(dialog()!.textContent).toContain('vào Backlog')
    await create('  Một ')
    expect(tasks.create).toHaveBeenLastCalledWith({ project_id: 'p-app', title: 'Một' })
    expect(field('Tên công việc').value).toBe('')
    expect(document.activeElement).toBe(field('Tên công việc'))
    expect(tasks.list.mock.calls.length).toBeGreaterThan(before)
    await create('Hai')
    expect([...dialog()!.querySelectorAll('li')].map((item) => item.textContent)).toEqual(['APP-9Hai', 'APP-8Một'])
    await press(dialogButton('Xong'))
    expect(dialog()).toBeNull()
  })

  it.each([
    [SPRINT_3, 'vào Sprint 3', { sprint_id: SPRINT_3 }],
    [NEXT_SPRINT, 'vào Sprint 4', { sprint_id: NEXT_SPRINT }],
    [DONE_SPRINT, 'vào Backlog', {}],
    ['none', 'vào Backlog', {}],
  ])('puts the task in the sprint being looked at, unless it is completed (%s)', async (filter, words, sent) => {
    tasks.create.mockResolvedValue(task())
    await open(`?filter[sprint_id]=${filter}`)
    await press(bodyButton('Tạo công việc'))
    expect(dialog()!.textContent).toContain(words)
    await create('Một')
    expect(tasks.create).toHaveBeenCalledWith({ project_id: 'p-app', title: 'Một', ...sent })
  })

  it('waits until the sprint of the address is known', async () => {
    api.sprints.mockReturnValue(new Promise(() => {}))
    await open(`?filter[sprint_id]=${SPRINT_3}`)
    expect(bodyButton('Tạo công việc')!.disabled).toBe(true)
  })

  it.each([
    ['   ', 'Vui lòng nhập tên công việc.'],
    ['a'.repeat(256), 'Tên tối đa 255 ký tự.'],
  ])('does not send a title the API would refuse', async (title, words) => {
    await open()
    await press(bodyButton('Tạo công việc'))
    await create(title)
    expect(dialog()!.querySelector('[role="alert"]')!.textContent).toContain(words)
    expect(tasks.create).not.toHaveBeenCalled()
  })

  it.each([
    [409, 'project_archived', {}, 'Dự án đã được lưu trữ'],
    [409, 'sprint_completed', {}, 'Sprint này đã đóng'],
    [422, 'validation_failed', { title: ['Tên chưa hợp lệ.'] }, 'Tên chưa hợp lệ.'],
    [422, 'project_not_found', {}, 'Không thực hiện được.'],
  ])('keeps what was typed and says why it was refused (%i %s)', async (status, code, fields, words) => {
    tasks.create.mockRejectedValue(apiError(status, code, fields))
    await open()
    await press(bodyButton('Tạo công việc'))
    await create('Một')
    expect(dialog()!.querySelector('[role="alert"]')!.textContent).toContain(words)
    expect(field('Tên công việc').value).toBe('Một')
    // The state of the project or the sprint had changed: read again.
    expect(api.get).toHaveBeenCalledTimes(status === 409 ? 2 : 1)
  })

  it('is offered over the list and the board only', async () => {
    const { router } = await open('?tab=board')
    expect(bodyButton('Tạo công việc')).toBeDefined()
    await router.push('/projects/p-app?tab=members')
    await settle()
    expect(bodyButton('Tạo công việc')).toBeUndefined()
  })

  it('is not offered in an archived project', async () => {
    api.get.mockResolvedValue(project({ status: 'ARCHIVED', abilities: CAN_ARCHIVED }))
    await open()
    expect(bodyButton('Tạo công việc')).toBeUndefined()
  })
})

describe('TaskList: column and sprint of a task', () => {
  it('offers both', async () => {
    await open()
    document.querySelector('button[aria-label="Thao tác với APP-7"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await tick()
    expect(menuTexts()).toEqual(['Chuyển tới cột', 'Đổi sprint'])
  })

  it.each([
    [[task({ id: 't-last' })], 't-last'],
    [[], null],
  ])('puts the task at the end of the column', async (inColumn, after) => {
    await open()
    await act('APP-7', 'Chuyển tới cột')
    expect(said()).toEqual(['Cần làm Cần làm', 'Chờ duyệtĐang ở đây Đang duyệt', 'Xong Hoàn thành'])
    expect(place('Chờ duyệt')!.disabled).toBe(true)
    tasks.list.mockResolvedValueOnce(paged(inColumn))
    tasks.move.mockResolvedValue(task())
    await press(place('Xong'))
    expect(tasks.list).toHaveBeenCalledWith({ page: 1, per_page: 1, sort: '-position', 'filter[project_id]': 'p-app', 'filter[column_id]': 'c-done' })
    expect(tasks.move).toHaveBeenCalledWith('t-7', { column_id: 'c-done', after_task_id: after, board_version: 4 })
    expect(toasts()).toEqual(['Đã chuyển APP-7 sang Xong'])
    expect(dialog()).toBeNull()
  })

  it('offers the running sprint first, then the planned ones and the backlog, not a completed one', async () => {
    await open()
    await act('APP-7', 'Đổi sprint')
    expect(said()).toEqual(['Sprint 3Đang ở đây Đang chạy', 'Sprint 4 Chưa chạy', 'Backlog'])
    tasks.update.mockResolvedValue(task())
    await press(place('Backlog'))
    expect(tasks.update).toHaveBeenCalledWith('t-7', { sprint_id: null })
    expect(toasts()).toEqual(['Đã chuyển APP-7 sang Backlog'])
  })

  it('shows the completed sprint a task is still in', async () => {
    tasks.list.mockResolvedValue(paged([task({ sprint_id: DONE_SPRINT })]))
    await open()
    await act('APP-7', 'Đổi sprint')
    expect(place('Sprint 2')!.disabled).toBe(true)
    tasks.update.mockResolvedValue(task())
    await press(place('Sprint 4'))
    expect(tasks.update).toHaveBeenCalledWith('t-7', { sprint_id: NEXT_SPRINT })
  })

  it.each([
    [409, 'task_move_conflict', 'vừa được người khác chuyển'],
    [422, 'task_anchor_invalid', 'vừa được người khác chuyển'],
    [422, 'task_column_invalid', 'Cột này không còn nữa'],
    [409, 'project_archived', 'Dự án đã được lưu trữ'],
    [404, 'not_found', 'Công việc APP-7 không còn nữa'],
  ])('says why a move was refused and reads everything again (%i %s)', async (status, code, words) => {
    await open()
    await act('APP-7', 'Chuyển tới cột')
    tasks.move.mockRejectedValue(apiError(status, code))
    await press(place('Xong'))
    expect(toasts()).toHaveLength(1)
    expect(toasts()[0]).toContain(words)
    expect(dialog()).toBeNull()
    expect(api.get).toHaveBeenCalledTimes(2)
  })

  it('stays open after a lost network, which the shared hooks announce', async () => {
    await open()
    await act('APP-7', 'Đổi sprint')
    tasks.update.mockRejectedValue(apiError(0, 'network_error'))
    await press(place('Backlog'))
    expect(toasts()).toEqual([])
    expect(place('Backlog')!.disabled).toBe(false)
  })

  it('says when the choices cannot be read, and tries again', async () => {
    await open()
    api.columns.mockRejectedValueOnce(apiError(500, 'server_error'))
    await act('APP-7', 'Chuyển tới cột')
    expect(dialog()!.textContent).toContain('Không tải được danh sách để chọn.')
    await press(dialogButton('Thử lại'))
    expect(places()).toHaveLength(3)
  })
})
