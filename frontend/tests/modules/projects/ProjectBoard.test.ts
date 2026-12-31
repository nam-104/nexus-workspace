import type { VueWrapper } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToast } from '@/composables/useToast'
import BoardDragArea from '@/modules/projects/components/board/BoardDragArea.vue'
import ProjectPage from '@/modules/projects/pages/ProjectPage.vue'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { projectWorkspacesApi } from '@/modules/projects/services/projectWorkspacesApi'
import { tasksApi } from '@/modules/projects/services/tasksApi'
import type { Task } from '@/modules/projects/types'
import { ApiError } from '@/services/http'
import type { DataScope } from '@/types/auth'
import { mountPage, settle, unmountAll } from '../../support/mountPage'
import { dialog, dialogButton, field, optionTexts, pick, typeInto } from '../../support/organization'
import { board, CAN, column, paged, project, projectMember, sprint, SPRINT_3, task, workspace } from '../../support/projects'

vi.mock('@/modules/projects/services/projectsApi', () => ({
  projectsApi: { get: vi.fn(), members: vi.fn(), columns: vi.fn(), sprints: vi.fn(), board: vi.fn(), createColumn: vi.fn(), renameColumn: vi.fn(), orderColumns: vi.fn(), removeColumn: vi.fn() },
}))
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
const tick = () => new Promise((resolve) => setTimeout(resolve, 0))
const calm = async () => {
  await tick()
  await settle()
}

async function open(query = '', scope: DataScope = 'TENANT') {
  const page = await mountPage(routes, `/projects/p-app?tab=board${query}`, { 'project.view': 'TENANT', 'project_workspace.view': 'TENANT', 'task.view': scope })
  await calm()
  return page
}
const shown = () => [...document.querySelectorAll('[data-column]')].map((item) => `${item.querySelector('header span')!.firstChild!.textContent}:${[...item.querySelectorAll<HTMLElement>('[data-card]')].map((card) => card.dataset.card).join(',')}`)
const START = ['2:t-1,t-3', '1:t-7', '9:t-9']
const area = (wrapper: VueWrapper) => wrapper.findComponent(BoardDragArea)
const heard = () => [...document.querySelectorAll('[role="status"].sr-only')].map((item) => item.textContent?.trim()).join('')
const grip = (id = 't-1') => document.querySelector<HTMLElement>(`[data-grip="${id}"]`)!
async function key(name: string): Promise<void> {
  if (name === 'Enter') (document.activeElement as HTMLElement).click()
  else document.activeElement!.dispatchEvent(new KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true }))
  await calm()
}
const named = (label: string) => document.querySelector<HTMLButtonElement>(`button[aria-label="${label}"]`)
const press = async (button: HTMLElement | null | undefined) => {
  if (button == null) throw new Error('No such button')
  button.click()
  await calm()
}
function later<T>() {
  let resolve!: (value: T) => void
  let reject!: (error: unknown) => void
  const promise = new Promise<T>((yes, no) => ([resolve, reject] = [yes, no]))
  return { promise, resolve, reject }
}

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.get.mockResolvedValue(project({ status: 'ACTIVE', abilities: CAN }))
  api.members.mockResolvedValue(paged([projectMember()]))
  api.sprints.mockResolvedValue(paged([sprint()]))
  api.columns.mockResolvedValue(paged([column('c-todo', 'Cần làm', 'TODO', 1), column('c-review', 'Chờ duyệt', 'IN_REVIEW', 2), column('c-qa', 'Kiểm thử', 'IN_REVIEW', 3)]))
  api.board.mockImplementation(() => Promise.resolve(board()))
  tasks.move.mockImplementation((id, move) => Promise.resolve(task({ id, column_id: move.column_id, board_version: move.board_version + 1 })))
  vi.mocked(projectWorkspacesApi).list.mockResolvedValue(paged([workspace()]))
})
afterEach(unmountAll)

