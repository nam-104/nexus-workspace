import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { Member } from '@/modules/members/types'

// The member endpoints (docs/architecture/api-conventions.md): the people of the current workspace, and the roles each holds.
export const membersApi = {
  list(params: Record<string, string | number>): Promise<Paginated<Member>> {
    return http.get<Paginated<Member>>('/members', { query: params })
  },

  // Replaces every role of the member: what is not listed is taken away (an empty list takes them all).
  async replaceRoles(userId: string, roleIds: string[]): Promise<void> {
    await http.put<unknown>(`/members/${userId}/roles`, { roles: roleIds })
  },

  // Takes an active member out of the workspace at once; the note, if any, goes to the audit log only.
  async suspend(userId: string, reason: string | null): Promise<void> {
    await http.post<unknown>(`/members/${userId}/suspend`, reason === null ? {} : { reason })
  },

  async reactivate(userId: string): Promise<void> {
    await http.post<unknown>(`/members/${userId}/reactivate`, {})
  },

  // One to one: a member has at most one employee and an employee at most one member.
  async linkEmployee(userId: string, employeeId: string): Promise<void> {
    await http.put<unknown>(`/members/${userId}/employee`, { employee_id: employeeId })
  },

  async unlinkEmployee(userId: string): Promise<void> {
    await http.delete<void>(`/members/${userId}/employee`)
  },
}
