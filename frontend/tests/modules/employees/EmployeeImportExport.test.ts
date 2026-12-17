import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useToast } from '@/composables/useToast'
import { IMPORT_POLL_LIMIT_MS, IMPORT_POLL_MS } from '@/modules/employees/composables/useEmployees'
import EmployeesPage from '@/modules/employees/pages/EmployeesPage.vue'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import type { ImportJob } from '@/modules/employees/types'
import { departmentsApi } from '@/modules/organization/services/departmentsApi'
import { positionsApi } from '@/modules/organization/services/positionsApi'
import { ApiError } from '@/services/http'
import { saveFile } from '@/utils/saveFile'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { dialog, pagedPositions, position, TREE } from '../../support/organization'
import { employee, pagedEmployees } from '../../support/employees'

vi.mock('@/modules/employees/services/employeesApi', () => ({ employeesApi: { list: vi.fn(), startImport: vi.fn(), getImport: vi.fn(), exportCsv: vi.fn() } }))
vi.mock('@/modules/organization/services/departmentsApi', () => ({ departmentsApi: { tree: vi.fn() } }))
vi.mock('@/modules/organization/services/positionsApi', () => ({ positionsApi: { list: vi.fn() } }))
vi.mock('@/utils/saveFile', () => ({ saveFile: vi.fn() }))

const api = vi.mocked(employeesApi)
const save = vi.mocked(saveFile)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const routes = [{ path: '/employees', name: 'employees', component: EmployeesPage, meta: { titleKey: 'employees.title' } }]
const VIEW = ['employee.view', 'department.view', 'position.view']
const IMPORTER = [...VIEW, 'employee.create', 'employee.import']
const open = (permissions: string[] = VIEW, path = '/employees') => mountPage(routes, path, permissions)
const apiError = (status: number, code: string, details: Record<string, unknown> = {}, fields: Record<string, string[]> = {}) => new ApiError({ status, code, message: code, details, fields })

const job = (overrides: Partial<ImportJob> = {}): ImportJob => ({
  id: 'job-1',
  mode: 'DRY_RUN',
  status: 'PENDING',
  total_rows: null,
  created_count: 0,
  error_count: 0,
  errors: [],
  started_at: null,
  finished_at: null,
  created_at: '2026-12-17T01:00:00+00:00',
  ...overrides,
})

const csv = () => new File(['employee_code,full_name,email\r\nE-9,Lê Hoa,hoa@example.test\r\n'], 'staff.csv', { type: 'text/csv' })

async function openImport(permissions = IMPORTER) {
  const page = await open(permissions)
  await page.wrapper.findAll('button').find((button) => button.text() === 'Nhập CSV')!.trigger('click')
  await settle()
  return page
}

async function chooseFile(file: File = csv()): Promise<void> {
  const input = dialog()!.querySelector('input[type="file"]') as HTMLInputElement
  Object.defineProperty(input, 'files', { value: [file], configurable: true })
  input.dispatchEvent(new Event('change', { bubbles: true }))
  await settle()
}

const dialogButton = (text: string) => [...dialog()!.querySelectorAll('button')].find((button) => button.textContent?.trim() === text) as HTMLButtonElement | undefined
const dialogText = () => dialog()?.textContent ?? ''

async function start(text = 'Kiểm tra file'): Promise<void> {
  dialogButton(text)!.click()
  await settle()
}

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.list.mockResolvedValue(pagedEmployees([employee()]))
  vi.mocked(departmentsApi.tree).mockResolvedValue(TREE)
  vi.mocked(positionsApi.list).mockResolvedValue(pagedPositions([position()]))
})

afterEach(unmountAll)

describe('the import and export buttons', () => {
  it('offers import only with employee.import AND employee.create, since an import creates employees', async () => {
    const both = await open(IMPORTER)
    expect(both.wrapper.text()).toContain('Nhập CSV')
    unmountAll()
    const onlyImport = await open([...VIEW, 'employee.import'])
    expect(onlyImport.wrapper.text()).not.toContain('Nhập CSV')
    unmountAll()
    const onlyCreate = await open([...VIEW, 'employee.create'])
    expect(onlyCreate.wrapper.text()).not.toContain('Nhập CSV')
  })

  it('offers export only with employee.export', async () => {
    const plain = await open(VIEW)
    expect(plain.wrapper.text()).not.toContain('Xuất CSV')
    unmountAll()
    const exporter = await open([...VIEW, 'employee.export'])
    expect(exporter.wrapper.text()).toContain('Xuất CSV')
  })
})

