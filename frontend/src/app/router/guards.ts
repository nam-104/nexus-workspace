import type { Pinia } from 'pinia'
import type { RouteLocationNormalized, RouteLocationRaw, Router } from 'vue-router'
import { useAuth } from '@/composables/useAuth'
import { usePermission } from '@/composables/usePermission'
import { useTenant } from '@/composables/useTenant'

export function loginRoute(to: RouteLocationNormalized): RouteLocationRaw {
  return { name: 'login', query: to.fullPath === '/' ? {} : { redirect: to.fullPath } }
}

// Why the person is asked to choose again, when it is not simply the first time: the membership ended, or the workspace
// is closed or unknown. The workspaces page explains it above the list.
export type WorkspaceReason = 'removed' | 'unavailable'

export function workspacesRoute(to: RouteLocationNormalized, reason?: WorkspaceReason): RouteLocationRaw {
  const query: Record<string, string> = {}
  if (to.fullPath !== '/') query.redirect = to.fullPath
  if (reason !== undefined) query.reason = reason
  return { name: 'workspaces', query }
}

// A link can name the workspace it belongs to with ?tenant= (the links in the e-mails do, and those never change). It is a
// hint anyone can write: it is only compared with the workspaces of the person, never sent anywhere. One they can enter
// becomes the workspace of this tab before anything of the page is read, and the hint leaves the address, so changing the
// workspace later and reloading does not bring the old one back. Any other value keeps the workspace they are in and
// says that the link is not for them. The list is read again once when it was read earlier: they may just have joined.
async function enterNamedWorkspace(to: RouteLocationNormalized, tenant: ReturnType<typeof useTenant>, listIsFresh: boolean): Promise<RouteLocationRaw> {
  const id = typeof to.query.tenant === 'string' ? to.query.tenant : ''
  let entered = tenant.select(id)
  if (!entered && id !== '' && !listIsFresh) {
    await tenant.load()
    entered = tenant.select(id)
  }
  if (!entered) return { name: 'forbidden', query: { reason: 'workspace' } }

  const query = { ...to.query }
  delete query.tenant
  return { path: to.path, query, hash: to.hash }
}

// Decides every navigation by what the route declares in meta.access (default: tenant), waiting for who is signed in,
// the workspaces and the permissions to be known first, so a page never shows for a moment and then vanishes.
// A failure of the server while that is read keeps the person where they are (the generic hooks already said so),
// unless it ended the session or the workspace, which have their own destination.
export function installAuthGuard(router: Router, pinia: Pinia): void {
  router.beforeEach(async (to) => {
    const access = to.meta.access ?? 'tenant'
    if (access === 'public') return true

    const auth = useAuth(pinia)
    await auth.bootstrap()
    if (access === 'guest') return auth.status === 'authed' ? { name: 'home' } : true
    if (auth.status !== 'authed') return loginRoute(to)
    if (access === 'user') return true

    const tenant = useTenant(pinia)
    const permission = usePermission(pinia)
    try {
      const listIsFresh = tenant.status !== 'ready'
      if (listIsFresh) await tenant.load()
      if (to.query.tenant !== undefined) return await enterNamedWorkspace(to, tenant, listIsFresh)
      if (tenant.current !== null) await permission.load()
    } catch {
      if (auth.status !== 'authed') return loginRoute(to)
      if (tenant.current === null) return workspacesRoute(to)
      return false
    }
    if (tenant.current === null) return workspacesRoute(to)

    const required = to.meta.permission === undefined ? [] : [to.meta.permission].flat()
    if (required.length > 0 && !permission.canAny(required)) return { name: 'forbidden' }
    return true
  })
}
