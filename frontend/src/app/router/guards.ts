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
      if (tenant.status !== 'ready') await tenant.load()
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
