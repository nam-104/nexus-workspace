import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToast } from '@/composables/useToast'
import PositionsPage from '@/modules/organization/pages/PositionsPage.vue'
import { positionsApi } from '@/modules/organization/services/positionsApi'
import { ApiError } from '@/services/http'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { dialog, dialogButton, field, pagedPositions, position, typeInto } from '../../support/organization'

vi.mock('@/modules/organization/services/positionsApi', () => ({
  positionsApi: { list: vi.fn(), create: vi.fn(), update: vi.fn(), remove: vi.fn() },
}))

const api = vi.mocked(positionsApi)
const toast = useToast()
const routes = [{ path: '/organization/positions', name: 'positions', component: PositionsPage, meta: { titleKey: 'organization.positionsTitle' } }]
const ALL = ['position.view', 'position.create', 'position.update', 'position.delete']
const open = (permissions: string[] = ['position.view'], path = '/organization/positions') => mountPage(routes, path, permissions)

const DEV = position()
const LEAD = position({ id: 'p-lead', name: 'Trưởng nhóm', code: 'LEAD', level: 5 })
const apiError = (status: number, code: string, fields: Record<string, string[]> = {}) => new ApiError({ status, code, message: code, fields })

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.list.mockResolvedValue(pagedPositions([DEV, LEAD]))
})

afterEach(unmountAll)

describe('PositionsPage: the list', () => {
  it('lists the positions with their code, level and date', async () => {
    const { wrapper } = await open()
    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(2)
    expect(rows[0]?.text()).toContain('Lập trình viên')
    expect(rows[0]?.text()).toContain('DEV')
    expect(rows[0]?.text()).toContain('2')
    expect(rows[0]?.text()).toMatch(/2026/)
    expect(rows[1]?.text()).toContain('Trưởng nhóm')
  })

  it('asks the API for the page, size, sort and code of the address, and sorts by name by default', async () => {
    await open(['position.view'], '/organization/positions?page=2&per_page=50&sort=-level&filter[code]=DEV')
    expect(api.list).toHaveBeenCalledWith({ page: 2, per_page: 50, sort: '-level', 'filter[code]': 'DEV' })
    api.list.mockClear()
    unmountAll()
    await open()
    expect(api.list).toHaveBeenCalledWith({ page: 1, per_page: 20, sort: 'name' })
  })

  it('puts a click on a sortable header, level included, into the address', async () => {
    const { wrapper, router } = await open()
    await wrapper.findAll('th button').find((button) => button.text().includes('Cấp bậc'))!.trigger('click')
    await settle()
    expect(router.currentRoute.value.query.sort).toBe('level')
    expect(api.list).toHaveBeenLastCalledWith({ page: 1, per_page: 20, sort: 'level' })
  })

  it('pages the list and keeps the page in the address', async () => {
    api.list.mockResolvedValue(pagedPositions([DEV], { total: 45, per_page: 20 }))
    const { wrapper, router } = await open()
    await wrapper.get('button[aria-label="Trang sau"]').trigger('click')
    await settle()
    expect(router.currentRoute.value.query.page).toBe('2')
  })

  it('shows an error with a retry and an empty state, and says what to do in each', async () => {
    api.list.mockRejectedValue(apiError(500, 'server_error'))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được danh sách vị trí')
    api.list.mockResolvedValue(pagedPositions([]))
    await wrapper.findAll('button').find((button) => button.text() === 'Thử lại')!.trigger('click')
    await settle()
    expect(wrapper.text()).toContain('Chưa có vị trí nào')
  })
})

describe('PositionsPage: the code filter', () => {
  it('tells the person the whole code is needed, because the API matches it exactly', async () => {
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Nhập đúng toàn bộ mã')
  })

  it('writes the code in capitals at once, while it is typed, not after the pause', async () => {
    const { wrapper } = await open()
    const input = wrapper.get('input[type="search"]')
    await input.setValue('lead-1')
    expect((input.element as HTMLInputElement).value).toBe('LEAD-1')
  })

  describe('over time', () => {
    beforeEach(() => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] }))
    afterEach(() => vi.useRealTimers())

    it('waits for a pause, writes the code in capitals to the address and asks the API', async () => {
      const { wrapper, router } = await open()
      await wrapper.get('input[type="search"]').setValue('lead')
      expect(api.list).toHaveBeenCalledTimes(1)
      await vi.advanceTimersByTimeAsync(350)
      await settle()
      expect(router.currentRoute.value.query['filter[code]']).toBe('LEAD')
      expect(api.list).toHaveBeenLastCalledWith({ page: 1, per_page: 20, sort: 'name', 'filter[code]': 'LEAD' })
    })
  })

  it('fills the box from the address after a reload, and says so when nothing has that code', async () => {
    api.list.mockResolvedValue(pagedPositions([]))
    const { wrapper } = await open(['position.view'], '/organization/positions?filter[code]=NOPE')
    expect((wrapper.get('input[type="search"]').element as HTMLInputElement).value).toBe('NOPE')
    expect(wrapper.text()).toContain('Không có vị trí khớp')
  })
})

