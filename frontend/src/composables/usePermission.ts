import { ref, watch } from 'vue'
import { defineStore } from 'pinia'
import { useTenant } from '@/composables/useTenant'
import { authApi } from '@/services/api/auth'
import { DATA_SCOPES, type DataScope } from '@/types/auth'

// What the person may do in the current workspace, as the server reports it (GET /me/permissions). It only decides
// what is shown: every endpoint checks the permission again. Until the answer is in, nothing is allowed (default
// deny); a change of workspace drops everything at once and reads the new workspace's permissions.
export const usePermission = defineStore('permission', () => {
  const tenant = useTenant()
  const permissions = ref<Record<string, DataScope>>({})
  const isOwner = ref(false)
  const status = ref<'idle' | 'loading' | 'ready' | 'error'>('idle')
  // Bumped whenever the answer on its way may no longer belong here (another workspace, signed out).
  let generation = 0
  let inflight: Promise<void> | null = null

  // The map is empty until an answer is in (and again after reset), which is what makes it default deny.
  function can(code: string): boolean {
    return Object.hasOwn(permissions.value, code)
  }

  function scopeOf(code: string): DataScope | null {
    return can(code) ? (permissions.value[code] ?? null) : null
  }

  // True when the person's reach for the permission is at least `scope` (for example DEPARTMENT covers TEAM).
  function covers(code: string, scope: DataScope): boolean {
    const held = scopeOf(code)
    return held !== null && DATA_SCOPES.indexOf(held) >= DATA_SCOPES.indexOf(scope)
  }

  const canAny = (codes: readonly string[]) => codes.some(can)
  const canAll = (codes: readonly string[]) => codes.every(can)

  function reset(): void {
    generation++
    inflight = null
    permissions.value = {}
    isOwner.value = false
    status.value = 'idle'
  }

  // `force` reads again even when the permissions are known, keeping the old ones until the new arrive (after a 403).
  function load(options: { force?: boolean } = {}): Promise<void> {
    if (tenant.currentId === null) return Promise.reject(new Error('No workspace is chosen.'))
    if (status.value === 'ready' && !options.force) return Promise.resolve()
    if (inflight !== null) return inflight

    const mine = generation
    const forced = status.value === 'ready'
    if (!forced) status.value = 'loading'
    inflight = authApi
      .myPermissions()
      .then((answer) => {
        if (mine !== generation) return
        permissions.value = answer.permissions
        isOwner.value = answer.is_owner
        status.value = 'ready'
      })
      .catch((error: unknown) => {
        if (mine === generation) {
          if (!forced) status.value = 'error'
        }
        throw error
      })
      .finally(() => {
        if (mine === generation) inflight = null
      })
    return inflight
  }

  // Another workspace, another set: drop at once (sync, before any request of the new workspace is sent) and read again.
  watch(
    () => tenant.currentId,
    (id) => {
      reset()
      if (id !== null) load().catch(() => {})
    },
    { flush: 'sync' },
  )

  return { permissions, isOwner, status, can, scopeOf, covers, canAny, canAll, load, reset }
})
