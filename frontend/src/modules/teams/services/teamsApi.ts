import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { Team, TeamMember } from '@/modules/teams/types'

// The team endpoints of the Organization module (docs/architecture/api-conventions.md). Which teams come back depends on the
// data scope of the person's `team.view`.
export const teamsApi = {
  list(params: Record<string, string | number>): Promise<Paginated<Team>> {
    return http.get<Paginated<Team>>('/teams', { query: params })
  },

  // The department is chosen here and never changes: a team stays where it was made.
  async create(name: string, departmentId: string): Promise<Team> {
    return (await http.post<{ data: Team }>('/teams', { name, department_id: departmentId })).data
  },

  // Only the name changes.
  async rename(id: string, name: string): Promise<Team> {
    return (await http.patch<{ data: Team }>(`/teams/${id}`, { name })).data
  },

  async remove(id: string): Promise<void> {
    await http.delete<void>(`/teams/${id}`)
  },

  members(id: string, params: Record<string, string | number>): Promise<Paginated<TeamMember>> {
    return http.get<Paginated<TeamMember>>(`/teams/${id}/members`, { query: params })
  },

  async addMember(id: string, employeeId: string): Promise<TeamMember> {
    return (await http.post<{ data: TeamMember }>(`/teams/${id}/members`, { employee_id: employeeId })).data
  },

  async removeMember(id: string, employeeId: string): Promise<void> {
    await http.delete<void>(`/teams/${id}/members/${employeeId}`)
  },
}
