import { describe, expect, it, vi } from 'vitest'
import { APP_MENU } from '@/app/navigation/menu'
import { router } from '@/app/router'
import { useToast } from '@/composables/useToast'

// Which frame each page sits in (App.vue picks the layout from meta.layout).
const metaOf = (name: string) => router.resolve({ name }).meta

describe('route layouts', () => {
  it('puts the pages of a workspace in the app layout', () => {
    expect(metaOf('home').layout).toBe('app')
  })

  it.each(['login', 'forgot-password', 'reset-password', 'workspaces', 'forbidden', 'server-error', 'not-found'])('puts %s in the centered layout', (name) => {
    expect(metaOf(name).layout).toBe('auth')
  })

  it('leaves the developer previews bare', () => {
    expect(metaOf('playground').layout).toBeUndefined()
    expect(metaOf('playground-layout').layout).toBeUndefined()
  })

  it('names a layout for every page except the previews (a route that only redirects shows none)', () => {
    const framed = router.getRoutes().filter((route) => route.redirect === undefined && !String(route.name).startsWith('playground'))
    expect(framed.length).toBeGreaterThan(5)
    for (const route of framed) expect(['app', 'platform', 'auth'], String(route.name)).toContain(route.meta.layout)
  })

  it('sends an unknown address to the not-found page', () => {
    expect(router.resolve('/nowhere/at/all').name).toBe('not-found')
  })

  it('does not let the preview of the layout swallow the home page', () => {
    expect(router.resolve('/').name).toBe('home')
    expect(router.resolve('/playground/layout/payroll').name).toBe('playground-layout')
    expect(router.resolve('/playground/layout').name).toBe('playground-layout')
  })

  it('gives the home page a title for its header, and asks nothing special to open it', () => {
    const home = metaOf('home')
    expect(home.titleKey).toBe('menu.dashboard')
    expect(home.access).toBeUndefined()
  })

  it('opens the error page to anyone, because a failure can come before sign-in', () => {
    expect(router.resolve('/500').name).toBe('server-error')
    expect(metaOf('server-error').access).toBe('public')
  })

  it('opens the members screen to a person who may view members or invite, in the page and in the menu alike', () => {
    expect(metaOf('members').permission).toEqual(['member.view', 'member.invite'])
    expect(APP_MENU.find((item) => item.key === 'members')?.permission).toEqual(['member.view', 'member.invite'])
  })

  it('opens the page that accepts an invitation to anyone, without a sign-in or a workspace, in the card layout', () => {
    expect(router.resolve('/accept-invitation').name).toBe('accept-invitation')
    expect(metaOf('accept-invitation').access).toBe('public')
    expect(metaOf('accept-invitation').layout).toBe('auth')
  })

  it('asks workspace.view for the settings page and for its menu entry alike', () => {
    expect(metaOf('settings').permission).toBe('workspace.view')
    expect(metaOf('settings').layout).toBe('app')
    expect(APP_MENU.find((entry) => entry.to === '/settings')?.permission).toBe('workspace.view')
  })

  it('asks employee.view for the employee list and for its menu entry alike, under the Nhân sự group', () => {
    expect(metaOf('employees').permission).toBe('employee.view')
    expect(metaOf('employees').layout).toBe('app')
    const group = APP_MENU.find((entry) => entry.key === 'hr')
    expect(group?.to).toBeUndefined()
    expect(group?.children?.find((entry) => entry.to === '/employees')?.permission).toBe('employee.view')
  })

  it('asks team.view for the team list and for its menu entry alike, next to the employees under Nhân sự', () => {
    expect(metaOf('teams').permission).toBe('team.view')
    expect(metaOf('teams').layout).toBe('app')
    const group = APP_MENU.find((entry) => entry.key === 'hr')
    expect(group?.children?.map((entry) => entry.to)).toEqual(['/employees', '/teams'])
    expect(group?.children?.find((entry) => entry.to === '/teams')?.permission).toBe('team.view')
  })

  it('asks for the same permission in the pages of projects and in their menu entries, under the Dự án group', () => {
    const group = APP_MENU.find((entry) => entry.key === 'project-group')
    expect(group?.to).toBeUndefined()
    expect(group?.children?.map((entry) => [entry.to, entry.permission])).toEqual([
      ['/projects', 'project.view'],
      ['/project-workspaces', 'project_workspace.view'],
    ])
    for (const [path, permission] of [['/projects', 'project.view'], ['/projects/p1', 'project.view'], ['/project-workspaces', 'project_workspace.view'], ['/project-workspaces/w1', 'project_workspace.view']] as const) {
      const { meta } = router.resolve(path)
      expect([meta.permission, meta.layout, meta.access], path).toEqual([permission, 'app', undefined])
    }
  })

  it('answers the link of a task in an e-mail with the page of its project, the workspace it names going along', async () => {
    const seen: string[] = []
    const remove = router.beforeEach((to) => {
      seen.push(to.fullPath)
      return false
    })
    await router.push('/projects/p1/tasks/t1?tenant=b')
    remove()
    expect(seen).toEqual(['/projects/p1?tenant=b'])
  })

  it('asks employee.create for the new-employee form and employee.update for the edit form, and keeps /employees/new from being read as an id', () => {
    expect(metaOf('employee-new').permission).toBe('employee.create')
    const edit = router.resolve({ name: 'employee-edit', params: { id: 'e-an' } }).meta
    expect(edit.permission).toBe('employee.update')
    expect(router.resolve('/employees/new').name).toBe('employee-new')
    expect(router.resolve('/employees/e-an/edit').name).toBe('employee-edit')
    expect(router.resolve('/employees/e-an/edit').params.id).toBe('e-an')
    expect(metaOf('employee-new').layout).toBe('app')
    expect(edit.layout).toBe('app')
  })

  it('answers a page whose code cannot be loaded with the error page', async () => {
    const remove = router.addRoute({ path: '/chunk-fails', name: 'chunk-fails', component: () => Promise.reject(new Error('Failed to fetch module')), meta: { access: 'public' } })
    await router.push('/chunk-fails').catch(() => {})
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('server-error'))
    remove()
    await router.push('/')
  })

  it('keeps the person where they are, and tells them, when the page cannot be loaded for lack of a network', async () => {
    useToast().clear()
    vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(false)
    const remove = router.addRoute({ path: '/chunk-offline', name: 'chunk-offline', component: () => Promise.reject(new Error('Failed to fetch module')), meta: { access: 'public' } })
    await router.push('/').catch(() => {})
    await router.push('/chunk-offline').catch(() => {})
    await vi.waitFor(() => expect(useToast().toasts.value.map((toast) => toast.message)).toEqual(['Không kết nối được tới máy chủ. Kiểm tra mạng rồi thử lại.']))
    expect(router.currentRoute.value.name).toBe('home')
    remove()
    useToast().clear()
    vi.restoreAllMocks()
  })
})
