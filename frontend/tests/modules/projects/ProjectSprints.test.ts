import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToast } from '@/composables/useToast'
import ProjectPage from '@/modules/projects/pages/ProjectPage.vue'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { projectWorkspacesApi } from '@/modules/projects/services/projectWorkspacesApi'
import { tasksApi } from '@/modules/projects/services/tasksApi'
import type { Burndown } from '@/modules/projects/types'
import { ApiError } from '@/services/http'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { dialog, dialogButton, field, menuTexts, optionTexts, pick, typeInto } from '../../support/organization'
import { CAN, CAN_ARCHIVED, paged, project, sprint, SPRINT_3, workspace } from '../../support/projects'

vi.mock('@/modules/projects/services/projectsApi', () => ({
  projectsApi: { get: vi.fn(), members: vi.fn(), sprints: vi.fn(), createSprint: vi.fn(), updateSprint: vi.fn(), startSprint: vi.fn(), completeSprint: vi.fn(), removeSprint: vi.fn(), burndown: vi.fn() },
}))
vi.mock('@/modules/projects/services/projectWorkspacesApi', () => ({ projectWorkspacesApi: { list: vi.fn() } }))
vi.mock('@/modules/projects/services/tasksApi', () => ({ tasksApi: { list: vi.fn() } }))

const api = vi.mocked(projectsApi)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const routes = [
  { path: '/projects', name: 'projects', component: { render: () => null } },
  { path: '/projects/:id', name: 'project', component: ProjectPage },
  { path: '/project-workspaces/:id', name: 'project-workspace', component: { render: () => null } },
]
const refusal = (status: number, code: string, details: Record<string, unknown> = {}, fields: Record<string, string[]> = {}) => new ApiError({ status, code, message: code, details, fields })

const S4 = '0198a1c2-0000-7000-8000-0000000000b4'
const S5 = '0198a1c2-0000-7000-8000-0000000000b5'
const S2 = '0198a1c2-0000-7000-8000-0000000000b2'
const running = sprint({ goal: 'Thanh toán chạy được' })
const fourth = sprint({ id: S4, name: 'Sprint 4', status: 'PLANNED', start_date: '2027-01-11', end_date: '2027-01-24', started_at: null })
const fifth = sprint({ id: S5, name: 'Sprint 5', status: 'PLANNED', start_date: '2027-01-25', end_date: '2027-02-07', started_at: null })
const second = sprint({ id: S2, name: 'Sprint 2', status: 'COMPLETED', start_date: '2026-12-14', end_date: '2026-12-27', completed_at: '2026-12-26T05:00:00+00:00' })

const burndown = (overrides: Partial<Burndown> = {}): Burndown => ({
  sprint_id: SPRINT_3,
  timezone: 'UTC',
  total: 8,
  remaining: 5,
  days: [
    { date: '2026-12-28', total: 8, remaining: 7, ideal: 5.33 },
    { date: '2026-12-29', total: 8, remaining: 5, ideal: 2.67 },
    { date: '2026-12-30', total: null, remaining: null, ideal: 0 },
  ],
  ...overrides,
})

