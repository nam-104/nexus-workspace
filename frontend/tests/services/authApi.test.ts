import { afterEach, describe, expect, it, vi } from 'vitest'
import { authApi } from '@/services/api/auth'
import { http } from '@/services/http'

afterEach(() => vi.restoreAllMocks())

// Which calls the shared hooks (sign in again, choose another workspace, say the server is in trouble) may react to.
describe('authApi and the shared hooks', () => {
  it('lets the hooks see the answer to the permissions read: "not your workspace" and "signed out" are theirs to handle', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue({ data: { permissions: {}, is_owner: false } })
    await authApi.myPermissions()
    expect(get).toHaveBeenCalledTimes(1)
    expect(get.mock.calls[0]?.[1]?.silent).not.toBe(true)
    // It names the workspace (no `tenantless`): that is what the server checks.
    expect(get.mock.calls[0]?.[1]?.tenantless).not.toBe(true)
  })

  it('keeps the workspace list and /me for the person, not for a workspace', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue({ data: [] })
    await authApi.workspaces()
    await authApi.me()
    expect(get.mock.calls.map((call) => call[1]?.tenantless)).toEqual([true, true])
  })

  it('asks for the reset mail and sets the new password without a workspace', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue(undefined)
    await authApi.forgotPassword('a@b.c')
    await authApi.resetPassword({ email: 'a@b.c', token: 't', password: 'p'.repeat(12), passwordConfirmation: 'p'.repeat(12) })
    expect(post.mock.calls[0]).toEqual(['/auth/forgot-password', { email: 'a@b.c' }, { tenantless: true }])
    expect(post.mock.calls[1]).toEqual([
      '/auth/reset-password',
      { email: 'a@b.c', token: 't', password: 'p'.repeat(12), password_confirmation: 'p'.repeat(12) },
      { tenantless: true },
    ])
  })
})
