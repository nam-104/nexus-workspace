import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { LayoutDashboard, Users, Wallet } from 'lucide-vue-next'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h, type Component } from 'vue'
import { createMemoryHistory, createRouter, type RouteRecordRaw } from 'vue-router'
import AppBreadcrumb from '@/app/layouts/AppBreadcrumb.vue'
import AppShell from '@/app/layouts/AppShell.vue'
import AppSidebar from '@/app/layouts/AppSidebar.vue'
import AuthLayout from '@/app/layouts/AuthLayout.vue'
import PageHeader from '@/app/layouts/PageHeader.vue'
import ThemeToggle from '@/app/layouts/ThemeToggle.vue'
import UserMenu from '@/app/layouts/UserMenu.vue'
import WorkspaceSwitcher from '@/app/layouts/WorkspaceSwitcher.vue'
import type { MenuItem } from '@/app/navigation/menu'
import { useTheme } from '@/composables/useTheme'
import { i18n } from '@/i18n'
import { user, workspace } from '../support/auth'
import { fakeViewport } from '../support/viewport'

const page = { render: () => h('div', { id: 'page' }, 'Trang') }
const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: page },
  { path: '/employees', name: 'employees', component: page },
  { path: '/employees/:id', component: page },
  { path: '/departments', name: 'departments', component: page },
  { path: '/payroll', name: 'payroll', component: page },
  { path: '/login', name: 'login', component: page },
  { path: '/titled', component: page, meta: { titleKey: 'menu.dashboard' } },
  { path: '/trail', component: page, meta: { titleKey: 'layoutPreview.current', breadcrumb: [{ labelKey: 'layoutPreview.parent', to: '/employees' }, { labelKey: 'menu.dashboard' }] } },
]

const menu: MenuItem[] = [
  { key: 'dashboard', labelKey: 'menu.dashboard', icon: LayoutDashboard, to: '/' },
  {
    key: 'people',
    labelKey: 'layoutPreview.menuPeople',
    icon: Users,
    children: [
      { key: 'employees', labelKey: 'layoutPreview.menuEmployees', icon: Users, to: '/employees' },
      { key: 'departments', labelKey: 'layoutPreview.menuDepartments', icon: Users, to: '/departments' },
    ],
  },
  { key: 'payroll', labelKey: 'layoutPreview.menuPayroll', icon: Wallet, to: '/payroll' },
]

const mounted: VueWrapper[] = []
const flush = () => new Promise((resolve) => setTimeout(resolve, 20))
const body = () => document.body

async function mountAt(component: Component, path: string, options: { props?: Record<string, unknown>; slots?: Record<string, () => unknown> } = {}) {
  const router = createRouter({ history: createMemoryHistory(), routes })
  await router.push(path)
  await router.isReady()
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper: VueWrapper = mount(component as never, { props: options.props as never, slots: options.slots as never, global: { plugins: [i18n, router, pinia] }, attachTo: document.body })
  mounted.push(wrapper)
  return { wrapper, router }
}

beforeEach(() => {
  localStorage.clear()
  fakeViewport(1400)
})

afterEach(() => {
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
  document.body.removeAttribute('style')
  vi.unstubAllGlobals()
})

const text = (wrapper: { text: () => string }) => wrapper.text().replace(/\s+/g, ' ')
const link = (wrapper: VueWrapper, name: string) => wrapper.findAll('a').find((anchor) => anchor.text() === name || anchor.attributes('aria-label') === name)
const openMenu = async (trigger: { trigger: (event: string, options?: object) => Promise<void> }) => {
  await trigger.trigger('keydown', { key: 'Enter' })
  await flush()
}
const menuItems = () => [...body().querySelectorAll<HTMLElement>('[role="menuitem"]')]

