import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { PermissionInfo, Role, RoleGrantInput } from '@/modules/authorization/types'

// The role endpoints of the Authorization module (docs/architecture/api-conventions.md): roles of the current
// workspace, and the catalog of permissions they can be given.
export const rolesApi = {
  list(params: Record<string, string | number>): Promise<Paginated<Role>> {
    return http.get<Paginated<Role>>('/roles', { query: params })
  },

  async get(id: string): Promise<Role> {
    return (await http.get<{ data: Role }>(`/roles/${id}`)).data
  },

  async create(name: string, code: string): Promise<Role> {
    return (await http.post<{ data: Role }>('/roles', { name, code })).data
  },

  async rename(id: string, name: string): Promise<Role> {
    return (await http.patch<{ data: Role }>(`/roles/${id}`, { name })).data
  },

  // Replaces every grant of the role: what is not listed is taken away.
  async replacePermissions(id: string, permissions: RoleGrantInput[]): Promise<Role> {
    return (await http.put<{ data: Role }>(`/roles/${id}/permissions`, { permissions })).data
  },

  async remove(id: string): Promise<void> {
    await http.delete<void>(`/roles/${id}`)
  },

  // The whole catalog in one page (it has fewer than 100 entries), grouped by module.
  catalog(): Promise<Paginated<PermissionInfo>> {
    return http.get<Paginated<PermissionInfo>>('/permissions', { query: { per_page: 100, sort: 'module,code' } })
  },
}