describe('ProjectBoard: what it shows', () => {
  it('opens on the running sprint, column by column', async () => {
    const { wrapper } = await open()
    expect(api.board.mock.calls).toEqual([['p-app', { 'filter[sprint_id]': SPRINT_3 }]])
    expect(shown()).toEqual(START)
    const text = document.querySelector('[data-card="t-7"]')!.textContent!.replace(/\s+/g, ' ')
    for (const words of ['APP-7', 'Thanh toán khi nhận hàng', 'Cao', 'Hạn 4 thg 1, 2027', 'Trần Thị Bình']) expect(text).toContain(words)
    // The status is said where the name of the column does not say it.
    expect([...document.querySelectorAll('[data-column] header p')].map((item) => item.textContent)).toEqual(['Đang duyệt'])
    expect(wrapper.text()).not.toContain('Đặt lại')
  })

  it('tells a person without a name from nobody', async () => {
    api.board.mockResolvedValue(board({ assignee_name: null }))
    await open()
    expect(document.querySelector('[data-card="t-7"]')!.textContent).toContain('Không rõ tên')
    unmountAll()
    api.board.mockResolvedValue(board({ assignee_id: null, assignee_name: null }))
    await open()
    expect(document.querySelector('[data-card="t-7"]')!.textContent).toContain('Chưa giao')
  })

  it.each([
    ['&filter[sprint_id]=all', {}],
    ['&filter[sprint_id]=none&filter[status]=DONE&filter[priority]=x', { 'filter[sprint_id]': 'none', 'filter[status]': 'DONE' }],
    ['&filter[sprint_id]=nonsense', { 'filter[sprint_id]': SPRINT_3 }],
  ])('follows the filters of the address (%s)', async (query, params) => {
    await open(query)
    expect(api.board.mock.lastCall).toEqual(['p-app', params])
  })

  it('shows every task when no sprint runs, or when the sprints cannot be read', async () => {
    api.sprints.mockResolvedValue(paged([sprint({ status: 'PLANNED' })]))
    await open()
    expect(api.board.mock.lastCall![1]).toEqual({})
    unmountAll()
    api.sprints.mockRejectedValue(apiError(500, 'server_error'))
    await open()
    expect(api.board.mock.lastCall![1]).toEqual({})
  })

  it('takes every sprint from the filter, and back to the running one with the reset', async () => {
    const { router } = await open()
    await pick('Sprint', 'Tất cả')
    await calm()
    expect(router.currentRoute.value.query['filter[sprint_id]']).toBe('all')
    expect(api.board.mock.lastCall![1]).toEqual({})
    await press([...document.querySelectorAll('button')].find((item) => item.textContent?.trim() === 'Đặt lại'))
    expect(router.currentRoute.value.query).toEqual({ tab: 'board' })
  })

  it('creates tasks in the running sprint, unless every sprint is shown', async () => {
    await open()
    await press([...document.querySelectorAll('button')].find((item) => item.textContent?.trim() === 'Tạo công việc'))
    expect(dialog()!.textContent).toContain('Công việc mới vào Sprint 3')
    unmountAll()
    await open('&filter[sprint_id]=all')
    await press([...document.querySelectorAll('button')].find((item) => item.textContent?.trim() === 'Tạo công việc'))
    expect(dialog()!.textContent).toContain('Công việc mới vào Backlog')
  })

  it.each([
    ['', 'TENANT', 'Chưa có công việc nào trong phần đang xem.'],
    ['', 'OWN', 'Bạn chỉ thấy những việc mình tạo hoặc được giao.'],
    ['&filter[status]=DONE', 'OWN', 'Không có công việc khớp'],
  ] as const)('says why it is empty (%s, %s)', async (query, scope, words) => {
    api.board.mockResolvedValue({ ...board(), columns: board().columns.map((item) => ({ ...item, total: 0, tasks: [] })) })
    const { wrapper } = await open(query, scope)
    expect(wrapper.text()).toContain(words)
    expect(shown()).toEqual(['0:', '0:', '0:'])
  })

  it('says a failure and tries again', async () => {
    api.board.mockRejectedValueOnce(apiError(500, 'server_error'))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được bảng công việc')
    await press([...document.querySelectorAll('button')].find((item) => item.textContent?.trim() === 'Thử lại'))
    expect(shown()).toEqual(START)
  })

  it('gives nothing to move or manage to who may only look', async () => {
    api.get.mockResolvedValue(project())
    api.board.mockResolvedValue(board({ abilities: { update: false, delete: false } }))
    const { wrapper } = await open()
    expect(document.querySelectorAll('[data-card] button')).toHaveLength(0)
    expect(wrapper.text()).not.toContain('Quản lý cột')
    expect(document.querySelectorAll('[data-column] [role="group"][tabindex="0"]')).toHaveLength(3)
  })
})