describe('AppSidebar, open', () => {
  const props = { items: menu, collapsed: false, label: 'Menu chính' }

  it('is a navigation landmark with the label it is given', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/', { props })
    expect(wrapper.get('nav').attributes('aria-label')).toBe('Menu chính')
  })

  it('shows the label of every entry and links to its page', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/', { props })
    expect(link(wrapper, 'Tổng quan')?.attributes('href')).toBe('/')
    expect(link(wrapper, 'Tiền lương')?.attributes('href')).toBe('/payroll')
    expect(text(wrapper)).toContain('Nhân sự')
  })

  it('marks the current page, and only it', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/payroll', { props })
    const current = wrapper.findAll('[aria-current="page"]')
    expect(current).toHaveLength(1)
    expect(current[0]?.text()).toBe('Tiền lương')
  })

  it('does not mark the home page on another page', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/payroll', { props })
    expect(link(wrapper, 'Tổng quan')?.attributes('aria-current')).toBeUndefined()
  })

  it('marks an entry while a page below it is open', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/employees/12', { props })
    expect(link(wrapper, 'Nhân viên')?.attributes('aria-current')).toBe('page')
  })

  it('follows the person to another page', async () => {
    const { wrapper, router } = await mountAt(AppSidebar, '/', { props })
    await router.push('/payroll')
    await flushPromises()
    expect(link(wrapper, 'Tiền lương')?.attributes('aria-current')).toBe('page')
    expect(link(wrapper, 'Tổng quan')?.attributes('aria-current')).toBeUndefined()
  })

  it('has no aria-label on a link whose label is visible', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/', { props })
    expect(link(wrapper, 'Tiền lương')?.attributes('aria-label')).toBeUndefined()
  })

  it('goes to the page on click', async () => {
    const { wrapper, router } = await mountAt(AppSidebar, '/', { props })
    await link(wrapper, 'Tiền lương')?.trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.path).toBe('/payroll')
  })

  describe('groups', () => {
    const toggle = (wrapper: VueWrapper) => wrapper.get('button[aria-controls="menu-people"]')

    it('start closed on a page outside them, with the children out of sight', async () => {
      const { wrapper } = await mountAt(AppSidebar, '/', { props })
      expect(toggle(wrapper).attributes('aria-expanded')).toBe('false')
      expect(wrapper.get('#menu-people').isVisible()).toBe(false)
    })

    it('start open on a page of theirs', async () => {
      const { wrapper } = await mountAt(AppSidebar, '/departments', { props })
      expect(toggle(wrapper).attributes('aria-expanded')).toBe('true')
      expect(wrapper.get('#menu-people').isVisible()).toBe(true)
    })

    it('open and close with the button', async () => {
      const { wrapper } = await mountAt(AppSidebar, '/', { props })
      await toggle(wrapper).trigger('click')
      expect(toggle(wrapper).attributes('aria-expanded')).toBe('true')
      expect(wrapper.get('#menu-people').isVisible()).toBe(true)
      await toggle(wrapper).trigger('click')
      expect(toggle(wrapper).attributes('aria-expanded')).toBe('false')
    })

    it('can be closed even while holding the current page', async () => {
      const { wrapper } = await mountAt(AppSidebar, '/departments', { props })
      await toggle(wrapper).trigger('click')
      expect(toggle(wrapper).attributes('aria-expanded')).toBe('false')
      expect(wrapper.get('#menu-people').isVisible()).toBe(false)
    })

    it('go back to the rule of the current page after a navigation', async () => {
      const { wrapper, router } = await mountAt(AppSidebar, '/', { props })
      await toggle(wrapper).trigger('click')
      await router.push('/payroll')
      await flushPromises()
      expect(toggle(wrapper).attributes('aria-expanded')).toBe('false')
      await router.push('/employees')
      await flushPromises()
      expect(toggle(wrapper).attributes('aria-expanded')).toBe('true')
    })

    it('point aria-controls at the list of their children', async () => {
      const { wrapper } = await mountAt(AppSidebar, '/', { props })
      expect(wrapper.find(`#${toggle(wrapper).attributes('aria-controls')}`).exists()).toBe(true)
    })

    it('show their children as links', async () => {
      const { wrapper } = await mountAt(AppSidebar, '/employees', { props })
      expect(link(wrapper, 'Nhân viên')?.attributes('href')).toBe('/employees')
      expect(link(wrapper, 'Phòng ban')?.attributes('href')).toBe('/departments')
    })
  })
})

