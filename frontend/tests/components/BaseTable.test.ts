import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import BaseTable from '@/components/data-display/BaseTable.vue'
import { i18n } from '@/i18n'
import type { TableColumn } from '@/types/table'

interface Person {
  id: number
  name: string
  email: string
  status: string
}

const columns: TableColumn[] = [
  { key: 'name', label: 'Họ và tên', sortable: true, rowHeader: true, sticky: true },
  { key: 'email', label: 'Email', sortable: true },
  { key: 'status', label: 'Trạng thái' },
  { key: 'actions', label: 'Hành động', align: 'right', hideLabel: true },
]

const rows: Person[] = [
  { id: 1, name: 'An', email: 'an@example.com', status: 'ACTIVE' },
  { id: 2, name: 'Bình', email: 'binh@example.com', status: 'INVITED' },
  { id: 3, name: 'Chi', email: 'chi@example.com', status: 'LEAVE' },
]

function make(props: Record<string, unknown> = {}, slots: Record<string, unknown> = {}) {
  return mount(BaseTable<Person>, {
    props: { label: 'Danh sách nhân viên', columns, rows, ...props },
    slots: slots as never,
    global: { plugins: [i18n] },
  })
}

const headers = (wrapper: ReturnType<typeof make>) => wrapper.findAll('thead th')
const bodyRows = (wrapper: ReturnType<typeof make>) => wrapper.findAll('tbody tr')

describe('BaseTable structure', () => {
  it('is a real table named by its label', () => {
    const wrapper = make()
    expect(wrapper.find('table').exists()).toBe(true)
    expect(wrapper.get('caption').text()).toBe('Danh sách nhân viên')
    expect(wrapper.get('caption').classes()).toContain('sr-only')
  })

  it('renders one header cell per column, as column headers', () => {
    const wrapper = make()
    expect(headers(wrapper)).toHaveLength(4)
    for (const header of headers(wrapper)) expect(header.attributes('scope')).toBe('col')
  })

  it('renders one row per item with the value of each column', () => {
    const wrapper = make()
    expect(bodyRows(wrapper)).toHaveLength(3)
    expect(bodyRows(wrapper)[1]?.text()).toContain('binh@example.com')
    expect(bodyRows(wrapper)[1]?.text()).toContain('INVITED')
  })

  it('renders the row header cell as <th scope="row">', () => {
    const first = bodyRows(make())[0]
    const cell = first?.get('th')
    expect(cell?.attributes('scope')).toBe('row')
    expect(cell?.text()).toBe('An')
    expect(first?.findAll('td')).toHaveLength(3)
  })

  it('shows a hidden-label column title to screen readers only', () => {
    const header = headers(make())[3]
    expect(header?.text()).toBe('Hành động')
    expect(header?.get('span').classes()).toContain('sr-only')
  })

  it('keeps the title of a sortable column with a hidden label for screen readers only', () => {
    const wrapper = make({ columns: [{ key: 'name', label: 'Họ và tên', sortable: true, hideLabel: true }] })
    const title = headers(wrapper)[0]?.get('button span')
    expect(title?.text()).toBe('Họ và tên')
    expect(title?.classes()).toContain('sr-only')
  })

  it('aligns a right-aligned column, header and cells', () => {
    const wrapper = make()
    expect(headers(wrapper)[3]?.classes()).toContain('text-right')
    expect(bodyRows(wrapper)[0]?.findAll('td')[2]?.classes()).toContain('text-right')
    expect(headers(wrapper)[1]?.classes()).toContain('text-left')
  })

  it('renders a cell through its slot with the row and the value', () => {
    const wrapper = make({}, { 'cell-status': '<template #cell-status="{ row, value }"><b class="chip">{{ row.name }}:{{ value }}</b></template>' })
    const chips = wrapper.findAll('.chip').map((chip) => chip.text())
    expect(chips).toEqual(['An:ACTIVE', 'Bình:INVITED', 'Chi:LEAVE'])
  })

  it('keys rows by the given column', () => {
    const wrapper = make({ rowKey: 'email', selectable: true, selected: ['an@example.com'] })
    expect(bodyRows(wrapper)[0]?.attributes('data-selected')).toBeDefined()
    expect(bodyRows(wrapper)[1]?.attributes('data-selected')).toBeUndefined()
  })
})