describe('ProjectBoard: more cards', () => {
  const more = () => [...document.querySelectorAll<HTMLButtonElement>('button')].find((item) => item.textContent?.includes('Tải thêm'))

  it('reads the next page of a column under the same filters, and keeps it when the board is read again', async () => {
    await open()
    expect(more()!.textContent).toContain('còn 8')
    tasks.list.mockResolvedValue(paged([task({ id: 't-9' }), task({ id: 't-10' })]))
    await press(more())
    const page2 = { 'filter[sprint_id]': SPRINT_3, 'filter[project_id]': 'p-app', 'filter[column_id]': 'c-done', sort: 'position', per_page: 1, page: 2 }
    expect(tasks.list.mock.calls).toEqual([[page2]])
    expect(shown()[2]).toBe('9:t-9,t-10')
    await press(more())
    expect(tasks.list.mock.lastCall![0]).toMatchObject({ page: 3 })
    tasks.list.mockClear()
    grip().focus()
    for (const name of ['Enter', 'ArrowDown', 'Enter']) await key(name)
    expect(tasks.list.mock.calls.map(([params]) => params.page)).toEqual([2, 3])
    expect(shown()[2]).toBe('9:t-9,t-10')
  })

  it('offers to try again after a failure', async () => {
    await open()
    tasks.list.mockRejectedValueOnce(apiError(500, 'server_error'))
    await press(more())
    expect(document.querySelector('[data-column="c-done"] [role="alert"]')!.textContent).toBe('Chưa tải thêm được.')
    tasks.list.mockResolvedValue(paged([task({ id: 't-10' })]))
    await press(more())
    expect(tasks.list.mock.lastCall![0]).toMatchObject({ page: 2 })
    expect(document.querySelector('[data-column="c-done"] [role="alert"]')).toBeNull()
  })
})