describe('AppSidebar, collapsed', () => {
  const props = { items: menu, collapsed: true, label: 'Menu chính' }

  it('shows no visible text', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/', { props })
    expect(text(wrapper)).toBe('')
  })

  it('keeps the label as the accessible name of every link and group', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/', { props })
    expect(link(wrapper, 'Tổng quan')?.attributes('aria-label')).toBe('Tổng quan')
    expect(link(wrapper, 'Tiền lương')?.attributes('aria-label')).toBe('Tiền lương')
    expect(wrapper.get('button').attributes('aria-label')).toBe('Nhân sự')
  })

  it('has an accessible name on every link and button', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/', { props })
    for (const element of wrapper.findAll('a, button')) expect(element.attributes('aria-label')).toBeTruthy()
  })

  it('still marks the current page', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/payroll', { props })
    expect(link(wrapper, 'Tiền lương')?.attributes('aria-current')).toBe('page')
  })

  it('shows the label as a tooltip when a link takes the focus', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/', { props })
    await link(wrapper, 'Tiền lương')?.trigger('focus')
    await flush()
    expect(body().querySelector('[role="tooltip"]')?.textContent).toBe('Tiền lương')
  })

  it('opens the children of a group in a menu and goes to the one chosen', async () => {
    const { wrapper, router } = await mountAt(AppSidebar, '/', { props })
    await openMenu(wrapper.get('button'))
    expect(menuItems().map((item) => item.textContent?.trim())).toEqual(['Nhân viên', 'Phòng ban'])
    menuItems()[1]?.click()
    await flush()
    expect(router.currentRoute.value.path).toBe('/departments')
  })

  it('marks a group whose child is the current page', async () => {
    const { wrapper } = await mountAt(AppSidebar, '/departments', { props })
    expect(wrapper.get('button').classes()).toContain('text-info-ink')
    const other = await mountAt(AppSidebar, '/payroll', { props })
    expect(other.wrapper.get('button').classes()).not.toContain('text-info-ink')
  })
})

