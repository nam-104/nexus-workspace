import { http } from '@/services/http'
import type { MyPermissions, User, Workspace } from '@/types/auth'

// The calls that belong to the person, not to one workspace (they send no X-Tenant-ID), and the one that reads what
// the person may do in the chosen workspace.
export const authApi = {
  async me(): Promise<User> {
    return (await http.get<{ data: User }>('/me', { tenantless: true })).data
  },

  async login(email: string, password: string): Promise<User> {
    return (await http.post<{ data: User }>('/auth/login', { email, password }, { tenantless: true })).data
  },

  // Always answers 202, whether or not the address has an account.
  async forgotPassword(email: string): Promise<void> {
    await http.post<void>('/auth/forgot-password', { email }, { tenantless: true })
  },

  async resetPassword(input: { email: string; token: string; password: string; passwordConfirmation: string }): Promise<void> {
    await http.post<void>(
      '/auth/reset-password',
      { email: input.email, token: input.token, password: input.password, password_confirmation: input.passwordConfirmation },
      { tenantless: true },
    )
  },

  async logout(): Promise<void> {
    await http.post<void>('/auth/logout', undefined, { tenantless: true, silent: true })
  },

  async workspaces(): Promise<Workspace[]> {
    return (await http.get<{ data: Workspace[] }>('/workspaces', { tenantless: true })).data
  },

  // Not silent: the answer can be "this workspace is not yours" or "you are signed out", which the shared hooks turn into the
  // choice of another workspace or the sign-in page (found by the browser tests on the real backend, step 14.4).
  async myPermissions(): Promise<MyPermissions> {
    return (await http.get<{ data: MyPermissions }>('/me/permissions')).data
  },
}