describe('ProjectBoard: moving with the pointer', () => {
  async function drag(wrapper: VueWrapper, card: string, target: string, below: boolean) {
    area(wrapper).vm.$emit('lift', card)
    area(wrapper).vm.$emit('overCard', card, target, below)
    await settle()
  }

  it('shows the card in its new place at once and tells the server where it is', async () => {
    const { wrapper } = await open()
    const answer = later<Task>()
    tasks.move.mockReturnValueOnce(answer.promise)
    await drag(wrapper, 't-1', 't-7', true)
    expect(shown()).toEqual(['1:t-3', '2:t-7,t-1', '9:t-9'])
    expect(tasks.move).not.toHaveBeenCalled()
    area(wrapper).vm.$emit('drop')
    await calm()
    expect(tasks.move.mock.calls).toEqual([['t-1', { column_id: 'c-review', after_task_id: 't-7', board_version: 4 }]])
    expect(shown()).toEqual(['1:t-3', '2:t-7,t-1', '9:t-9'])
    const reads = api.board.mock.calls.length
    answer.resolve(task({ id: 't-1', column_id: 'c-review', board_version: 5 }))
    await calm()
    expect(api.board.mock.calls.length).toBe(reads + 1)
  })

  it('names nothing before it for the top of a column', async () => {
    const { wrapper } = await open()
    await drag(wrapper, 't-1', 't-7', false)
    area(wrapper).vm.$emit('drop')
    await calm()
    expect(tasks.move.mock.calls).toEqual([['t-1', { column_id: 'c-review', after_task_id: null, board_version: 4 }]])
  })

  it('asks for nothing when the card is put back or given up', async () => {
    const { wrapper } = await open()
    await drag(wrapper, 't-1', 't-3', true)
    area(wrapper).vm.$emit('overCard', 't-1', 't-3', false)
    area(wrapper).vm.$emit('drop')
    await calm()
    await drag(wrapper, 't-1', 't-7', true)
    area(wrapper).vm.$emit('cancel')
    await calm()
    expect(tasks.move).not.toHaveBeenCalled()
    expect(shown()).toEqual(START)
  })

  it.each([
    [apiError(409, 'task_move_conflict'), ['Công việc vừa được người khác chuyển. Danh sách đã được làm mới, hãy chọn lại.']],
    [apiError(409, 'project_archived'), ['Dự án đã được lưu trữ nên không sửa được. Hãy khôi phục trước.']],
    [apiError(404, 'not_found'), ['Công việc APP-1 không còn nữa, danh sách đã được làm mới.']],
    [apiError(422, 'something_new'), ['Không thực hiện được. Kiểm tra lại thông tin rồi thử lại.']],
    // Announced by the shared hooks.
    [apiError(0, 'network_error'), []],
  ])('puts the card back when it is refused (%s)', async (error, words) => {
    const { wrapper } = await open()
    const answer = later<Task>()
    tasks.move.mockReturnValueOnce(answer.promise)
    api.board.mockReturnValue(new Promise(() => {}))
    await drag(wrapper, 't-1', 't-7', true)
    area(wrapper).vm.$emit('drop')
    await calm()
    answer.reject(error)
    await calm()
    expect(shown()).toEqual(START)
    expect(toasts()).toEqual(words)
    expect(heard()).toContain('Chưa chuyển được APP-1, công việc về lại chỗ cũ.')
  })

  it('sends moves one after the other, each with the version the last one left', async () => {
    const { wrapper } = await open()
    const first = later<Task>()
    tasks.move.mockReturnValueOnce(first.promise)
    await drag(wrapper, 't-1', 't-7', true)
    area(wrapper).vm.$emit('drop')
    await calm()
    await drag(wrapper, 't-1', 't-9', true)
    area(wrapper).vm.$emit('drop')
    await calm()
    expect(tasks.move).toHaveBeenCalledTimes(1)
    const reads = api.board.mock.calls.length
    first.resolve(task({ id: 't-1', column_id: 'c-review', board_version: 5 }))
    await calm()
    expect(tasks.move.mock.calls[1]).toEqual(['t-1', { column_id: 'c-done', after_task_id: 't-9', board_version: 5 }])
    // Read once, after the last of them.
    expect(api.board.mock.calls.length).toBe(reads + 1)
  })

  it('drops the moves that wait behind a refused one', async () => {
    const { wrapper } = await open()
    const first = later<Task>()
    tasks.move.mockReturnValueOnce(first.promise)
    api.board.mockReturnValue(new Promise(() => {}))
    await drag(wrapper, 't-1', 't-7', true)
    area(wrapper).vm.$emit('drop')
    await calm()
    await drag(wrapper, 't-3', 't-9', true)
    area(wrapper).vm.$emit('drop')
    await calm()
    first.reject(apiError(409, 'task_move_conflict'))
    await calm()
    expect(tasks.move).toHaveBeenCalledTimes(1)
    expect(shown()).toEqual(START)
  })

  it('stands still while a card is lifted, whatever is read meanwhile', async () => {
    const { wrapper } = await open()
    await drag(wrapper, 't-1', 't-7', true)
    api.board.mockResolvedValue({ ...board(), columns: board().columns.map((item) => ({ ...item, total: 0, tasks: [] })) })
    window.dispatchEvent(new Event('visibilitychange'))
    await calm()
    expect(shown()).toEqual(['1:t-3', '2:t-7,t-1', '9:t-9'])
  })
})

