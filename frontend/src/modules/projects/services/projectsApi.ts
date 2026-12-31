import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { MemberCandidate, Project, ProjectColumn, ProjectMember, ProjectRole, ProjectStatus, Sprint } from '@/modules/projects/types'

export interface ProjectInput {
  workspace_id: string
  code: string
  name: string
  description: string | null
}

// The code and the workspace of a project never change, and the status has its own endpoints.
export type ProjectChanges = Partial<Pick<ProjectInput, 'name' | 'description'>>

type Params = Record<string, string | number>

// The project endpoints. Which projects come back depends on the data scope of `project.view`.
export const projectsApi = {
  list(params: Params): Promise<Paginated<Project>> {
    return http.get<Paginated<Project>>('/projects', { query: params })
  },

  async get(id: string): Promise<Project> {
    return (await http.get<{ data: Project }>(`/projects/${encodeURIComponent(id)}`)).data
  },

  async create(input: ProjectInput): Promise<Project> {
    return (await http.post<{ data: Project }>('/projects', input)).data
  },

  // Only the fields sent change.
  async update(id: string, changes: ProjectChanges): Promise<Project> {
    return (await http.patch<{ data: Project }>(`/projects/${id}`, changes)).data
  },

  async changeStatus(id: string, status: ProjectStatus): Promise<Project> {
    return (await http.post<{ data: Project }>(`/projects/${id}/status`, { status })).data
  },

  async archive(id: string): Promise<Project> {
    return (await http.post<{ data: Project }>(`/projects/${id}/archive`)).data
  },

  async restore(id: string): Promise<Project> {
    return (await http.post<{ data: Project }>(`/projects/${id}/restore`)).data
  },

  async remove(id: string): Promise<void> {
    await http.delete<void>(`/projects/${id}`)
  },

  columns(id: string, params: Params): Promise<Paginated<ProjectColumn>> {
    return http.get<Paginated<ProjectColumn>>(`/projects/${id}/columns`, { query: params })
  },

  sprints(id: string, params: Params): Promise<Paginated<Sprint>> {
    return http.get<Paginated<Sprint>>(`/projects/${id}/sprints`, { query: params })
  },

  members(id: string, params: Params): Promise<Paginated<ProjectMember>> {
    return http.get<Paginated<ProjectMember>>(`/projects/${id}/members`, { query: params })
  },

  // The active people of the project's workspace who are not in the project yet, found by name only.
  candidates(id: string, params: Params): Promise<Paginated<MemberCandidate>> {
    return http.get<Paginated<MemberCandidate>>(`/projects/${id}/member-candidates`, { query: params })
  },

  async addMember(id: string, userId: string, role: ProjectRole): Promise<ProjectMember> {
    return (await http.post<{ data: ProjectMember }>(`/projects/${id}/members`, { user_id: userId, role })).data
  },

  async changeRole(id: string, userId: string, role: ProjectRole): Promise<ProjectMember> {
    return (await http.patch<{ data: ProjectMember }>(`/projects/${id}/members/${userId}`, { role })).data
  },

  async removeMember(id: string, userId: string): Promise<void> {
    await http.delete<void>(`/projects/${id}/members/${userId}`)
  },
}