describe('export', () => {
  const exportButton = (wrapper: { findAll: (selector: string) => { text: () => string; trigger: (event: string) => Promise<void> }[] }) => wrapper.findAll('button').find((button) => button.text() === 'Xuất CSV')!

  it('asks for the filters and the sort of the list, not for its page, and saves the file under the name the server gave', async () => {
    const blob = new Blob(['a'])
    api.exportCsv.mockResolvedValue({ blob, filename: 'employees-20261217.csv' })
    const { wrapper } = await open([...VIEW, 'employee.export'], '/employees?page=3&per_page=50&sort=-joined_date&filter[q]=an&filter[status]=LEAVE')
    await exportButton(wrapper).trigger('click')
    await settle()
    expect(api.exportCsv).toHaveBeenCalledWith({ sort: '-joined_date', 'filter[q]': 'an', 'filter[status]': 'LEAVE' })
    expect(save).toHaveBeenCalledWith(blob, 'employees-20261217.csv')
    expect(toasts()).toContain('Đã tải file danh sách nhân viên.')
  })

  it('names the file itself when the server gave no name', async () => {
    api.exportCsv.mockResolvedValue({ blob: new Blob(['a']), filename: null })
    const { wrapper } = await open([...VIEW, 'employee.export'])
    await exportButton(wrapper).trigger('click')
    await settle()
    expect(save.mock.calls[0]?.[1]).toBe('employees.csv')
  })

  it('says how many there are and what one file holds when there are too many, and saves nothing', async () => {
    api.exportCsv.mockRejectedValue(apiError(422, 'export_too_large', { limit: 10000, count: 12000 }))
    const { wrapper } = await open([...VIEW, 'employee.export'])
    await exportButton(wrapper).trigger('click')
    await settle()
    expect(save).not.toHaveBeenCalled()
    const message = toasts().find((text) => text.includes('vượt mức'))
    expect(message).toContain('12.000')
    expect(message).toContain('10.000')
  })

  it('blocks a second click while the file is on its way', async () => {
    let finish: (value: { blob: Blob; filename: string | null }) => void = () => {}
    api.exportCsv.mockReturnValue(new Promise((resolve) => (finish = resolve)))
    const { wrapper } = await open([...VIEW, 'employee.export'])
    await exportButton(wrapper).trigger('click')
    await exportButton(wrapper).trigger('click')
    expect(api.exportCsv).toHaveBeenCalledTimes(1)
    finish({ blob: new Blob(['a']), filename: 'x.csv' })
    await settle()
  })
})

describe('import: choosing the file', () => {
  it('starts on the check-only mode, with the button locked until a file is chosen', async () => {
    await openImport()
    expect((dialog()!.querySelector('input[value="dry_run"]') as HTMLInputElement).checked).toBe(true)
    expect(dialogButton('Kiểm tra file')!.disabled).toBe(true)
    await chooseFile()
    expect(dialogButton('Kiểm tra file')!.disabled).toBe(false)
  })

  it('uses a button and words of its own for the choice of the file, not the box of the browser, and shows the name chosen', async () => {
    await openImport()
    expect(dialogText()).toContain('Chọn file CSV')
    expect(dialogText()).toContain('Chưa chọn file')
    const input = dialog()!.querySelector('input[type="file"]') as HTMLInputElement
    expect(dialog()!.querySelector(`label[for="${input.id}"]`)?.textContent).toContain('Chọn file CSV')
    await chooseFile()
    expect(dialogText()).toContain('staff.csv')
    expect(dialogText()).not.toContain('Chưa chọn file')
  })

  it('names the columns a file needs, and says that an import only creates', async () => {
    await openImport()
    expect(dialogText()).toContain('employee_code, full_name, email')
    expect(dialogText()).toContain('không ghi đè')
  })

  it('turns the button into "Nhập thật" when the real import is chosen', async () => {
    await openImport()
    ;(dialog()!.querySelector('input[value="commit"]') as HTMLInputElement).click()
    await settle()
    expect(dialogButton('Nhập thật')).toBeDefined()
  })

  it('refuses a file over 10 MB without uploading it', async () => {
    await openImport()
    const big = csv()
    Object.defineProperty(big, 'size', { value: 11 * 1024 * 1024 })
    await chooseFile(big)
    expect(dialogText()).toContain('File lớn hơn 10 MB.')
    expect(dialogButton('Kiểm tra file')!.disabled).toBe(true)
    expect(api.startImport).not.toHaveBeenCalled()
  })

  it('refuses an empty file', async () => {
    await openImport()
    await chooseFile(new File([], 'empty.csv'))
    expect(dialogText()).toContain('File trống.')
    expect(dialogButton('Kiểm tra file')!.disabled).toBe(true)
  })
})