describe('ProjectBoard: moving with the keyboard', () => {
  it('lifts, moves and drops, says each step and keeps the focus on the card', async () => {
    await open()
    grip().focus()
    await key('Enter')
    expect(heard()).toBe('Đã nhấc APP-1, đang ở cột Cần làm, vị trí 1 trên 2.')
    expect(grip().getAttribute('aria-pressed')).toBe('true')
    await key('ArrowRight')
    expect(heard()).toBe('APP-1 ở cột Chờ duyệt, vị trí 1 trên 2.')
    expect(document.activeElement).toBe(grip())
    await key('ArrowDown')
    await key('Enter')
    expect(tasks.move.mock.calls).toEqual([['t-1', { column_id: 'c-review', after_task_id: 't-7', board_version: 4 }]])
    expect(heard()).toBe('Đã thả APP-1 vào cột Chờ duyệt, vị trí 2 trên 2.')
  })

  it('gives the move up on Escape, and when the focus goes elsewhere', async () => {
    await open()
    grip().focus()
    for (const name of ['Enter', 'ArrowRight', 'Escape']) await key(name)
    expect(shown()).toEqual(START)
    expect(heard()).toBe('Đã huỷ, APP-1 về lại chỗ cũ.')
    expect(document.activeElement).toBe(grip())
    for (const name of ['Enter', 'ArrowRight']) await key(name)
    expect(shown()).not.toEqual(START)
    grip('t-3').focus()
    await calm()
    expect(shown()).toEqual(START)
    expect(tasks.move).not.toHaveBeenCalled()
  })

  it('goes on when the focus was only lost for the moment in which the card is drawn anew', async () => {
    await open()
    grip().focus()
    for (const name of ['Enter', 'ArrowRight']) await key(name)
    grip().dispatchEvent(new FocusEvent('blur'))
    await calm()
    expect(shown()).toEqual(['1:t-3', '2:t-1,t-7', '9:t-9'])
  })

  it('leaves the arrows and a press of the mouse alone while nothing is lifted', async () => {
    await open()
    grip().focus()
    await key('ArrowRight')
    grip().dispatchEvent(new MouseEvent('click', { detail: 1, bubbles: true }))
    await calm()
    expect(shown()).toEqual(START)
    expect(grip().getAttribute('aria-pressed')).toBe('false')
  })
})