describe('BaseTable sorting', () => {
  it('gives only sortable columns a button and an aria-sort', () => {
    const wrapper = make()
    expect(headers(wrapper)[0]?.find('button').exists()).toBe(true)
    expect(headers(wrapper)[2]?.find('button').exists()).toBe(false)
    expect(headers(wrapper)[2]?.attributes('aria-sort')).toBeUndefined()
    expect(headers(wrapper)[0]?.attributes('aria-sort')).toBe('none')
  })

  it.each([
    ['name', 'ascending', 'descending'],
    ['-name', 'descending', 'ascending'],
  ])('marks the column sorted by %s as %s only', (sort, expected) => {
    const wrapper = make({ sort })
    expect(headers(wrapper)[0]?.attributes('aria-sort')).toBe(expected)
    expect(headers(wrapper)[1]?.attributes('aria-sort')).toBe('none')
  })

  it('marks every column of a multi-field sort', () => {
    const wrapper = make({ sort: '-name,email' })
    expect(headers(wrapper)[0]?.attributes('aria-sort')).toBe('descending')
    expect(headers(wrapper)[1]?.attributes('aria-sort')).toBe('ascending')
  })

  it('shows a different icon for ascending, descending and unsorted', () => {
    const html = ['', 'name', '-name'].map((sort) => headers(make({ sort }))[0]?.get('button svg').html())
    expect(new Set(html).size).toBe(3)
  })

  it('hides the icons from screen readers', () => {
    expect(headers(make())[0]?.get('button svg').attributes('aria-hidden')).toBe('true')
  })

  it('emits ascending on the first click', async () => {
    const wrapper = make({ sort: '' })
    await headers(wrapper)[1]?.get('button').trigger('click')
    expect(wrapper.emitted('update:sort')).toEqual([['email']])
  })

  it('emits descending, then the default, on the next clicks', async () => {
    const asc = make({ sort: 'name', defaultSort: '-created_at' })
    await headers(asc)[0]?.get('button').trigger('click')
    expect(asc.emitted('update:sort')).toEqual([['-name']])
    const desc = make({ sort: '-name', defaultSort: '-created_at' })
    await headers(desc)[0]?.get('button').trigger('click')
    expect(desc.emitted('update:sort')).toEqual([['-created_at']])
  })

  it('replaces the whole sort by the clicked column', async () => {
    const wrapper = make({ sort: '-name,email', defaultSort: '' })
    await headers(wrapper)[1]?.get('button').trigger('click')
    expect(wrapper.emitted('update:sort')).toEqual([['-email']])
  })
})

