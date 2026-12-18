import { afterEach, describe, expect, it, vi } from 'vitest'
import { invitationsApi } from '@/modules/members/services/invitationsApi'
import { http } from '@/services/http'

afterEach(() => vi.restoreAllMocks())

describe('invitationsApi', () => {
  it('inspects and accepts for the person, not for a workspace: the token is the key', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: {} })
    await invitationsApi.inspect('tok')
    await invitationsApi.accept({ token: 'tok' })
    expect(post.mock.calls[0]).toEqual(['/invitations/inspect', { token: 'tok' }, { tenantless: true }])
    expect(post.mock.calls[1]).toEqual(['/invitations/accept', { token: 'tok' }, { tenantless: true }])
  })

  it('sends the password with its confirmation only when there is one', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: {} })
    await invitationsApi.accept({ token: 'tok', password: 'p'.repeat(12), passwordConfirmation: 'q'.repeat(12) })
    expect(post.mock.calls[0]?.[1]).toEqual({ token: 'tok', password: 'p'.repeat(12), password_confirmation: 'q'.repeat(12) })
  })

  it('names the workspace for what the people who invite do', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: {} })
    const del = vi.spyOn(http, 'delete').mockResolvedValue(undefined)
    await invitationsApi.invite({ email: 'a@b.c', full_name: 'A' })
    await invitationsApi.resend('i1')
    await invitationsApi.revoke('i1')
    expect(post.mock.calls.map((call) => [call[0], call[2]?.tenantless])).toEqual([['/invitations', undefined], ['/invitations/i1/resend', undefined]])
    expect(del).toHaveBeenCalledWith('/invitations/i1')
  })
})