describe('AppShell', () => {
  const shellProps = { variant: 'workspace', menu, user: user({ full_name: 'Nguyễn An' }), workspaces: [workspace('a'), workspace('b')], currentWorkspaceId: 'a' }
  const slots = { default: () => h('p', { id: 'content' }, 'Nội dung trang') }
  const sidebarButton = (wrapper: VueWrapper) => wrapper.get('header button[aria-expanded]')

  describe('landmarks', () => {
    it('has one banner, one navigation and one main', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      expect(wrapper.findAll('header')).toHaveLength(1)
      expect(wrapper.findAll('nav')).toHaveLength(1)
      expect(wrapper.findAll('main')).toHaveLength(1)
      expect(wrapper.get('main').attributes('id')).toBe('main-content')
    })

    it('puts the page inside main', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      expect(wrapper.get('main #content').text()).toBe('Nội dung trang')
    })

    it('starts with a link that skips to the content, before anything else', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      const first = wrapper.get('a')
      expect(first.text()).toBe('Chuyển đến nội dung chính')
      expect(first.attributes('href')).toBe('#main-content')
      expect(wrapper.element.querySelector('a, button')).toBe(first.element)
    })

    it('does not let the browser follow the link, which would leave the focus behind', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      const click = new MouseEvent('click', { bubbles: true, cancelable: true })
      wrapper.get('a').element.dispatchEvent(click)
      expect(click.defaultPrevented).toBe(true)
    })

    it('moves the focus to main, without leaving the page, when the skip link is used', async () => {
      const { wrapper, router } = await mountAt(AppShell, '/employees', { props: shellProps, slots })
      await wrapper.get('a').trigger('click')
      expect(document.activeElement).toBe(wrapper.get('main').element)
      expect(router.currentRoute.value.path).toBe('/employees')
      expect(wrapper.get('main').attributes('tabindex')).toBe('-1')
    })
  })

  describe('on a desktop', () => {
    it('shows the sidebar next to the page, not a drawer', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      expect(wrapper.find('aside#app-sidebar').exists()).toBe(true)
      expect(body().querySelector('[role="dialog"]')).toBeNull()
    })

    it('gives the open sidebar 256px and the collapsed one 72px', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      const side = wrapper.get('aside')
      expect(side.attributes('style')).toContain('width: var(--sidebar-width)')
      await sidebarButton(wrapper).trigger('click')
      expect(side.attributes('style')).toContain('width: var(--sidebar-width-collapsed)')
    })

    it('puts the topbar at 64px', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      expect(wrapper.get('header').attributes('style')).toContain('height: var(--topbar-height)')
    })

    it('has a button that collapses the sidebar and says so', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      const button = sidebarButton(wrapper)
      expect(button.attributes('aria-label')).toBe('Thu gọn thanh bên')
      expect(button.attributes('aria-expanded')).toBe('true')
      expect(button.attributes('aria-controls')).toBe('app-sidebar')
      await button.trigger('click')
      expect(button.attributes('aria-label')).toBe('Mở rộng thanh bên')
      expect(button.attributes('aria-expanded')).toBe('false')
      await button.trigger('click')
      expect(button.attributes('aria-expanded')).toBe('true')
    })

    it('shows icons only once collapsed', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      expect(text(wrapper.get('aside'))).toContain('Tiền lương')
      await sidebarButton(wrapper).trigger('click')
      expect(text(wrapper.get('aside'))).not.toContain('Tiền lương')
    })

    it('starts collapsed on a narrow desktop and open when the person chose so', async () => {
      fakeViewport(1100)
      const narrow = await mountAt(AppShell, '/', { props: shellProps, slots })
      expect(narrow.wrapper.get('aside').attributes('style')).toContain('--sidebar-width-collapsed')
      localStorage.setItem('nexus.sidebar', 'open')
      const chosen = await mountAt(AppShell, '/', { props: shellProps, slots })
      expect(chosen.wrapper.get('aside').attributes('style')).toContain('width: var(--sidebar-width)')
    })
  })

  describe('on a phone', () => {
    beforeEach(() => fakeViewport(375))

    it('has no sidebar next to the page and no drawer until it is asked for', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      expect(wrapper.find('aside').exists()).toBe(false)
      expect(wrapper.find('nav').exists()).toBe(false)
      expect(body().querySelector('[role="dialog"]')).toBeNull()
    })

    it('has a menu button that is not collapsed state', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      const button = sidebarButton(wrapper)
      expect(button.attributes('aria-label')).toBe('Mở menu')
      expect(button.attributes('aria-expanded')).toBe('false')
      expect(button.attributes('aria-controls')).toBeUndefined()
    })

    it('opens the menu in a drawer from the left', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      await sidebarButton(wrapper).trigger('click')
      await flush()
      const drawer = body().querySelector('[role="dialog"]')
      expect(drawer?.getAttribute('data-side')).toBe('left')
      expect(drawer?.querySelector('nav')?.getAttribute('aria-label')).toBe('Menu chính')
      expect(drawer?.textContent).toContain('Tiền lương')
      expect(sidebarButton(wrapper).attributes('aria-expanded')).toBe('true')
    })

    it('shows the drawer menu with its labels, never collapsed', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      await sidebarButton(wrapper).trigger('click')
      await flush()
      expect(body().querySelector('[role="dialog"] a[aria-label]')).toBeNull()
    })

    it('closes the drawer when a page is chosen in it', async () => {
      const { wrapper, router } = await mountAt(AppShell, '/', { props: shellProps, slots })
      await sidebarButton(wrapper).trigger('click')
      await flush()
      body().querySelector<HTMLAnchorElement>('[role="dialog"] a[href="/payroll"]')?.click()
      await flush()
      expect(router.currentRoute.value.path).toBe('/payroll')
      expect(body().querySelector('[role="dialog"]')).toBeNull()
      expect(sidebarButton(wrapper).attributes('aria-expanded')).toBe('false')
    })

    it('closes the drawer with the Escape key', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      await sidebarButton(wrapper).trigger('click')
      await flush()
      // reka-ui listens for Escape on the window, in jsdom only after a pointer press inside the layer.
      body().querySelector('[data-dismissable-layer]')?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', button: 0 }))
      await flush()
      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
      await flush()
      expect(body().querySelector('[role="dialog"]')).toBeNull()
      expect(sidebarButton(wrapper).attributes('aria-expanded')).toBe('false')
    })
  })

  it('swaps the drawer for the sidebar when the window grows', async () => {
    const viewport = fakeViewport(375)
    const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
    expect(wrapper.find('aside').exists()).toBe(false)
    viewport.setWidth(1400)
    await flushPromises()
    expect(wrapper.find('aside').exists()).toBe(true)
    viewport.setWidth(375)
    await flushPromises()
    expect(wrapper.find('aside').exists()).toBe(false)
  })

  describe('topbar', () => {
    it('shows the name of the product, the workspace switcher, the theme and the person on a workspace page', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      const bar = text(wrapper.get('header'))
      expect(bar).toContain('Nexus Workspace')
      expect(bar).toContain('Workspace a')
      expect(bar).toContain('Nguyễn An')
      expect(wrapper.get('header').find('[aria-label^="Giao diện"]').exists()).toBe(true)
      expect(bar).not.toContain('Quản trị hệ thống')
    })

    it('shows the platform badge instead of the workspace on a platform page', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: { ...shellProps, variant: 'platform' }, slots })
      const bar = text(wrapper.get('header'))
      expect(bar).toContain('Quản trị hệ thống')
      expect(bar).not.toContain('Workspace a')
      expect(wrapper.get('header').classes()).toContain('border-warning')
    })

    it('marks the workspace topbar with the normal border', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      expect(wrapper.get('header').classes()).toContain('border-line')
      expect(wrapper.get('header').classes()).not.toContain('border-warning')
    })

    it('has every icon button named', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      for (const button of wrapper.get('header').findAll('button').filter((b) => b.text() === '')) expect(button.attributes('aria-label')).toBeTruthy()
    })

    it('without a person shows no user menu', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: { ...shellProps, user: null }, slots })
      expect(text(wrapper.get('header'))).not.toContain('Nguyễn An')
    })

    it('passes up the workspace chosen and the sign-out', async () => {
      const { wrapper } = await mountAt(AppShell, '/', { props: shellProps, slots })
      await openMenu(wrapper.get('header').findAll('button').find((b) => b.text().includes('Workspace a'))!)
      menuItems().find((item) => item.textContent?.includes('Workspace b'))?.click()
      await flush()
      expect(wrapper.emitted('selectWorkspace')).toEqual([['b']])
      await openMenu(wrapper.get('header').findAll('button').find((b) => b.text().includes('Nguyễn An'))!)
      menuItems()[0]?.click()
      await flush()
      expect(wrapper.emitted('logout')).toHaveLength(1)
    })
  })

  it('shows what it is given even without workspaces', async () => {
    const { wrapper } = await mountAt(AppShell, '/', { props: { variant: 'workspace', menu, user: user() }, slots })
    expect(wrapper.find('main').exists()).toBe(true)
  })
})

