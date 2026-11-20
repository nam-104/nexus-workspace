import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { LayoutDashboard, Users } from 'lucide-vue-next'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import AppLayout from '@/app/layouts/AppLayout.vue'
import PlatformLayout from '@/app/layouts/PlatformLayout.vue'
import { useAuth } from '@/composables/useAuth'
import { usePermission } from '@/composables/usePermission'
import { useTenant } from '@/composables/useTenant'
import { i18n } from '@/i18n'
import { authApi } from '@/services/api/auth'
import { ApiError } from '@/services/http'
import { permissions, user, workspace } from '../support/auth'
import { fakeViewport } from '../support/viewport'

// A menu with entries that ask for permissions, which the real one does not have yet.
vi.mock('@/app/navigation/menu', async () => {
  const entry = (key: string, labelKey: string, icon: unknown, to: string, permission?: string | string[]) => ({ key, labelKey, icon, to, permission })
  return {
    APP_MENU: [
      entry('dashboard', 'menu.dashboard', LayoutDashboard, '/'),
      entry('roles', 'layoutPreview.menuPeople', Users, '/roles', 'role.view'),
      entry('payroll', 'layoutPreview.menuPayroll', Users, '/payroll', ['payroll.view', 'payroll.manage']),
    ],
    PLATFORM_MENU: [entry('tenants', 'layoutPreview.menuReports', Users, '/admin', 'platform.tenants.view'), entry('about', 'layoutPreview.menuSettings', Users, '/admin/about')],
  }
})
vi.mock('@/services/api/auth', () => ({ authApi: { me: vi.fn(), login: vi.fn(), logout: vi.fn(), workspaces: vi.fn(), myPermissions: vi.fn() } }))

const api = vi.mocked(authApi)
const page = { render: () => h('div', { id: 'page' }, 'Trang') }
const mounted: VueWrapper[] = []

async function setup(component: typeof AppLayout | typeof PlatformLayout, held: Record<string, 'TENANT'> = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'home', component: page },
      { path: '/login', name: 'login', component: page },
      { path: '/roles', component: page },
    ],
  })
  await router.push('/roles')
  api.myPermissions.mockResolvedValue(permissions(held))
  const auth = useAuth(pinia)
  const tenant = useTenant(pinia)
  const permission = usePermission(pinia)
  auth.user = user({ full_name: 'Nguyễn An' })
  auth.status = 'authed'
  tenant.workspaces = [workspace('a'), workspace('b')]
  tenant.currentId = 'a'
  await permission.load()
  const wrapper = mount(component, { slots: { default: () => h('p', { id: 'content' }, 'Nội dung') }, global: { plugins: [i18n, router, pinia] }, attachTo: document.body })
  mounted.push(wrapper)
  return { wrapper, router, auth, tenant, permission }
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 20))
const labels = (wrapper: VueWrapper) => wrapper.get('nav').findAll('a').map((anchor) => anchor.text())
const menuItems = () => [...document.body.querySelectorAll<HTMLElement>('[role="menuitem"]')]
const open = async (button: ReturnType<VueWrapper['get']>) => {
  await button.trigger('keydown', { key: 'Enter' })
  await flush()
}
const button = (wrapper: VueWrapper, name: string) => wrapper.get('header').findAll('button').find((candidate) => candidate.text().includes(name))!

beforeEach(() => {
  localStorage.clear()
  vi.resetAllMocks()
  fakeViewport(1400)
})

afterEach(() => {
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
})

describe('AppLayout menu', () => {
  it('shows the entries that ask for nothing and hides the guarded ones the person does not hold', async () => {
    const { wrapper } = await setup(AppLayout)
    expect(labels(wrapper)).toEqual(['Tổng quan'])
  })

  it('shows an entry whose permission is held', async () => {
    const { wrapper } = await setup(AppLayout, { 'role.view': 'TENANT' })
    expect(labels(wrapper)).toEqual(['Tổng quan', 'Nhân sự'])
  })

  it('accepts one of a list', async () => {
    const { wrapper } = await setup(AppLayout, { 'payroll.manage': 'TENANT' })
    expect(labels(wrapper)).toEqual(['Tổng quan', 'Tiền lương'])
  })

  it('shows all of them to a person who holds everything', async () => {
    const { wrapper } = await setup(AppLayout, { 'role.view': 'TENANT', 'payroll.view': 'TENANT' })
    expect(labels(wrapper)).toEqual(['Tổng quan', 'Nhân sự', 'Tiền lương'])
  })

  it('follows the permissions when they change, with no reload', async () => {
    const { wrapper, permission } = await setup(AppLayout)
    expect(labels(wrapper)).toEqual(['Tổng quan'])
    api.myPermissions.mockResolvedValue(permissions({ 'role.view': 'TENANT' }))
    await permission.load({ force: true })
    await flushPromises()
    expect(labels(wrapper)).toEqual(['Tổng quan', 'Nhân sự'])
  })

  it('hides the guarded entries again when the permissions are dropped', async () => {
    const { wrapper, permission } = await setup(AppLayout, { 'role.view': 'TENANT' })
    permission.reset()
    await flushPromises()
    expect(labels(wrapper)).toEqual(['Tổng quan'])
  })

  it('puts the page inside main', async () => {
    const { wrapper } = await setup(AppLayout)
    expect(wrapper.get('main #content').text()).toBe('Nội dung')
  })

  it('shows the person and the workspaces of the stores', async () => {
    const { wrapper } = await setup(AppLayout)
    expect(wrapper.get('header').text()).toContain('Nguyễn An')
    expect(wrapper.get('header').text()).toContain('Workspace a')
  })

  it('offers only the workspaces the person may work in', async () => {
    const { wrapper, tenant } = await setup(AppLayout)
    tenant.workspaces = [workspace('a'), workspace('b'), workspace('c', { status: 'SUSPENDED' }), workspace('d', { membership_status: 'SUSPENDED' })]
    await flushPromises()
    await open(button(wrapper, 'Workspace a'))
    expect(menuItems().map((item) => item.textContent?.trim())).toEqual(['Workspace a', 'Workspace b'])
  })
})