describe('import: what the server refuses at once', () => {
  const tryFile = async (error: ApiError) => {
    api.startImport.mockRejectedValue(error)
    await openImport()
    await chooseFile()
    await start()
  }

  it('explains that another import is still running', async () => {
    await tryFile(apiError(409, 'import_in_progress'))
    expect(dialog()?.querySelector('p[role="alert"]')?.textContent).toContain('đang có một lần nhập chưa xong')
  })

  it('lists the confidential groups the person may not fill, by their Vietnamese names', async () => {
    await tryFile(apiError(403, 'import_columns_forbidden', { groups: ['salary', 'personal_data'] }))
    expect(dialogText()).toContain('Lương, Thông tin cá nhân')
    expect(dialogText()).not.toContain('personal_data')
  })

  it.each([
    ['csv_not_utf8', 'không phải UTF-8'],
    ['csv_binary', 'không phải file văn bản'],
    ['csv_too_large', 'lớn hơn 10 MB'],
    ['csv_too_many_rows', 'quá 10.000 dòng'],
    ['csv_empty', 'File trống'],
    ['csv_no_rows', 'chỉ có dòng tiêu đề'],
    ['csv_bad_header', 'tên các cột'],
  ])('explains %s in words', async (code, text) => {
    await tryFile(apiError(422, code))
    expect(dialogText()).toContain(text)
  })

  it('names the unknown and the missing columns', async () => {
    await tryFile(apiError(422, 'import_columns_unknown', { columns: ['nickname', 'age'] }))
    expect(dialogText()).toContain('nickname, age')
    unmountAll()
    await tryFile(apiError(422, 'import_columns_missing', { columns: ['email'] }))
    expect(dialogText()).toContain('thiếu cột bắt buộc: email')
  })

  it('puts a validation complaint about the file next to the file', async () => {
    await tryFile(apiError(422, 'validation_failed', {}, { file: ['The file field must be a file.'] }))
    expect(dialogText()).toContain('The file field must be a file.')
  })

  it('keeps the chosen file after a refusal, so the person can try again', async () => {
    await tryFile(apiError(409, 'import_in_progress'))
    expect(dialogButton('Kiểm tra file')!.disabled).toBe(false)
  })
})