describe('BoardColumnsDialog', () => {
  const manage = async () => {
    await open()
    await press([...document.querySelectorAll('button')].find((item) => item.textContent?.trim() === 'Quản lý cột'))
  }
  const alert = () => dialog()!.querySelector('[role="alert"]')?.textContent?.trim()

  it('moves a column one place and keeps the focus on an arrow that works', async () => {
    await manage()
    api.columns.mockResolvedValue(paged([column('c-review', 'Chờ duyệt', 'IN_REVIEW', 1), column('c-todo', 'Cần làm', 'TODO', 2), column('c-qa', 'Kiểm thử', 'IN_REVIEW', 3)]))
    const reads = api.board.mock.calls.length
    await press(named('Đưa cột Chờ duyệt lên trước'))
    expect(api.orderColumns.mock.calls).toEqual([['p-app', ['c-review', 'c-todo', 'c-qa']]])
    expect(document.activeElement).toBe(named('Đưa cột Chờ duyệt ra sau'))
    expect(api.board.mock.calls.length).toBeGreaterThan(reads)
    await press(named('Đưa cột Cần làm ra sau'))
    expect(api.orderColumns.mock.lastCall).toEqual(['p-app', ['c-review', 'c-qa', 'c-todo']])
    expect([named('Đưa cột Chờ duyệt lên trước')!.disabled, named('Đưa cột Kiểm thử ra sau')!.disabled]).toEqual([true, true])
  })

  it('adds a column, and says what is wrong with a name', async () => {
    await manage()
    await press(dialogButton('Thêm cột'))
    expect(dialog()!.textContent).toContain('Vui lòng nhập tên cột.')
    await typeInto(field('Tên cột'), 'a'.repeat(51))
    await press(dialogButton('Thêm cột'))
    expect(dialog()!.textContent).toContain('Tên cột tối đa 50 ký tự.')
    expect(api.createColumn).not.toHaveBeenCalled()
    api.createColumn.mockRejectedValueOnce(apiError(409, 'project_column_name_taken'))
    await typeInto(field('Tên cột'), ' Chờ QA ')
    await press(dialogButton('Thêm cột'))
    expect(dialog()!.textContent).toContain('Dự án đã có cột tên này.')
    api.createColumn.mockResolvedValue(column('c-new', 'Chờ QA', 'IN_PROGRESS', 4))
    await press(dialogButton('Thêm cột'))
    expect(api.createColumn.mock.lastCall).toEqual(['p-app', { name: 'Chờ QA', status: 'IN_PROGRESS' }])
    expect(field('Tên cột').value).toBe('')
  })

  it('renames a column, and asks for nothing when the name stays', async () => {
    await manage()
    await press(named('Đổi tên cột Cần làm'))
    expect(document.activeElement).toBe(field('Tên cột'))
    await press(dialogButton('Lưu thay đổi'))
    expect(api.renameColumn).not.toHaveBeenCalled()
    await press(named('Đổi tên cột Cần làm'))
    await typeInto(field('Tên cột'), 'Việc mới')
    await press(dialogButton('Lưu thay đổi'))
    expect(api.renameColumn.mock.calls).toEqual([['p-app', 'c-todo', 'Việc mới']])
    expect(document.activeElement).toBe(named('Đổi tên cột Cần làm'))
  })

  it('deletes only a column whose status has another, into the one that is chosen', async () => {
    api.columns.mockResolvedValue(paged([column('c-todo', 'Cần làm', 'TODO', 1), column('c-review', 'Chờ duyệt', 'IN_REVIEW', 2), column('c-qa', 'Kiểm thử', 'IN_REVIEW', 3), column('c-ux', 'Duyệt UX', 'IN_REVIEW', 4)]))
    await manage()
    expect(named('Xoá cột Cần làm')).toBeNull()
    await press(named('Xoá cột Chờ duyệt'))
    expect(api.removeColumn).not.toHaveBeenCalled()
    await pick('Chuyển công việc sang', 'Duyệt UX')
    expect(optionTexts()).not.toContain('Cần làm')
    await press([...dialog()!.querySelectorAll<HTMLElement>('[data-edit] button')].find((item) => item.textContent?.trim() === 'Xoá cột'))
    expect(api.removeColumn.mock.calls).toEqual([['p-app', 'c-review', 'c-ux']])
  })

  it('names the one column that takes the tasks', async () => {
    await manage()
    await press(named('Xoá cột Kiểm thử'))
    expect(dialog()!.textContent).toContain('Công việc trong cột sẽ chuyển sang cột Chờ duyệt.')
    await press(dialogButton('Huỷ'))
    expect(dialog()!.querySelector('[data-edit]')).toBeNull()
    expect(document.activeElement).toBe(named('Xoá cột Kiểm thử'))
  })

  it.each([
    [apiError(409, 'project_columns_changed'), 'Các cột vừa được người khác thay đổi. Danh sách đã được làm mới, hãy thử lại.'],
    [apiError(409, 'project_archived'), 'Dự án đã được lưu trữ nên không sửa được. Hãy khôi phục trước.'],
    [apiError(404, 'not_found'), 'Các cột vừa được người khác thay đổi. Danh sách đã được làm mới, hãy thử lại.'],
  ])('says why a change is refused and reads the columns again (%s)', async (error, words) => {
    await manage()
    const reads = api.columns.mock.calls.length
    api.orderColumns.mockRejectedValueOnce(error)
    await press(named('Đưa cột Chờ duyệt lên trước'))
    expect(alert()).toBe(words)
    expect(api.columns.mock.calls.length).toBe(reads + 1)
  })

  it('offers no new column once there are twenty', async () => {
    api.columns.mockResolvedValue(paged(Array.from({ length: 20 }, (_, at) => column(`c-${at}`, `Cột ${at}`, 'TODO', at))))
    await manage()
    expect(dialog()!.textContent).toContain('Dự án đã có đủ 20 cột')
    expect(dialogButton('Thêm cột')).toBeUndefined()
  })
})