describe('WorkspaceSwitcher', () => {
  const two = [workspace('a'), workspace('b')]
  const trigger = (wrapper: VueWrapper) => wrapper.get('button')

  it('shows nothing when the current workspace is not among the workspaces', async () => {
    const { wrapper } = await mountAt(WorkspaceSwitcher, '/', { props: { workspaces: two, currentId: 'x' } })
    expect(wrapper.text()).toBe('')
    const none = await mountAt(WorkspaceSwitcher, '/', { props: { workspaces: two, currentId: null } })
    expect(none.wrapper.text()).toBe('')
  })

  it('shows the name as plain text, with no button, when there is only one workspace', async () => {
    const { wrapper } = await mountAt(WorkspaceSwitcher, '/', { props: { workspaces: [workspace('a')], currentId: 'a' } })
    expect(wrapper.find('button').exists()).toBe(false)
    expect(text(wrapper)).toContain('Workspace a')
  })

  it('names the button after the workspace, with what it is read out first', async () => {
    const { wrapper } = await mountAt(WorkspaceSwitcher, '/', { props: { workspaces: two, currentId: 'b' } })
    expect(text(trigger(wrapper))).toBe('Không gian làm việc: Workspace b')
  })

  it('lists every workspace and disables the current one', async () => {
    const { wrapper } = await mountAt(WorkspaceSwitcher, '/', { props: { workspaces: two, currentId: 'a' } })
    await openMenu(trigger(wrapper))
    expect(menuItems().map((item) => item.textContent?.trim())).toEqual(['Workspace a', 'Workspace b'])
    expect(menuItems()[0]?.hasAttribute('data-disabled')).toBe(true)
    expect(menuItems()[1]?.hasAttribute('data-disabled')).toBe(false)
  })

  it('says which workspace was chosen', async () => {
    const { wrapper } = await mountAt(WorkspaceSwitcher, '/', { props: { workspaces: two, currentId: 'a' } })
    await openMenu(trigger(wrapper))
    menuItems()[1]?.click()
    await flush()
    expect(wrapper.emitted('select')).toEqual([['b']])
  })

  it('says nothing when the current workspace is chosen again', async () => {
    const { wrapper } = await mountAt(WorkspaceSwitcher, '/', { props: { workspaces: two, currentId: 'a' } })
    await openMenu(trigger(wrapper))
    menuItems()[0]?.click()
    await flush()
    expect(wrapper.emitted('select')).toBeUndefined()
  })
})