describe('import: the check and the real run', () => {
  beforeEach(() => vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval', 'Date'] }))
  afterEach(() => vi.useRealTimers())

  const tick = async (ms: number) => {
    await vi.advanceTimersByTimeAsync(ms)
    await settle()
  }

  it('sends the file with the chosen mode, shows that it is working, and asks again until the job has ended', async () => {
    const file = csv()
    api.startImport.mockResolvedValue(job())
    api.getImport.mockResolvedValueOnce(job({ status: 'RUNNING' })).mockResolvedValue(job({ status: 'SUCCEEDED', total_rows: 120 }))
    await openImport()
    await chooseFile(file)
    await start()
    expect(api.startImport).toHaveBeenCalledWith(file, 'dry_run')
    expect(dialogText()).toContain('Đang kiểm tra file')
    expect(dialog()?.querySelector('[role="status"]')).not.toBeNull()
    await tick(IMPORT_POLL_MS + 100)
    expect(dialogText()).toContain('File hợp lệ: 120 dòng sẽ được tạo. Chưa ghi gì cả.')
    expect(api.getImport).toHaveBeenCalledTimes(2)
  })

  it('stops asking once the job has ended', async () => {
    api.startImport.mockResolvedValue(job())
    api.getImport.mockResolvedValue(job({ status: 'SUCCEEDED', total_rows: 3 }))
    await openImport()
    await chooseFile()
    await start()
    const calls = api.getImport.mock.calls.length
    await tick(IMPORT_POLL_MS * 10)
    expect(api.getImport).toHaveBeenCalledTimes(calls)
  })

  it('stops asking, and says so, when a job has not ended after the limit', async () => {
    api.startImport.mockResolvedValue(job())
    api.getImport.mockResolvedValue(job({ status: 'RUNNING' }))
    await openImport()
    await chooseFile()
    await start()
    await tick(IMPORT_POLL_LIMIT_MS + IMPORT_POLL_MS * 2)
    expect(dialogText()).toContain('chạy lâu hơn bình thường')
    const calls = api.getImport.mock.calls.length
    await tick(IMPORT_POLL_MS * 10)
    expect(api.getImport).toHaveBeenCalledTimes(calls)
  })

  it('stops asking when the person leaves the page', async () => {
    api.startImport.mockResolvedValue(job())
    api.getImport.mockResolvedValue(job({ status: 'RUNNING' }))
    await openImport()
    await chooseFile()
    await start()
    await tick(IMPORT_POLL_MS + 100)
    unmountAll()
    const calls = api.getImport.mock.calls.length
    await tick(IMPORT_POLL_MS * 10)
    expect(api.getImport).toHaveBeenCalledTimes(calls)
  })

  it('goes on asking when the dialog is only closed, and tells the person when a real import ends', async () => {
    api.startImport.mockResolvedValue(job({ mode: 'COMMIT' }))
    api.getImport.mockResolvedValueOnce(job({ mode: 'COMMIT', status: 'RUNNING' })).mockResolvedValue(job({ mode: 'COMMIT', status: 'SUCCEEDED', total_rows: 5, created_count: 5 }))
    await openImport()
    ;(dialog()!.querySelector('input[value="commit"]') as HTMLInputElement).click()
    await chooseFile()
    await start('Nhập thật')
    dialogButton('Đóng')?.click()
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await tick(IMPORT_POLL_MS + 100)
    expect(toasts()).toContain('Đã nhập 5 nhân viên.')
  })

  it('offers the real import after a good check, with the same file, and reads the list again when it ends', async () => {
    const file = csv()
    api.startImport.mockResolvedValueOnce(job()).mockResolvedValueOnce(job({ id: 'job-2', mode: 'COMMIT' }))
    api.getImport.mockImplementation(async () => (api.startImport.mock.calls.length === 1 ? job({ status: 'SUCCEEDED', total_rows: 2 }) : job({ id: 'job-2', mode: 'COMMIT', status: 'SUCCEEDED', total_rows: 2, created_count: 2 })))
    await openImport()
    await chooseFile(file)
    await start()
    await tick(50)
    api.list.mockClear()
    dialogButton('Nhập thật')!.click()
    await tick(50)
    expect(api.startImport).toHaveBeenLastCalledWith(file, 'commit')
    expect(dialogText()).toContain('Đã tạo 2 nhân viên.')
    expect(toasts()).toContain('Đã nhập 2 nhân viên.')
    expect(api.list).toHaveBeenCalled()
  })

  it('does not tell the person about a check that wrote nothing, nor read the list again', async () => {
    api.startImport.mockResolvedValue(job())
    api.getImport.mockResolvedValue(job({ status: 'SUCCEEDED', total_rows: 2 }))
    await openImport()
    await chooseFile()
    await start()
    api.list.mockClear()
    await tick(50)
    expect(toasts().some((text) => text.includes('Đã nhập'))).toBe(false)
    expect(api.list).not.toHaveBeenCalled()
  })

  it('shows the errors by row and column in words, never a value, and says how many there are in all', async () => {
    api.startImport.mockResolvedValue(job())
    api.getImport.mockResolvedValue(
      job({
        status: 'FAILED',
        total_rows: 600,
        error_count: 640,
        errors: [
          { row: 7, column: 'email', code: 'invalid_format' },
          { row: 9, column: 'employee_code', code: 'already_exists' },
          { row: 12, column: 'department_code', code: 'department_not_found' },
          { row: 15, column: null, code: 'wrong_cell_count' },
          { row: 20, column: 'salary', code: 'something_new' },
        ],
      }),
    )
    await openImport()
    await chooseFile()
    await start()
    const text = dialogText()
    expect(text).toContain('Không ghi gì cả. File có 640 lỗi')
    expect(text).toContain('Email')
    expect(text).toContain('Sai định dạng.')
    expect(text).toContain('Mã nhân viên')
    expect(text).toContain('Đã có nhân viên dùng giá trị này.')
    expect(text).toContain('Không có phòng ban nào mang mã này.')
    expect(text).toContain('Số ô của dòng không khớp')
    expect(text).toContain('Giá trị không hợp lệ (something_new).')
    expect(text).toContain('Chỉ hiện 5 lỗi đầu tiên trong tổng số 640 lỗi.')
    const rows = [...dialog()!.querySelectorAll('tbody tr')].map((row) => row.textContent)
    expect(rows).toHaveLength(5)
    expect(rows[0]).toContain('7')
  })

  it.each([
    ['timed_out', 'bị treo và đã bị dừng'],
    ['unexpected_error', 'lỗi bất ngờ'],
    ['forbidden', 'không có quyền nhập'],
    ['file_missing', 'không còn giữ file'],
    ['made_up_code', 'không hoàn tất'],
  ])('says a failure of the file as a whole (%s) in a sentence, with no table', async (code, sentence) => {
    api.startImport.mockResolvedValue(job())
    api.getImport.mockResolvedValue(job({ status: 'FAILED', error_count: 1, errors: [{ row: 0, column: null, code }] }))
    await openImport()
    await chooseFile()
    await start()
    expect(dialogText()).toContain(sentence)
    expect(dialog()!.querySelector('table')).toBeNull()
  })

  it('goes back to choosing a file, keeping the mode, and shows the form again', async () => {
    api.startImport.mockResolvedValue(job())
    api.getImport.mockResolvedValue(job({ status: 'FAILED', error_count: 1, errors: [{ row: 3, column: 'email', code: 'required' }] }))
    await openImport()
    ;(dialog()!.querySelector('input[value="commit"]') as HTMLInputElement).click()
    await chooseFile()
    await start('Nhập thật')
    dialogButton('Chọn file khác')!.click()
    await settle()
    expect(dialog()!.querySelector('input[type="file"]')).not.toBeNull()
    expect((dialog()!.querySelector('input[value="commit"]') as HTMLInputElement).checked).toBe(true)
    expect(dialogButton('Nhập thật')!.disabled).toBe(true)
  })

  it('shows a way to read the progress again when reading it fails', async () => {
    api.startImport.mockResolvedValue(job())
    api.getImport.mockRejectedValue(apiError(500, 'server_error'))
    await openImport()
    await chooseFile()
    await start()
    await tick(50)
    expect(dialogText()).toContain('Không đọc được tiến độ')
    expect(bodyButton('Thử lại')).toBeDefined()
  })

  it('blocks a second upload while the first one is being sent', async () => {
    let finish: (value: ImportJob) => void = () => {}
    api.startImport.mockReturnValue(new Promise((resolve) => (finish = resolve)))
    await openImport()
    await chooseFile()
    await start()
    await start()
    expect(api.startImport).toHaveBeenCalledTimes(1)
    finish(job({ status: 'SUCCEEDED', total_rows: 1 }))
    api.getImport.mockResolvedValue(job({ status: 'SUCCEEDED', total_rows: 1 }))
    await tick(50)
  })
})
