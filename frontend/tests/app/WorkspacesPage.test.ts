import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import ForbiddenPage from '@/app/pages/ForbiddenPage.vue'
import HomePage from '@/app/pages/HomePage.vue'
import WorkspacesPage from '@/app/pages/WorkspacesPage.vue'
import { useAuth } from '@/composables/useAuth'
import { useTenant } from '@/composables/useTenant'
import { i18n } from '@/i18n'
import { authApi } from '@/services/api/auth'
import { ApiError } from '@/services/http'
import { workspace } from '../support/auth'

vi.mock('@/services/api/auth', () => ({ authApi: { me: vi.fn(), login: vi.fn(), logout: vi.fn(), workspaces: vi.fn(), myPermissions: vi.fn() } }))

const api = vi.mocked(authApi)
const mounted: VueWrapper[] = []

async function open(component: object, path: string) {
  const blank = { render: () => null }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'home', component: blank },
      { path: '/login', name: 'login', component: blank },
      { path: '/employees', component: blank },
      { path: '/workspaces', name: 'workspaces', component },
      { path: '/403', name: 'forbidden', component },
    ],
  })
  await router.push(path)
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = mount(component, { global: { plugins: [i18n, router, pinia] }, attachTo: document.body })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, router, tenant: useTenant(), auth: useAuth() }
}

beforeEach(() => {
  vi.resetAllMocks()
  api.myPermissions.mockResolvedValue({ permissions: {}, is_owner: false })
})

afterEach(() => {
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
})