describe('UserMenu', () => {
  it('shows the name and gives the email as the title', async () => {
    const { wrapper } = await mountAt(UserMenu, '/', { props: { user: user({ full_name: 'Nguyễn An', email: 'an@x.vn' }) } })
    expect(wrapper.text()).toContain('Nguyễn An')
    expect(wrapper.get('button').attributes('title')).toBe('an@x.vn')
  })

  it('keeps the name readable by a screen reader at every width', async () => {
    const { wrapper } = await mountAt(UserMenu, '/', { props: { user: user({ full_name: 'Nguyễn An' }) } })
    const name = wrapper.findAll('span').find((span) => span.text() === 'Nguyễn An')
    expect(name?.classes()).toContain('sr-only')
  })

  it('offers to sign out, and says so when it is chosen', async () => {
    const { wrapper } = await mountAt(UserMenu, '/', { props: { user: user() } })
    await openMenu(wrapper.get('button'))
    expect(menuItems().map((item) => item.textContent?.trim())).toEqual(['Đăng xuất'])
    menuItems()[0]?.click()
    await flush()
    expect(wrapper.emitted('logout')).toHaveLength(1)
  })
})

describe('ThemeToggle', () => {
  beforeEach(() => useTheme().setMode('system'))

  it('says which mode is on in its name', async () => {
    const { wrapper } = await mountAt(ThemeToggle, '/')
    expect(wrapper.get('button').attributes('aria-label')).toBe('Giao diện: Theo hệ thống')
  })

  it('offers the three modes and applies the one chosen', async () => {
    const { wrapper } = await mountAt(ThemeToggle, '/')
    await openMenu(wrapper.get('button'))
    expect(menuItems().map((item) => item.textContent?.trim())).toEqual(['Giao diện sáng', 'Giao diện tối', 'Theo hệ thống'])
    menuItems()[1]?.click()
    await flush()
    expect(useTheme().mode.value).toBe('dark')
    expect(wrapper.get('button').attributes('aria-label')).toBe('Giao diện: Giao diện tối')
  })
})

describe('AppBreadcrumb', () => {
  const items = [{ label: 'Nhân sự', to: '/employees' }, { label: 'Hồ sơ', to: '/employees/1' }, { label: 'Nguyễn An' }]

  it('is a navigation landmark with a name', async () => {
    const { wrapper } = await mountAt(AppBreadcrumb, '/', { props: { items } })
    expect(wrapper.get('nav').attributes('aria-label')).toBe('Đường dẫn trang')
  })

  it('links the parents and shows the page itself as the current one', async () => {
    const { wrapper } = await mountAt(AppBreadcrumb, '/', { props: { items } })
    expect(wrapper.findAll('a').map((anchor) => anchor.attributes('href'))).toEqual(['/employees', '/employees/1'])
    expect(wrapper.findAll('[aria-current="page"]')).toHaveLength(1)
    expect(wrapper.get('[aria-current="page"]').text()).toBe('Nguyễn An')
  })

  it('does not link the last item, even when it has a destination', async () => {
    const { wrapper } = await mountAt(AppBreadcrumb, '/', { props: { items: [{ label: 'A', to: '/a' }, { label: 'B', to: '/b' }] } })
    expect(wrapper.findAll('a')).toHaveLength(1)
    expect(wrapper.get('[aria-current="page"]').text()).toBe('B')
  })

  it('shows a parent with no destination as plain text', async () => {
    const { wrapper } = await mountAt(AppBreadcrumb, '/', { props: { items: [{ label: 'A' }, { label: 'B' }] } })
    expect(wrapper.find('a').exists()).toBe(false)
    expect(wrapper.findAll('[aria-current]')).toHaveLength(1)
  })

  it('hides the separators from a screen reader', async () => {
    const { wrapper } = await mountAt(AppBreadcrumb, '/', { props: { items } })
    const separators = wrapper.findAll('svg')
    expect(separators).toHaveLength(2)
    for (const separator of separators) expect(separator.attributes('aria-hidden')).toBe('true')
  })
})