async function open(permissions: string[] = ['project.view', 'project_workspace.view', 'task.view']) {
  const page = await mountPage(routes, '/projects/p-app?tab=sprints', permissions)
  await settle()
  return page
}
const row = (id: string) => document.querySelector<HTMLElement>(`[data-sprint="${id}"]`)!
const button = (id: string, text: string) => [...row(id).querySelectorAll('button')].find((item) => item.textContent?.trim() === text)
const groups = () => [...document.querySelectorAll('[data-group]')].map((item) => `${item.querySelector('h2')!.textContent}: ${[...item.querySelectorAll('h3')].map((name) => name.textContent).join(', ')}`)
const alert = () => dialog()?.querySelector('[role="alert"]')?.textContent?.trim()
const press = async (item: HTMLElement | undefined) => {
  if (item === undefined) throw new Error('No such button')
  item.click()
  await new Promise((resolve) => setTimeout(resolve, 0))
  await settle()
}
async function act(id: string, action: string): Promise<void> {
  row(id).querySelector('button[aria-label^="Thao tác khác"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
  await new Promise((resolve) => setTimeout(resolve, 0))
  await press([...document.querySelectorAll<HTMLElement>('[role="menuitem"]')].find((item) => item.textContent?.trim() === action))
}
const day = (label: string, value: string) => typeInto(field(label), value)

beforeEach(() => {
  vi.resetAllMocks()
  vi.useFakeTimers({ toFake: ['Date'], now: new Date(2026, 11, 29, 9) })
  toast.clear()
  api.get.mockResolvedValue(project({ status: 'ACTIVE', abilities: CAN }))
  api.members.mockResolvedValue(paged([]))
  api.sprints.mockResolvedValue(paged([fifth, fourth, running, second]))
  api.burndown.mockResolvedValue(burndown())
  vi.mocked(tasksApi).list.mockResolvedValue(paged([]))
  vi.mocked(projectWorkspacesApi).list.mockResolvedValue(paged([workspace()]))
})
afterEach(() => {
  unmountAll()
  vi.useRealTimers()
})

describe('ProjectSprints: what it shows', () => {
  it('lists the running sprint, the ones to come from the nearest, then the completed ones', async () => {
    await open()
    expect(groups()).toEqual(['Đang chạy: Sprint 3', 'Sắp tới: Sprint 4, Sprint 5', 'Đã đóng: Sprint 2'])
    expect(row(SPRINT_3).textContent).toContain('28 thg 12, 2026 đến 10 thg 1, 2027')
    expect(row(SPRINT_3).textContent).toContain('Ngày 2 trên 14')
    expect(row(SPRINT_3).textContent).toContain('Thanh toán chạy được')
    expect(row(S2).textContent).toContain('Đóng ngày 26 thg 12, 2026')
  })

  it.each([[new Date(2026, 11, 26), 'Còn 2 ngày tới ngày bắt đầu'], [new Date(2027, 0, 10, 23), 'Ngày 14 trên 14'], [new Date(2027, 0, 13), 'Quá ngày kết thúc 3 ngày']])('says where the sprint is on %s', async (now, words) => {
    vi.setSystemTime(now)
    await open()
    expect(row(SPRINT_3).textContent).toContain(words)
  })

  it('opens the burndown of the running sprint, and that of a completed one when asked', async () => {
    await open()
    const zone = new Intl.DateTimeFormat().resolvedOptions().timeZone
    expect(api.burndown.mock.calls).toEqual([['p-app', SPRINT_3, zone]])
    expect(row(SPRINT_3).textContent).toContain('Còn 5 trên 8 công việc')
    await press(button(S2, 'Xem burndown'))
    expect(api.burndown.mock.lastCall).toEqual(['p-app', S2, zone])
    expect(row(S2).textContent).toContain('lúc đóng')
    expect(button(S2, 'Ẩn burndown')!.getAttribute('aria-expanded')).toBe('true')
    await press(button(S2, 'Ẩn burndown'))
    expect(row(S2).querySelector('[data-plot]')).toBeNull()
  })

  it('reads the burndown on show again once its sprint has new days', async () => {
    api.updateSprint.mockResolvedValue(running)
    await open()
    await act(SPRINT_3, 'Sửa')
    await day('Ngày kết thúc', '2027-01-09')
    api.burndown.mockClear()
    await press(dialogButton('Lưu thay đổi'))
    expect(api.updateSprint).toHaveBeenCalledOnce()
    expect(api.burndown).toHaveBeenCalledOnce()
  })

  it('leaves a day without numbers empty, in the chart and in the table', async () => {
    await open()
    expect(row(SPRINT_3).querySelector('[data-line="remaining"]')!.getAttribute('d')!.split('L')).toHaveLength(2)
    const cells = [...row(SPRINT_3).querySelectorAll('tbody tr')].map((line) => [...line.children].map((cell) => cell.textContent!.trim()))
    expect(cells).toEqual([['28 thg 12, 2026', '7', '8', '5,3'], ['29 thg 12, 2026', '5', '8', '2,7'], ['30 thg 12, 2026', '—Chưa có số liệu', '—Chưa có số liệu', '0']])
  })

  it('tells the numbers of the day pointed at', async () => {
    await open()
    const plot = row(SPRINT_3).querySelector<HTMLElement>('[data-plot]')!
    vi.spyOn(plot, 'getBoundingClientRect').mockReturnValue({ left: 100, width: 200 } as DOMRect)
    const point = async (clientX: number) => {
      plot.dispatchEvent(new PointerEvent('pointermove', { clientX }))
      await settle()
      return plot.querySelector('[data-tooltip]')!.textContent
    }
    expect(await point(190)).toBe('29 thg 12, 2026Còn lại5Lý tưởng2,7')
    expect(await point(900)).toBe('30 thg 12, 2026Chưa có số liệuLý tưởng0')
    plot.dispatchEvent(new PointerEvent('pointerleave'))
    await settle()
    expect(plot.querySelector('[data-tooltip]')).toBeNull()
  })

  it.each([
    ['no task', burndown({ total: 0, remaining: 0, days: [{ date: '2026-12-28', total: 0, remaining: 0, ideal: 0 }] }), 'Sprint chưa có công việc nào'],
    ['no day with numbers', burndown({ days: [{ date: '2026-12-28', total: null, remaining: null, ideal: 0 }] }), 'Chưa có số liệu trong các ngày'],
  ])('shows words and no chart with %s', async (_what, answer, words) => {
    api.burndown.mockResolvedValue(answer)
    await open()
    expect(row(SPRINT_3).textContent).toContain(words)
    expect(row(SPRINT_3).querySelector('[data-plot]')).toBeNull()
  })

  it('offers to read again what could not be read', async () => {
    api.burndown.mockRejectedValueOnce(refusal(500, 'server_error'))
    await open()
    expect(row(SPRINT_3).textContent).toContain('Không tải được burndown.')
    await press(button(SPRINT_3, 'Thử lại'))
    expect(row(SPRINT_3).querySelector('[data-plot]')).not.toBeNull()
    unmountAll()
    api.sprints.mockRejectedValue(refusal(500, 'server_error'))
    await open()
    expect(document.body.textContent).toContain('Không tải được danh sách sprint')
  })

  it('leads to the tasks of a sprint, for those who see tasks', async () => {
    const { router } = await open()
    row(S4).querySelector('a')!.click()
    await settle()
    expect(router.currentRoute.value.fullPath).toContain('/projects/p-app?')
    expect(router.currentRoute.value.query).toEqual({ 'filter[sprint_id]': S4 })
    unmountAll()
    await open(['project.view'])
    expect(document.querySelectorAll('[data-sprint] a')).toHaveLength(0)
  })

  it.each([['who only looks', {}], ['of an archived project', { status: 'ARCHIVED' as const, abilities: CAN_ARCHIVED }]])('has nothing to change for a person %s', async (_who, overrides) => {
    api.get.mockResolvedValue(project({ status: 'ACTIVE', ...overrides }))
    await open()
    const words = [...document.querySelectorAll('[data-group] button')].map((item) => item.textContent?.trim())
    expect(words).toEqual(['Xem burndown'])
    unmountAll()
    api.sprints.mockResolvedValue(paged([]))
    await open()
    expect(document.body.textContent).toContain('Chưa có sprint nào')
    expect(bodyButton('Tạo sprint')).toBeUndefined()
  })

  it('shows ten completed sprints, then more', async () => {
    api.sprints.mockResolvedValue(paged(Array.from({ length: 13 }, (_, index) => sprint({ ...second, id: `s-${index}`, name: `Cũ ${index}` }))))
    await open()
    expect(document.querySelectorAll('[data-sprint]')).toHaveLength(10)
    await press(bodyButton('Hiện thêm (còn 3)'))
    expect(document.querySelectorAll('[data-sprint]')).toHaveLength(13)
    expect(document.body.textContent).toContain('Chưa có sprint nào đang chạy.')
  })
})

describe('ProjectSprints: creating and changing', () => {
  it('creates one from the days behind the last', async () => {
    api.createSprint.mockResolvedValue(sprint({ name: 'Sprint 6' }))
    await open()
    await press(bodyButton('Tạo sprint'))
    expect([field('Ngày bắt đầu').value, field('Ngày kết thúc').value]).toEqual(['2027-02-08', '2027-02-21'])
    await press(dialogButton('Tạo sprint'))
    expect(alert()).toBe('Vui lòng nhập tên sprint.')
    await typeInto(field('Tên sprint'), ' Sprint 6 ')
    api.sprints.mockClear()
    await press(dialogButton('Tạo sprint'))
    expect(api.createSprint.mock.calls).toEqual([['p-app', { name: 'Sprint 6', goal: null, start_date: '2027-02-08', end_date: '2027-02-21' }]])
    expect(toasts()).toEqual(['Đã tạo Sprint 6'])
    expect(api.sprints).toHaveBeenCalledTimes(1)
    expect(dialog()).toBeNull()
  })

  it.each([['2027-02-07', 'Ngày kết thúc không được trước ngày bắt đầu.'], ['2027-05-09', 'Sprint dài tối đa 90 ngày.'], ['', 'Vui lòng chọn ngày.']])('does not send an end on "%s"', async (end, words) => {
    await open()
    await press(bodyButton('Tạo sprint'))
    await typeInto(field('Tên sprint'), 'S')
    await day('Ngày kết thúc', end)
    await press(dialogButton('Tạo sprint'))
    expect(alert()).toBe(words)
    expect(api.createSprint).not.toHaveBeenCalled()
  })

  it('names the sprint that has the days, also one made a moment ago', async () => {
    const days = { start_date: '2027-01-11', end_date: '2027-01-24' }
    api.createSprint.mockRejectedValueOnce(refusal(409, 'sprint_dates_overlap', { sprint_id: S4, ...days }))
    await open()
    await press(bodyButton('Tạo sprint'))
    await typeInto(field('Tên sprint'), 'S')
    await press(dialogButton('Tạo sprint'))
    expect(alert()).toBe('Ngày bị trùng với Sprint 4 (11 thg 1, 2027 đến 24 thg 1, 2027).')

    api.createSprint.mockRejectedValueOnce(refusal(409, 'sprint_dates_overlap', { sprint_id: 's-new', ...days }))
    api.sprints.mockResolvedValue(paged([running, sprint({ ...fourth, id: 's-new', name: 'Vừa tạo' })]))
    await press(dialogButton('Tạo sprint'))
    expect(alert()).toContain('trùng với Vừa tạo (')
    api.createSprint.mockRejectedValueOnce(refusal(409, 'sprint_dates_overlap', { sprint_id: 's-unknown', ...days }))
    await press(dialogButton('Tạo sprint'))
    expect(alert()).toContain('trùng với một sprint khác (11 thg 1')
    api.createSprint.mockRejectedValueOnce(refusal(409, 'sprint_dates_overlap'))
    await press(dialogButton('Tạo sprint'))
    expect(alert()).toBe('Ngày bị trùng với một sprint khác chưa đóng.')
    expect(field('Tên sprint').value).toBe('S')
  })

  it('puts what the API refuses of a field at that field', async () => {
    api.createSprint.mockRejectedValueOnce(refusal(422, 'validation_failed', {}, { end_date: ['Ngày sai.'] })).mockRejectedValueOnce(refusal(422, 'sprint_dates_invalid'))
    await open()
    await press(bodyButton('Tạo sprint'))
    await typeInto(field('Tên sprint'), 'S')
    await press(dialogButton('Tạo sprint'))
    expect(alert()).toBe('Ngày sai.')
    await press(dialogButton('Tạo sprint'))
    expect(alert()).toContain('Ngày kết thúc phải từ ngày bắt đầu trở đi')
  })

  it('sends only what changed, and keeps the first day of a running sprint', async () => {
    api.updateSprint.mockResolvedValue(running)
    await open()
    await act(SPRINT_3, 'Sửa')
    expect(field('Ngày bắt đầu').disabled).toBe(true)
    expect(dialogButton('Lưu thay đổi')!.disabled).toBe(true)
    await day('Ngày kết thúc', '2027-01-09')
    await typeInto(field('Mục tiêu'), '')
    await press(dialogButton('Lưu thay đổi'))
    expect(api.updateSprint.mock.calls).toEqual([['p-app', SPRINT_3, { goal: null, end_date: '2027-01-09' }]])
    expect(toasts()).toEqual(['Đã lưu Sprint 3'])
  })

  it.each([
    ['sprint_start_date_locked', 'Sprint vừa được bắt đầu nên không đổi được ngày bắt đầu.'],
    ['sprint_completed', 'Sprint này đã đóng nên không sửa được.'],
    ['project_archived', 'Dự án đã được lưu trữ nên không sửa được. Hãy khôi phục trước.'],
    ['something_new', 'Không thực hiện được. Kiểm tra lại thông tin rồi thử lại.'],
  ])('closes the form and reads everything again on %s', async (code, words) => {
    api.updateSprint.mockRejectedValue(refusal(409, code))
    await open()
    await act(S4, 'Sửa')
    await day('Ngày bắt đầu', '2027-01-12')
    api.sprints.mockClear()
    await press(dialogButton('Lưu thay đổi'))
    expect(toasts()).toEqual([words])
    expect(dialog()).toBeNull()
    expect(api.get).toHaveBeenCalledTimes(2)
    expect(api.sprints).toHaveBeenCalledTimes(1)
  })
})

describe('ProjectSprints: starting, completing, deleting', () => {
  it('starts one only when none runs, after the question', async () => {
    await open()
    expect(button(S4, 'Bắt đầu')!.disabled).toBe(true)
    expect(document.getElementById(button(S4, 'Bắt đầu')!.getAttribute('aria-describedby')!)!.textContent).toContain('Đóng sprint đang chạy trước')
    unmountAll()
    api.sprints.mockResolvedValue(paged([fourth]))
    api.startSprint.mockResolvedValue(fourth)
    await open()
    await press(button(S4, 'Bắt đầu'))
    expect(api.startSprint).not.toHaveBeenCalled()
    await press(bodyButton('Bắt đầu sprint'))
    expect(api.startSprint.mock.calls).toEqual([['p-app', S4]])
    expect(toasts()).toEqual(['Sprint 4 đang chạy'])
  })

  it.each([
    [409, 'sprint_already_active', 'Dự án đang có một sprint chạy. Hãy đóng sprint đó trước.'],
    [409, 'sprint_not_planned', 'Sprint này đã bắt đầu hoặc đã đóng, nên không bắt đầu lại hay xoá được.'],
    [404, 'not_found', 'Sprint 4 không còn nữa, danh sách đã được làm mới.'],
  ])('says why it does not start (%i %s)', async (status, code, words) => {
    api.sprints.mockResolvedValue(paged([fourth]))
    api.startSprint.mockRejectedValue(refusal(status, code))
    await open()
    await press(button(S4, 'Bắt đầu'))
    await press(bodyButton('Bắt đầu sprint'))
    expect(toasts()).toEqual([words])
    expect(api.sprints).toHaveBeenCalledTimes(2)
  })

  it('completes only once it is told where the unfinished tasks go', async () => {
    api.completeSprint.mockResolvedValue(running)
    await open()
    await press(button(SPRINT_3, 'Đóng sprint'))
    expect(dialog()!.textContent).toContain('Còn 5 công việc chưa xong.')
    expect(field('Chuyển công việc chưa xong đến').textContent).toContain('Chọn Backlog hoặc một sprint sắp tới')
    await press(dialogButton('Đóng sprint'))
    expect(alert()).toBe('Vui lòng chọn nơi chuyển công việc chưa xong.')
    expect(api.completeSprint).not.toHaveBeenCalled()
    await pick('Chuyển công việc chưa xong đến', 'Sprint 4')
    await press(dialogButton('Đóng sprint'))
    expect(api.completeSprint.mock.calls).toEqual([['p-app', SPRINT_3, S4]])
    expect(toasts()).toEqual(['Đã đóng Sprint 3'])
    expect(dialog()).toBeNull()
  })

  it('sends the tasks to the backlog as null, and offers only sprints to come', async () => {
    api.completeSprint.mockResolvedValue(running)
    await open()
    await press(button(SPRINT_3, 'Đóng sprint'))
    field('Chuyển công việc chưa xong đến').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(optionTexts()).toEqual(['Backlog', 'Sprint 4', 'Sprint 5'])
    unmountAll()
    await open()
    await press(button(SPRINT_3, 'Đóng sprint'))
    await pick('Chuyển công việc chưa xong đến', 'Backlog')
    await press(dialogButton('Đóng sprint'))
    expect(api.completeSprint.mock.calls).toEqual([['p-app', SPRINT_3, null]])
  })

  it('asks nothing when nothing is left, and asks when it could not count', async () => {
    api.completeSprint.mockResolvedValue(running)
    api.burndown.mockResolvedValue(burndown({ remaining: 0 }))
    await open()
    await press(button(SPRINT_3, 'Đóng sprint'))
    expect(dialog()!.textContent).toContain('đã xong hoặc đã huỷ')
    await press(dialogButton('Đóng sprint'))
    expect(api.completeSprint.mock.calls).toEqual([['p-app', SPRINT_3, null]])
    unmountAll()
    api.burndown.mockRejectedValue(refusal(500, 'server_error'))
    await open()
    await press(button(SPRINT_3, 'Đóng sprint'))
    expect(dialog()!.textContent).toContain('Chưa đếm được')
    await press(dialogButton('Đóng sprint'))
    expect(api.completeSprint).toHaveBeenCalledTimes(1)
  })

  it('keeps the question open when the target has gone, and closes it when the sprint no longer runs', async () => {
    api.completeSprint.mockRejectedValueOnce(refusal(422, 'sprint_target_invalid')).mockRejectedValueOnce(refusal(409, 'sprint_not_active'))
    await open()
    await press(button(SPRINT_3, 'Đóng sprint'))
    await pick('Chuyển công việc chưa xong đến', 'Sprint 4')
    await press(dialogButton('Đóng sprint'))
    expect(alert()).toBe('Sprint vừa chọn không còn nhận công việc. Hãy chọn nơi khác.')
    expect(field('Chuyển công việc chưa xong đến').textContent).toContain('Chọn Backlog')
    await pick('Chuyển công việc chưa xong đến', 'Backlog')
    await press(dialogButton('Đóng sprint'))
    expect(dialog()).toBeNull()
    expect(toasts()).toEqual(['Sprint này không còn chạy nên không đóng được.'])
  })

  it('deletes only a sprint to come, after the question', async () => {
    api.removeSprint.mockResolvedValue(undefined)
    await open()
    row(SPRINT_3).querySelector('button[aria-label^="Thao tác khác"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
    await new Promise((resolve) => setTimeout(resolve, 0))
    expect(menuTexts()).toEqual(['Sửa'])
    unmountAll()
    await open()
    await act(S5, 'Xoá')
    expect(document.body.textContent).toContain('Công việc trong sprint sẽ về Backlog')
    await press(bodyButton('Xoá sprint'))
    expect(api.removeSprint.mock.calls).toEqual([['p-app', S5]])
    expect(toasts()).toEqual(['Đã xoá Sprint 5'])
  })
})
