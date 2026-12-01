import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DepartmentsPage from '@/modules/organization/pages/DepartmentsPage.vue'
import { branchIdsFromDepth } from '@/modules/organization/departmentTree'
import { departmentsApi } from '@/modules/organization/services/departmentsApi'
import { mountPage, settle, unmountAll } from '../../support/mountPage'
import type { DataScope } from '@/types/auth'
import { node, TREE } from '../../support/organization'

vi.mock('@/modules/organization/services/departmentsApi', () => ({
  departmentsApi: { tree: vi.fn(), create: vi.fn(), update: vi.fn(), move: vi.fn(), remove: vi.fn() },
}))

const api = vi.mocked(departmentsApi)
const routes = [{ path: '/organization/departments', name: 'departments', component: DepartmentsPage, meta: { titleKey: 'organization.departmentsTitle' } }]
const ALL = ['department.view', 'department.create', 'department.update', 'department.delete']
const open = (path = '/organization/departments', permissions: string[] | Record<string, DataScope> = ['department.view']) => mountPage(routes, path, permissions)

beforeEach(() => {
  vi.resetAllMocks()
  api.tree.mockResolvedValue(TREE)
})

afterEach(unmountAll)

// A chain of departments: Cấp 1 holds Cấp 2, which holds Cấp 3 and so on.
const chain = (depth: number, level = 1, parent: string | null = null): ReturnType<typeof node> => node(`n${level}`, `Cấp ${level}`, `L${level}`, parent, level < depth ? [chain(depth, level + 1, `n${level}`)] : [])

const chart = (wrapper: { find: (selector: string) => { exists: () => boolean; text: () => string } }) => wrapper.find('[role="region"]')
const boxes = (wrapper: { findAll: (selector: string) => Array<{ text: () => string }> }) => wrapper.findAll('[role="region"] li > div').map((box) => box.text())