describe('BaseTable selection', () => {
  it('has no checkbox unless selectable', () => {
    expect(make().find('input[type="checkbox"]').exists()).toBe(false)
  })

  it('adds a checkbox column, with a name for every box', () => {
    const wrapper = make({ selectable: true })
    expect(headers(wrapper)).toHaveLength(5)
    expect(wrapper.get('thead input').attributes('aria-label')).toBe('Chọn tất cả dòng trên trang')
    expect(wrapper.findAll('tbody input').map((box) => box.attributes('aria-label'))).toEqual(['Chọn dòng 1', 'Chọn dòng 2', 'Chọn dòng 3'])
  })

  it('names a row checkbox with rowLabel when given', () => {
    const wrapper = make({ selectable: true, rowLabel: (row: Person) => row.name })
    expect(wrapper.findAll('tbody input').map((box) => box.attributes('aria-label'))).toEqual(['Chọn dòng An', 'Chọn dòng Bình', 'Chọn dòng Chi'])
  })

  it('checks the boxes of the selected keys and marks their rows', () => {
    const wrapper = make({ selectable: true, selected: ['2'] })
    const boxes = wrapper.findAll<HTMLInputElement>('tbody input')
    expect(boxes.map((box) => box.element.checked)).toEqual([false, true, false])
    expect(bodyRows(wrapper).map((row) => row.attributes('data-selected') !== undefined)).toEqual([false, true, false])
  })

  it('emits the key list with the row added, then removed', async () => {
    const wrapper = make({ selectable: true, selected: ['1'] })
    await wrapper.findAll('tbody input')[1]?.setValue(true)
    expect(wrapper.emitted('update:selected')?.[0]).toEqual([['1', '2']])
    await wrapper.findAll('tbody input')[0]?.setValue(false)
    expect(wrapper.emitted('update:selected')?.[1]).toEqual([[]])
  })

  it('selects every row of the page from the header box', async () => {
    const wrapper = make({ selectable: true, selected: ['2'] })
    await wrapper.get('thead input').trigger('change')
    expect(wrapper.emitted('update:selected')?.[0]).toEqual([['1', '2', '3']])
  })

  it('clears the page from the header box when all are selected, keeping other pages', async () => {
    const wrapper = make({ selectable: true, selected: ['1', '2', '3', '99'] })
    expect(wrapper.get<HTMLInputElement>('thead input').element.checked).toBe(true)
    await wrapper.get('thead input').trigger('change')
    expect(wrapper.emitted('update:selected')?.[0]).toEqual([['99']])
  })

  it('shows the header box as indeterminate when only some are selected', () => {
    const some = make({ selectable: true, selected: ['1'] })
    expect(some.get<HTMLInputElement>('thead input').element.indeterminate).toBe(true)
    expect(some.get<HTMLInputElement>('thead input').element.checked).toBe(false)
    const none = make({ selectable: true })
    expect(none.get<HTMLInputElement>('thead input').element.indeterminate).toBe(false)
    const all = make({ selectable: true, selected: ['1', '2', '3'] })
    expect(all.get<HTMLInputElement>('thead input').element.indeterminate).toBe(false)
  })

  it('does not count a selection that sits on another page as a partial one', () => {
    const wrapper = make({ selectable: true, selected: ['99'] })
    expect(wrapper.get<HTMLInputElement>('thead input').element.indeterminate).toBe(false)
  })

  it('disables the header box when there are no rows', () => {
    const wrapper = make({ selectable: true, rows: [] })
    expect(wrapper.get('thead input').attributes('disabled')).toBeDefined()
  })
})

