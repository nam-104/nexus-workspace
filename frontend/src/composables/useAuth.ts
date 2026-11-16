import { ref } from 'vue'
import { defineStore } from 'pinia'
import { useTenant } from '@/composables/useTenant'
import { authApi } from '@/services/api/auth'
import { isApiError } from '@/services/http'
import type { User } from '@/types/auth'

// Who is signed in. The session is the Sanctum cookie (HttpOnly), so nothing secret is kept here, only the profile.
// `unknown` lasts until the first /me answers; the router waits for it, so a page never flashes the wrong state.
export type AuthStatus = 'unknown' | 'guest' | 'authed'

export const useAuth = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const status = ref<AuthStatus>('unknown')
  let booting: Promise<void> | null = null

  // Asks who is signed in, once. 401 only means "nobody"; any other failure also ends as guest (the generic hooks have
  // already told the person that the server is in trouble).
  function bootstrap(): Promise<void> {
    if (status.value !== 'unknown') return Promise.resolve()
    booting ??= authApi
      .me()
      .then((me) => {
        user.value = me
        status.value = 'authed'
      })
      .catch((error: unknown) => {
        if (!isApiError(error)) throw error
        status.value = 'guest'
      })
      .finally(() => {
        booting = null
      })
    return booting
  }

  async function login(email: string, password: string): Promise<User> {
    const me = await authApi.login(email, password)
    user.value = me
    status.value = 'authed'
    return me
  }

  // Back to "nobody" and everything that belonged to the person is dropped (a 401 from anywhere ends here too). The
  // permission store watches the workspace, so emptying it here empties the permissions at the same moment.
  function clear(): void {
    user.value = null
    status.value = 'guest'
    useTenant().reset()
  }

  // Ends the session on the server, but the person is signed out here even when that call fails.
  async function logout(): Promise<void> {
    try {
      await authApi.logout()
    } finally {
      useTenant().forget()
      clear()
    }
  }

  return { user, status, bootstrap, login, logout, clear }
})