describe('AppLayout workspace change', () => {
  it('chooses the workspace and goes to the home page', async () => {
    const { wrapper, tenant, router } = await setup(AppLayout)
    await open(button(wrapper, 'Workspace a'))
    menuItems()[1]?.click()
    await flush()
    expect(tenant.currentId).toBe('b')
    expect(router.currentRoute.value.name).toBe('home')
  })

  it('reads the permissions of the new workspace and shows its menu', async () => {
    const { wrapper } = await setup(AppLayout)
    api.myPermissions.mockResolvedValue(permissions({ 'role.view': 'TENANT' }))
    await open(button(wrapper, 'Workspace a'))
    menuItems()[1]?.click()
    await flush()
    expect(labels(wrapper)).toEqual(['Tổng quan', 'Nhân sự'])
  })

  it('stays where it is when the workspace is one that may not be chosen', async () => {
    const { wrapper, tenant, router } = await setup(AppLayout)
    tenant.workspaces = [workspace('a'), workspace('b'), workspace('c', { status: 'SUSPENDED' })]
    await flushPromises()
    await open(button(wrapper, 'Workspace a'))
    expect(menuItems().map((item) => item.textContent?.trim())).not.toContain('Workspace c')
    expect(tenant.currentId).toBe('a')
    expect(router.currentRoute.value.path).toBe('/roles')
  })
})

describe('AppLayout sign-out', () => {
  async function signOut(wrapper: VueWrapper) {
    await open(button(wrapper, 'Nguyễn An'))
    menuItems()[0]?.click()
    await flush()
  }

  it('signs out and goes to the sign-in page', async () => {
    api.logout.mockResolvedValue()
    const { wrapper, auth, router } = await setup(AppLayout)
    await signOut(wrapper)
    expect(api.logout).toHaveBeenCalledOnce()
    expect(auth.status).toBe('guest')
    expect(auth.user).toBeNull()
    expect(router.currentRoute.value.name).toBe('login')
  })

  it('forgets the workspace, so the next person is not put into it', async () => {
    api.logout.mockResolvedValue()
    const { wrapper, tenant } = await setup(AppLayout)
    await signOut(wrapper)
    expect(tenant.currentId).toBeNull()
    expect(sessionStorage.getItem('nexus.tenant')).toBeNull()
  })

  it('goes to the sign-in page even when the server could not be told', async () => {
    api.logout.mockRejectedValue(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const { wrapper, auth, router } = await setup(AppLayout)
    await signOut(wrapper)
    expect(auth.status).toBe('guest')
    expect(router.currentRoute.value.name).toBe('login')
  })
})

describe('PlatformLayout', () => {
  it('is marked as the platform and has no workspace to choose', async () => {
    const { wrapper } = await setup(PlatformLayout)
    const bar = wrapper.get('header').text()
    expect(bar).toContain('Quản trị hệ thống')
    expect(bar).not.toContain('Workspace a')
  })

  it('shows its own menu, filtered by permission like the other one', async () => {
    const { wrapper } = await setup(PlatformLayout)
    expect(labels(wrapper)).toEqual(['Cài đặt'])
    const allowed = await setup(PlatformLayout, { 'platform.tenants.view': 'TENANT' })
    expect(labels(allowed.wrapper)).toEqual(['Báo cáo', 'Cài đặt'])
  })

  it('does not show the workspace menu', async () => {
    const { wrapper } = await setup(PlatformLayout, { 'role.view': 'TENANT' })
    expect(wrapper.get('nav').text()).not.toContain('Nhân sự')
  })

  it('signs out to the sign-in page', async () => {
    api.logout.mockResolvedValue()
    const { wrapper, router, auth } = await setup(PlatformLayout)
    await open(button(wrapper, 'Nguyễn An'))
    menuItems()[0]?.click()
    await flush()
    expect(auth.status).toBe('guest')
    expect(router.currentRoute.value.name).toBe('login')
  })
})
