import { watch } from 'vue'
import type { Pinia } from 'pinia'
import type { QueryClient } from '@tanstack/vue-query'
import type { Router } from 'vue-router'
import { loginRoute, workspacesRoute } from '@/app/router/guards'
import { useAuth } from '@/composables/useAuth'
import { usePermission } from '@/composables/usePermission'
import { useTenant } from '@/composables/useTenant'
import { useToast } from '@/composables/useToast'
import { http } from '@/services/http'

const OWN_COUNTDOWN = new Set(['login', 'forgot-password', 'reset-password'])

type Translate = (key: string, params?: Record<string, unknown>) => string

// Connects the HTTP client to the rest of the application: which workspace it names, and what every screen does the
// same way when the answer is "sign in again", "not your workspace", "not allowed", "slow down" or "server trouble".
// Form errors (422) and business errors (409) are left to the screen that sent the request.
export function setupHttp(deps: { router: Router; pinia: Pinia; queryClient: QueryClient; t: Translate; client?: typeof http }): void {
  const { router, pinia, queryClient, t } = deps
  const client = deps.client ?? http
  const auth = useAuth(pinia)
  const tenant = useTenant(pinia)
  const permission = usePermission(pinia)
  const toast = useToast()

  // A page that needs a signed-in person (or a workspace) is left; sign-in and public pages stay where they are.
  const needs = (level: 'user' | 'tenant') => {
    const access = router.currentRoute.value.meta.access ?? 'tenant'
    return level === 'user' ? access === 'user' || access === 'tenant' : access === 'tenant'
  }

  client.setHooks({
    tenantId: () => tenant.currentId,

    // The very first /me of a page load answers 401 for a visitor who is not signed in: that is not news.
    onUnauthenticated: () => {
      if (auth.status !== 'authed') return
      auth.clear()
      if (needs('user')) void router.push(loginRoute(router.currentRoute.value))
    },

    // The workspace was refused (membership ended, workspace closed): forget it and ask again.
    onNotMember: () => {
      tenant.forget()
      if (needs('tenant')) void router.push(workspacesRoute(router.currentRoute.value, 'removed'))
    },
    onTenantInvalid: () => {
      tenant.forget()
      if (needs('tenant')) void router.push(workspacesRoute(router.currentRoute.value, 'unavailable'))
    },

    // The roles may just have changed: say so, and read the permissions again so the buttons follow.
    onForbidden: () => {
      toast.error(t('errors.forbidden'))
      if (tenant.currentId !== null) permission.load({ force: true }).catch(() => {})
    },

    // These forms show their own countdown, so a second message on top of it would only repeat it.
    onRateLimited: (error) => {
      if (OWN_COUNTDOWN.has(String(router.currentRoute.value.name))) return
      toast.warning(error.retryAfter === null ? t('errors.rateLimitedNoWait') : t('errors.rateLimited', { seconds: error.retryAfter }))
    },

    onServerError: (error) => {
      toast.error(error.status === 0 ? t('errors.network') : t('errors.server'))
    },
  })

  // What was fetched for one workspace or one person must not show for another: stop what is on its way and drop it.
  watch(
    () => tenant.currentId,
    () => {
      void queryClient.cancelQueries()
      queryClient.clear()
    },
    { flush: 'sync' },
  )
  watch(
    () => auth.status,
    (status) => {
      if (status === 'guest') queryClient.clear()
    },
    { flush: 'sync' },
  )
}