describe('BaseTable states', () => {
  it('shows skeleton rows while the first load runs, and says so', () => {
    const wrapper = make({ rows: [], loading: true })
    expect(wrapper.findAll('tr[data-skeleton]')).toHaveLength(5)
    expect(wrapper.findAll('tr[data-skeleton]')[0]?.findAll('td')).toHaveLength(4)
    expect(wrapper.get('table').attributes('aria-busy')).toBe('true')
    expect(wrapper.get('[role="status"]').text()).toBe('Đang tải dữ liệu')
  })

  it('takes a keyboard stop on its scrolling area when nothing inside can be focused (empty, loading), and not otherwise', () => {
    const scroller = (wrapper: ReturnType<typeof make>) => wrapper.get('.overflow-x-auto')
    for (const wrapper of [make({ rows: [] }), make({ rows: [], loading: true })]) {
      expect(scroller(wrapper).attributes('tabindex')).toBe('0')
      expect(scroller(wrapper).attributes('role')).toBe('region')
      expect(scroller(wrapper).attributes('aria-label')).toBe('Danh sách nhân viên')
    }
    for (const wrapper of [make(), make({ rows: [], error: 'Lỗi' })]) expect(scroller(wrapper).attributes('tabindex')).toBeUndefined()
  })

  it('counts the checkbox column in the skeleton', () => {
    expect(make({ rows: [], loading: true, selectable: true }).findAll('tr[data-skeleton]')[0]?.findAll('td')).toHaveLength(5)
  })

  it('keeps the headers visible while loading', () => {
    expect(headers(make({ rows: [], loading: true }))).toHaveLength(4)
  })

  it('dims the rows it already has during a reload instead of replacing them', () => {
    const wrapper = make({ loading: true })
    expect(wrapper.findAll('tr[data-skeleton]')).toHaveLength(0)
    expect(bodyRows(wrapper)).toHaveLength(3)
    expect(wrapper.find('[aria-busy="true"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Đang tải dữ liệu')
    expect(wrapper.get('.overflow-x-auto').element.parentElement?.hasAttribute('inert')).toBe(true)
  })

  it('shows the empty state, with a default or a given text', () => {
    expect(make({ rows: [] }).text()).toContain('Chưa có dữ liệu')
    const custom = make({ rows: [], emptyTitle: 'Không có nhân viên', emptyDescription: 'Thử bỏ bộ lọc' })
    expect(custom.text()).toContain('Không có nhân viên')
    expect(custom.text()).toContain('Thử bỏ bộ lọc')
  })

  it('spans the empty state over every column', () => {
    expect(make({ rows: [], selectable: true }).get('tbody td').attributes('colspan')).toBe('5')
  })

  it('renders the empty-action slot', () => {
    const wrapper = make({ rows: [] }, { 'empty-action': '<button class="add">Thêm</button>' })
    expect(wrapper.get('.add').text()).toBe('Thêm')
  })

  it('shows the error with its message and a retry button', async () => {
    const wrapper = make({ error: 'Máy chủ không phản hồi' })
    expect(wrapper.text()).toContain('Không tải được dữ liệu')
    expect(wrapper.text()).toContain('Máy chủ không phản hồi')
    await wrapper.get('tbody button').trigger('click')
    expect(wrapper.emitted('retry')).toHaveLength(1)
  })

  it('shows the error instead of stale rows', () => {
    const wrapper = make({ error: 'Lỗi' })
    expect(bodyRows(wrapper)).toHaveLength(1)
    expect(wrapper.text()).not.toContain('binh@example.com')
  })

  it('prefers loading over a previous error, so a retry shows progress', () => {
    const wrapper = make({ rows: [], error: 'Lỗi', loading: true })
    expect(wrapper.findAll('tr[data-skeleton]')).toHaveLength(5)
    expect(wrapper.text()).not.toContain('Không tải được dữ liệu')
  })

  it('keeps the rows, dimmed, while a retry runs after an error', () => {
    const wrapper = make({ error: 'Lỗi', loading: true })
    expect(bodyRows(wrapper)).toHaveLength(3)
    expect(wrapper.text()).not.toContain('Không tải được dữ liệu')
  })

  it('spans the error state over every column', () => {
    expect(make({ error: 'Lỗi', selectable: true }).get('tbody td').attributes('colspan')).toBe('5')
  })

  it('shows neither empty nor error state when there are rows', () => {
    const wrapper = make()
    expect(wrapper.text()).not.toContain('Chưa có dữ liệu')
    expect(wrapper.text()).not.toContain('Không tải được dữ liệu')
  })
})

describe('BaseTable on a narrow screen', () => {
  it('scrolls sideways inside its own frame', () => {
    const wrapper = make()
    expect(wrapper.get('.overflow-x-auto').find('table').exists()).toBe(true)
    expect(wrapper.classes()).toContain('overflow-hidden')
  })

  it('pins the sticky column with its own background and a divider', () => {
    const wrapper = make()
    const header = headers(wrapper)[0]
    const cell = bodyRows(wrapper)[0]?.get('th')
    for (const element of [header, cell]) {
      expect(element?.classes()).toEqual(expect.arrayContaining(['sticky', 'left-0', 'border-r']))
    }
    expect(header?.classes()).toContain('bg-surface-muted')
    expect(cell?.classes()).toContain('bg-surface-raised')
    expect(cell?.classes()).toContain('group-hover:bg-surface-muted')
  })

  it('limits the width of a pinned column on a phone', () => {
    expect(headers(make())[0]?.classes()).toContain('max-w-40')
  })

  it('does not pin anything when no column is sticky', () => {
    const wrapper = make({ columns: columns.map((column) => ({ ...column, sticky: false })), selectable: true })
    expect(wrapper.findAll('.sticky')).toHaveLength(0)
  })

  it('pins the checkbox column too, and moves the sticky column beside it', () => {
    const wrapper = make({ selectable: true })
    expect(headers(wrapper)[0]?.classes()).toEqual(expect.arrayContaining(['sticky', 'left-0']))
    expect(headers(wrapper)[1]?.classes()).toContain('left-10')
    expect(bodyRows(wrapper)[0]?.get('td').classes()).toContain('sticky')
  })
})