describe('WorkspacesPage', () => {
  it('shows a skeleton while the list is on its way', async () => {
    api.workspaces.mockReturnValue(new Promise(() => {}))
    const { wrapper } = await open(WorkspacesPage, '/workspaces')
    expect(wrapper.find('[aria-busy="true"]').exists()).toBe(true)
  })

  it('lists every workspace, and lets the person enter only the ones that can be entered', async () => {
    api.workspaces.mockResolvedValue([
      workspace('a', { name: 'Alpha', is_owner: true }),
      workspace('b', { name: 'Beta' }),
      workspace('c', { name: 'Gamma', status: 'SUSPENDED' }),
      workspace('d', { name: 'Delta', membership_status: 'INVITED' }),
    ])
    const { wrapper } = await open(WorkspacesPage, '/workspaces')
    const items = wrapper.findAll('li')
    expect(items).toHaveLength(4)
    expect(items.map((item) => item.find('button').exists())).toEqual([true, true, false, false])
    expect(items[0]!.text()).toContain('Chủ sở hữu')
    expect(items[2]!.text()).toContain('Không gian: Tạm khoá')
    expect(items[3]!.text()).toContain('Thành viên: Đã mời')
    expect(items[2]!.attributes('aria-disabled') ?? items[2]!.find('[aria-disabled]').attributes('aria-disabled')).toBe('true')
  })

  it('chooses a workspace and goes where the person was heading', async () => {
    api.workspaces.mockResolvedValue([workspace('a', { name: 'Alpha' }), workspace('b', { name: 'Beta' })])
    const { wrapper, router, tenant } = await open(WorkspacesPage, '/workspaces?redirect=/employees')
    await wrapper.findAll('li')[1]!.get('button').trigger('click')
    await flushPromises()
    expect(tenant.currentId).toBe('b')
    expect(router.currentRoute.value.path).toBe('/employees')
  })

  it('ignores an unsafe redirect', async () => {
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const { wrapper, router } = await open(WorkspacesPage, `/workspaces?redirect=${encodeURIComponent('https://evil.example')}`)
    await wrapper.findAll('li')[0]!.get('button').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/')
  })

  it('marks the workspace in use', async () => {
    sessionStorage.setItem('nexus.tenant', 'b')
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const { wrapper } = await open(WorkspacesPage, '/workspaces')
    const items = wrapper.findAll('li')
    expect(items[0]!.text()).not.toContain('Đang dùng')
    expect(items[1]!.text()).toContain('Đang dùng')
    expect(wrapper.vm.$route.path).toBe('/workspaces')
  })

  it('moves straight on when there is only one workspace to enter', async () => {
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b', { status: 'SUSPENDED' })])
    const { router, tenant } = await open(WorkspacesPage, '/workspaces?redirect=/employees')
    expect(tenant.currentId).toBe('a')
    expect(router.currentRoute.value.path).toBe('/employees')
  })

  it.each([
    ['removed', 'không còn là thành viên'],
    ['unavailable', 'không còn dùng được'],
  ])('explains why the person is here (%s)', async (reason, text) => {
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const { wrapper } = await open(WorkspacesPage, `/workspaces?reason=${reason}`)
    expect(wrapper.get('[role="status"]').text()).toContain(text)
  })

  it('says nothing about a reason it does not know', async () => {
    api.workspaces.mockResolvedValue([workspace('a'), workspace('b')])
    const { wrapper } = await open(WorkspacesPage, '/workspaces?reason=<b>x</b>')
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
  })

  it('tells a person with no workspace what to do, and still lets them sign out', async () => {
    api.workspaces.mockResolvedValue([])
    const { wrapper } = await open(WorkspacesPage, '/workspaces')
    expect(wrapper.text()).toContain('Bạn chưa thuộc không gian làm việc nào')
    expect(wrapper.find('li').exists()).toBe(false)
    expect(wrapper.findAll('button').some((button) => button.text().includes('Đăng xuất'))).toBe(true)
  })

  it('explains when every workspace is closed to the person, and lists them without buttons', async () => {
    api.workspaces.mockResolvedValue([workspace('a', { status: 'SUSPENDED' }), workspace('b', { membership_status: 'SUSPENDED' })])
    const { wrapper } = await open(WorkspacesPage, '/workspaces')
    expect(wrapper.text()).toContain('chưa có không gian nào bạn vào được')
    expect(wrapper.findAll('li button')).toHaveLength(0)
  })

  it('offers to try again when the list cannot be read', async () => {
    api.workspaces.mockRejectedValueOnce(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    api.workspaces.mockResolvedValueOnce([workspace('a'), workspace('b')])
    const { wrapper } = await open(WorkspacesPage, '/workspaces')
    expect(wrapper.text()).toContain('Không tải được danh sách')
    await wrapper.findAll('button').find((button) => button.text() === 'Thử lại')!.trigger('click')
    await flushPromises()
    expect(wrapper.findAll('li')).toHaveLength(2)
  })

  it('signs out and goes to the sign-in page', async () => {
    api.workspaces.mockResolvedValue([])
    api.logout.mockResolvedValue(undefined)
    const { wrapper, router } = await open(WorkspacesPage, '/workspaces')
    await wrapper.findAll('button').find((button) => button.text().includes('Đăng xuất'))!.trigger('click')
    await flushPromises()
    expect(api.logout).toHaveBeenCalled()
    expect(router.currentRoute.value.name).toBe('login')
  })

  it('signs out even when the server does not answer', async () => {
    api.workspaces.mockResolvedValue([])
    api.logout.mockRejectedValue(new ApiError({ status: 0, code: 'network_error', message: 'x' }))
    const { wrapper, router, auth } = await open(WorkspacesPage, '/workspaces')
    await wrapper.findAll('button').find((button) => button.text().includes('Đăng xuất'))!.trigger('click')
    await flushPromises()
    expect(auth.status).toBe('guest')
    expect(router.currentRoute.value.name).toBe('login')
  })
})

describe('ForbiddenPage', () => {
  it('offers the home page and another workspace', async () => {
    const { wrapper } = await open(ForbiddenPage, '/403')
    expect(wrapper.get('h1').text()).toBe('Bạn không có quyền xem trang này')
    expect(wrapper.findAll('a').map((link) => link.attributes('href'))).toEqual(['/', '/workspaces'])
  })

  it('says so when it is the workspace of a link that cannot be entered, not a page of this one', async () => {
    const { wrapper } = await open(ForbiddenPage, '/403?reason=workspace')
    expect(wrapper.get('h1').text()).toBe('Bạn không mở được liên kết này')
    expect(wrapper.text()).toContain('Liên kết thuộc một không gian làm việc mà tài khoản của bạn không vào được')
    expect(wrapper.text()).not.toContain('không gian làm việc hiện tại')
  })
})

describe('HomePage', () => {
  it('greets the workspace by name and says where the work will appear', async () => {
    api.workspaces.mockResolvedValue([workspace('a', { name: 'Công ty An' })])
    const { wrapper, tenant } = await open(HomePage, '/')
    await tenant.load()
    await flushPromises()
    expect(wrapper.text()).toContain('Chào mừng đến Công ty An')
    expect(wrapper.text()).toContain('trong menu')
  })
})