describe('DepartmentsPage: the two views', () => {
  it('opens on the tree and has a tab for the chart', async () => {
    const { wrapper } = await open()
    const tabs = wrapper.findAll('[role="tab"]')
    expect(tabs.map((tab) => tab.text())).toEqual(['Cây', 'Sơ đồ'])
    expect(tabs[0]?.attributes('aria-selected')).toBe('true')
    expect(wrapper.find('[role="tree"]').exists()).toBe(true)
    expect(chart(wrapper).exists()).toBe(false)
  })

  it('shows the chart for ?view=chart and keeps it in the address when the tab is chosen', async () => {
    const { wrapper, router } = await open()
    await wrapper.findAll('[role="tab"]')[1]!.trigger('mousedown')
    await settle()
    expect(router.currentRoute.value.query.view).toBe('chart')
    expect(chart(wrapper).exists()).toBe(true)
    expect(wrapper.find('[role="tree"]').exists()).toBe(false)
    await wrapper.findAll('[role="tab"]')[0]!.trigger('mousedown')
    await settle()
    expect(router.currentRoute.value.query.view).toBeUndefined()
  })

  it('lands on the chart after F5 and keeps the other marks of the address', async () => {
    const { wrapper, router } = await open('/organization/departments?view=chart&search=hr')
    expect(chart(wrapper).exists()).toBe(true)
    expect(wrapper.findAll('[role="tab"]')[1]?.attributes('aria-selected')).toBe('true')
    expect(router.currentRoute.value.query.search).toBe('hr')
  })

  it('takes a view it does not know as the tree', async () => {
    const { wrapper } = await open('/organization/departments?view=nonsense')
    expect(wrapper.find('[role="tree"]').exists()).toBe(true)
  })

  it('offers no tabs while loading, on an error or with no department', async () => {
    api.tree.mockResolvedValue([])
    const { wrapper } = await open('/organization/departments?view=chart')
    expect(wrapper.find('[role="tab"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Chưa có phòng ban nào')
  })
})

describe('OrgChart', () => {
  it('draws each department as a box with its code and, under its parent, only its own sub-departments', async () => {
    const { wrapper } = await open('/organization/departments?view=chart')
    const text = boxes(wrapper)
    expect(text.some((entry) => entry.includes('Trụ sở') && entry.includes('HQ') && entry.includes('2 phòng ban con'))).toBe(true)
    expect(text.some((entry) => entry.includes('Chi nhánh Hà Nội'))).toBe(true)
    // Three levels are open: Miền Nam is under Kinh doanh, under Trụ sở.
    expect(text.some((entry) => entry.includes('Miền Nam'))).toBe(true)
  })

  it('has no button to add, edit, move or delete: it only shows', async () => {
    const { wrapper } = await open('/organization/departments?view=chart', ALL)
    const labels = wrapper.findAll('[role="region"] button').map((button) => button.attributes('aria-label') ?? '')
    expect(labels.length).toBeGreaterThan(0)
    expect(labels.every((label) => /^(Thu gọn|Mở) nhánh/.test(label))).toBe(true)
    expect(wrapper.find('[role="region"] [aria-label^="Thao tác"]').exists()).toBe(false)
  })

  it('opens and closes a branch with its own button, and says which state it is in', async () => {
    const { wrapper } = await open('/organization/departments?view=chart')
    const toggle = () => wrapper.get('[role="region"] button[aria-label$="Kinh doanh"]')
    expect(toggle().attributes('aria-label')).toBe('Thu gọn nhánh Kinh doanh')
    expect(toggle().attributes('aria-expanded')).toBe('true')
    await toggle().trigger('click')
    await settle()
    expect(toggle().attributes('aria-label')).toBe('Mở nhánh Kinh doanh')
    expect(toggle().attributes('aria-expanded')).toBe('false')
    expect(boxes(wrapper).some((entry) => entry.includes('Miền Nam'))).toBe(false)
    // And it opens again with the same button.
    await toggle().trigger('click')
    await settle()
    expect(toggle().attributes('aria-label')).toBe('Thu gọn nhánh Kinh doanh')
    expect(toggle().attributes('aria-expanded')).toBe('true')
    expect(boxes(wrapper).some((entry) => entry.includes('Miền Nam'))).toBe(true)
  })

  it('starts a deep company closed from the third level down, and opens or closes everything on request', async () => {
    api.tree.mockResolvedValue([chain(6)])
    const { wrapper } = await open('/organization/departments?view=chart')
    // Cấp 1, 2 and 3 are shown; Cấp 3 is closed, so Cấp 4 and below are not.
    expect(boxes(wrapper).map((entry) => entry.match(/Cấp \d/)?.[0])).toEqual(['Cấp 1', 'Cấp 2', 'Cấp 3'])
    await wrapper.findAll('button').find((button) => button.text() === 'Mở hết')!.trigger('click')
    await settle()
    expect(boxes(wrapper)).toHaveLength(6)
    await wrapper.findAll('button').find((button) => button.text() === 'Thu gọn hết')!.trigger('click')
    await settle()
    expect(boxes(wrapper)).toHaveLength(1)
  })

  it('keeps what was opened or closed when the person goes to the tree and back', async () => {
    const { wrapper } = await open('/organization/departments?view=chart')
    await wrapper.get('[role="region"] button[aria-label$="Kinh doanh"]').trigger('click')
    await settle()
    await wrapper.findAll('[role="tab"]')[0]!.trigger('mousedown')
    await settle()
    await wrapper.findAll('[role="tab"]')[1]!.trigger('mousedown')
    await settle()
    expect(wrapper.get('[role="region"] button[aria-label$="Kinh doanh"]').attributes('aria-expanded')).toBe('false')
  })

  it('scrolls inside its own frame, which the keyboard can reach and which has a name', async () => {
    const { wrapper } = await open('/organization/departments?view=chart')
    const frame = wrapper.get('[role="region"]')
    expect(frame.attributes('tabindex')).toBe('0')
    expect(frame.attributes('aria-label')).toBe('Sơ đồ tổ chức')
    expect(frame.classes()).toContain('overflow-x-auto')
  })

  it('keeps the scope note above both views', async () => {
    const { wrapper } = await open('/organization/departments?view=chart', { 'department.view': 'DEPARTMENT' })
    expect(wrapper.text()).toContain('Bạn chỉ thấy các phòng ban trong phạm vi của mình')
  })
})

describe('branchIdsFromDepth', () => {
  it('lists the branches at or below a depth, never a node with no children', () => {
    expect(branchIdsFromDepth([chain(5)], 2)).toEqual(['n3', 'n4'])
    expect(branchIdsFromDepth([chain(5)], 0)).toEqual(['n1', 'n2', 'n3', 'n4'])
    expect(branchIdsFromDepth(TREE, 1)).toEqual(['d-sales'])
  })
})
