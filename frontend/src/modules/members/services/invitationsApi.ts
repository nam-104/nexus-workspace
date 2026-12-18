import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { InspectedInvitation, Invitation, InvitationBody, JoinedWorkspace } from '@/modules/members/types'

// The invitation endpoints (docs/architecture/api-conventions.md): what the people who invite do, and the two calls of the
// person who was invited, which need no sign-in and no workspace (the token of the invitation is the key).
export const invitationsApi = {
  list(params: Record<string, string | number>): Promise<Paginated<Invitation>> {
    return http.get<Paginated<Invitation>>('/invitations', { query: params })
  },

  // One person per call: the API takes one address at a time.
  async invite(body: InvitationBody): Promise<Invitation> {
    return (await http.post<{ data: Invitation }>('/invitations', body)).data
  },

  // A new token and a new expiry: the earlier link stops working.
  async resend(id: string): Promise<Invitation> {
    return (await http.post<{ data: Invitation }>(`/invitations/${id}/resend`, {})).data
  },

  async revoke(id: string): Promise<void> {
    await http.delete<void>(`/invitations/${id}`)
  },

  async inspect(token: string): Promise<InspectedInvitation> {
    return (await http.post<{ data: InspectedInvitation }>('/invitations/inspect', { token }, { tenantless: true })).data
  },

  // The password is sent only for an account that was made for the invitation (`needs_password`).
  async accept(input: { token: string; password?: string; passwordConfirmation?: string }): Promise<JoinedWorkspace> {
    const body: Record<string, string> = { token: input.token }
    if (input.password !== undefined) {
      body.password = input.password
      body.password_confirmation = input.passwordConfirmation ?? ''
    }
    return (await http.post<{ data: JoinedWorkspace }>('/invitations/accept', body, { tenantless: true })).data
  },
}
