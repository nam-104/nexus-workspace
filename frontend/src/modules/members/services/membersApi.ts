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
}