describe('PositionsPage: what the person may do', () => {
  it('offers no action column and no create button to someone who may only view', async () => {
    const { wrapper } = await open()
    expect(wrapper.find('button[aria-label^="Sửa vị trí"]').exists()).toBe(false)
    expect(wrapper.find('button[aria-label^="Xoá vị trí"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Tạo vị trí')
  })

  it('offers each action only with its own permission', async () => {
    const { wrapper } = await open(['position.view', 'position.update'])
    expect(wrapper.find('button[aria-label="Sửa vị trí Lập trình viên"]').exists()).toBe(true)
    expect(wrapper.find('button[aria-label="Xoá vị trí Lập trình viên"]').exists()).toBe(false)
  })
})

describe('PositionsPage: create', () => {
  async function openCreate() {
    const page = await open(ALL)
    await page.wrapper.findAll('button').find((button) => button.text() === 'Tạo vị trí')!.trigger('click')
    await settle()
    return page
  }

  it('starts with level 1 and sends the level as a number', async () => {
    api.create.mockResolvedValue(DEV)
    await openCreate()
    expect(field('Cấp bậc').value).toBe('1')
    await typeInto(field('Tên vị trí'), '  Kỹ sư cao cấp ')
    await typeInto(field('Mã vị trí'), 'sr-dev')
    await typeInto(field('Cấp bậc'), '5')
    dialogButton('Tạo vị trí')!.click()
    await settle()
    expect(api.create).toHaveBeenCalledWith('Kỹ sư cao cấp', 'SR-DEV', 5)
    expect(typeof api.create.mock.calls[0]?.[2]).toBe('number')
    expect(toast.toasts.value.map((item) => item.message)).toContain('Đã tạo vị trí Kỹ sư cao cấp')
    expect(dialog()).toBeNull()
  })

  it.each(['abc', '0', '100', '5.5', '-3', ''])('does not send the level "%s"', async (level) => {
    await openCreate()
    await typeInto(field('Tên vị trí'), 'Kỹ sư')
    await typeInto(field('Mã vị trí'), 'ENG')
    await typeInto(field('Cấp bậc'), level)
    dialogButton('Tạo vị trí')!.click()
    await settle()
    expect(api.create).not.toHaveBeenCalled()
    expect(dialog()?.textContent).toContain('Cấp bậc phải là số nguyên từ 1 đến 99')
  })

  it('checks the name and code before sending anything', async () => {
    await openCreate()
    await typeInto(field('Mã vị trí'), 'bad code!')
    dialogButton('Tạo vị trí')!.click()
    await settle()
    expect(api.create).not.toHaveBeenCalled()
    expect(dialog()?.textContent).toContain('Vui lòng nhập tên')
    expect(dialog()?.textContent).toContain('Mã gồm chữ hoa')
  })

  it('puts "code taken" next to the code and keeps what was typed', async () => {
    api.create.mockRejectedValue(apiError(409, 'position_code_taken'))
    await openCreate()
    await typeInto(field('Tên vị trí'), 'Kỹ sư')
    await typeInto(field('Mã vị trí'), 'DEV')
    dialogButton('Tạo vị trí')!.click()
    await settle()
    expect(field('Mã vị trí').getAttribute('aria-invalid')).toBe('true')
    expect(dialog()?.textContent).toContain('Mã này đã được vị trí khác dùng')
    expect(dialog()?.querySelector('form > p[role="alert"]')).toBeNull()
    expect(field('Tên vị trí').value).toBe('Kỹ sư')
  })

  it('puts a server complaint about the level next to the level', async () => {
    api.create.mockRejectedValue(apiError(422, 'validation_failed', { level: ['The level field must be between 1 and 99.'] }))
    await openCreate()
    await typeInto(field('Tên vị trí'), 'Kỹ sư')
    await typeInto(field('Mã vị trí'), 'ENG')
    dialogButton('Tạo vị trí')!.click()
    await settle()
    expect(field('Cấp bậc').getAttribute('aria-invalid')).toBe('true')
  })
})

describe('PositionsPage: edit', () => {
  async function openEdit(name = 'Lập trình viên') {
    const page = await open(ALL)
    await page.wrapper.get(`button[aria-label="Sửa vị trí ${name}"]`).trigger('click')
    await settle()
    return page
  }

  it('fills the form, keeps Save off until something changed and sends only the level that changed', async () => {
    api.update.mockResolvedValue(position({ level: 7 }))
    await openEdit()
    expect(field('Tên vị trí').value).toBe('Lập trình viên')
    expect(field('Cấp bậc').value).toBe('2')
    expect(dialogButton('Lưu thay đổi')!.disabled).toBe(true)
    await typeInto(field('Cấp bậc'), '7')
    expect(dialogButton('Lưu thay đổi')!.disabled).toBe(false)
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(api.update).toHaveBeenCalledWith('p-dev', { level: 7 })
    expect(typeof api.update.mock.calls[0]?.[1].level).toBe('number')
    expect(toast.toasts.value.map((item) => item.message)).toContain('Đã cập nhật vị trí Lập trình viên')
  })

  it('sends only the name when only the name changed', async () => {
    api.update.mockResolvedValue(DEV)
    await openEdit()
    await typeInto(field('Tên vị trí'), 'Kỹ sư phần mềm')
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(api.update).toHaveBeenCalledWith('p-dev', { name: 'Kỹ sư phần mềm' })
  })

  it('takes a position that is gone as news: the dialog closes, it says so and the list is read again', async () => {
    api.update.mockRejectedValue(apiError(404, 'not_found'))
    await openEdit()
    await typeInto(field('Tên vị trí'), 'Kỹ sư')
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(dialog()).toBeNull()
    expect(toast.toasts.value.map((item) => [item.variant, item.message])).toEqual([['info', 'Vị trí Lập trình viên đã được xoá trước đó.']])
    expect(api.list).toHaveBeenCalledTimes(2)
  })

  it('says something for a refusal with a code it does not know', async () => {
    api.update.mockRejectedValue(apiError(409, 'something_new'))
    await openEdit()
    await typeInto(field('Tên vị trí'), 'Kỹ sư')
    dialogButton('Lưu thay đổi')!.click()
    await settle()
    expect(dialog()?.querySelector('[role="alert"]')?.textContent).toContain('Không thực hiện được thao tác này')
  })
})

describe('PositionsPage: delete', () => {
  async function askDelete(name = 'Lập trình viên') {
    const page = await open(ALL)
    await page.wrapper.get(`button[aria-label="Xoá vị trí ${name}"]`).trigger('click')
    await settle()
    return page
  }

  it('asks first, naming the position, and does nothing when the answer is no', async () => {
    await askDelete()
    expect(document.body.textContent).toContain('Xoá vị trí Lập trình viên?')
    bodyButton('Huỷ')!.click()
    await settle()
    expect(api.remove).not.toHaveBeenCalled()
  })

  it('deletes after the answer yes, says so and reads the list again', async () => {
    api.remove.mockResolvedValue(undefined)
    await askDelete()
    bodyButton('Xoá vị trí')!.click()
    await settle()
    expect(api.remove).toHaveBeenCalledWith('p-dev')
    expect(toast.toasts.value.map((item) => item.message)).toContain('Đã xoá vị trí Lập trình viên')
    expect(api.list).toHaveBeenCalledTimes(2)
  })

  it('tells why a position held by people cannot be deleted', async () => {
    api.remove.mockRejectedValue(apiError(409, 'position_in_use'))
    await askDelete()
    bodyButton('Xoá vị trí')!.click()
    await settle()
    expect(toast.toasts.value.find((item) => item.variant === 'error')?.message).toContain('Vẫn còn nhân viên giữ vị trí này')
  })

  it('takes a position someone else deleted as news, not as an error', async () => {
    api.remove.mockRejectedValue(apiError(404, 'not_found'))
    await askDelete()
    bodyButton('Xoá vị trí')!.click()
    await settle()
    expect(toast.toasts.value.map((item) => item.variant)).toEqual(['info'])
    expect(api.list).toHaveBeenCalledTimes(2)
  })
})