describe('PageHeader', () => {
  it('takes the title from the route', async () => {
    const { wrapper } = await mountAt(PageHeader, '/titled')
    expect(wrapper.get('h1').text()).toBe('Tổng quan')
  })

  it('prefers the title it is given', async () => {
    const { wrapper } = await mountAt(PageHeader, '/titled', { props: { title: 'Nguyễn An' } })
    expect(wrapper.get('h1').text()).toBe('Nguyễn An')
  })

  it('shows no heading when there is no title at all', async () => {
    const { wrapper } = await mountAt(PageHeader, '/')
    expect(wrapper.find('h1').exists()).toBe(false)
  })

  it('shows the description and the actions', async () => {
    const { wrapper } = await mountAt(PageHeader, '/titled', { props: { description: 'Mô tả trang' }, slots: { actions: () => h('button', { type: 'button' }, 'Thêm') } })
    expect(wrapper.text()).toContain('Mô tả trang')
    expect(wrapper.get('button').text()).toBe('Thêm')
  })

  it('leaves out the actions and the description when there are none', async () => {
    const { wrapper } = await mountAt(PageHeader, '/titled')
    expect(wrapper.find('p').exists()).toBe(false)
    expect(wrapper.find('button').exists()).toBe(false)
  })

  it('has no trail for a page without parents', async () => {
    const { wrapper } = await mountAt(PageHeader, '/titled')
    expect(wrapper.find('nav').exists()).toBe(false)
  })

  it('builds the trail from the route: the parents, then the page itself', async () => {
    const { wrapper } = await mountAt(PageHeader, '/trail')
    expect(wrapper.findAll('li').map((item) => item.text())).toEqual(['Nhân sự', 'Tổng quan', 'Danh sách nhân viên'])
    expect(wrapper.get('a').attributes('href')).toBe('/employees')
    expect(wrapper.get('[aria-current="page"]').text()).toBe('Danh sách nhân viên')
  })

  it('ends the trail with the title it is given', async () => {
    const { wrapper } = await mountAt(PageHeader, '/trail', { props: { title: 'Nguyễn An' } })
    expect(wrapper.get('[aria-current="page"]').text()).toBe('Nguyễn An')
  })

  it('uses the trail it is given instead of the route', async () => {
    const { wrapper } = await mountAt(PageHeader, '/trail', { props: { breadcrumb: [{ label: 'X', to: '/' }, { label: 'Y' }] } })
    expect(wrapper.findAll('li').map((item) => item.text())).toEqual(['X', 'Y'])
  })

  it('shows a trail it is given even when the route has none', async () => {
    const { wrapper } = await mountAt(PageHeader, '/titled', { props: { breadcrumb: [{ label: 'X', to: '/' }, { label: 'Y' }] } })
    expect(wrapper.findAll('li')).toHaveLength(2)
  })

  it('shows no trail when it is given an empty one', async () => {
    const { wrapper } = await mountAt(PageHeader, '/trail', { props: { breadcrumb: [] } })
    expect(wrapper.find('nav').exists()).toBe(false)
  })
})

describe('AuthLayout', () => {
  const slots = { default: () => h('p', { id: 'content' }, 'Biểu mẫu') }

  it('is a card in the middle with the page inside main, and no sidebar', async () => {
    const { wrapper } = await mountAt(AuthLayout, '/', { slots })
    expect(wrapper.get('main #content').text()).toBe('Biểu mẫu')
    expect(wrapper.find('aside').exists()).toBe(false)
    expect(wrapper.find('nav').exists()).toBe(false)
    expect(wrapper.findAll('main')).toHaveLength(1)
    expect(wrapper.get('main').attributes('id')).toBe('main-content')
    expect(wrapper.text()).toContain('Nexus Workspace')
  })

  it('has the theme switch and no workspace or user menu', async () => {
    const { wrapper } = await mountAt(AuthLayout, '/', { slots })
    expect(wrapper.findAll('button')).toHaveLength(1)
    expect(wrapper.get('button').attributes('aria-label')).toMatch(/^Giao diện/)
  })
})
