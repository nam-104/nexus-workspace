import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { MemberCandidate, ProjectWorkspace, ProjectWorkspaceMember, WorkspaceRole } from '@/modules/projects/types'

export interface WorkspaceInput {
  code: string
  name: string
  description: string | null
}

type Params = Record<string, string | number>

// The project workspace endpoints. Which workspaces come back depends on the data scope of `project_workspace.view`.
export const projectWorkspacesApi = {
  list(params: Params): Promise<Paginated<ProjectWorkspace>> {
    return http.get<Paginated<ProjectWorkspace>>('/project-workspaces', { query: params })
  },

  async get(id: string): Promise<ProjectWorkspace> {
    return (await http.get<{ data: ProjectWorkspace }>(`/project-workspaces/${encodeURIComponent(id)}`)).data
  },

  async create(input: WorkspaceInput): Promise<ProjectWorkspace> {
    return (await http.post<{ data: ProjectWorkspace }>('/project-workspaces', input)).data
  },

  // Only the fields sent change.
  async update(id: string, changes: Partial<WorkspaceInput>): Promise<ProjectWorkspace> {
    return (await http.patch<{ data: ProjectWorkspace }>(`/project-workspaces/${id}`, changes)).data
  },

  async remove(id: string): Promise<void> {
    await http.delete<void>(`/project-workspaces/${id}`)
  },

  members(id: string, params: Params): Promise<Paginated<ProjectWorkspaceMember>> {
    return http.get<Paginated<ProjectWorkspaceMember>>(`/project-workspaces/${id}/members`, { query: params })
  },

  // The active people of the tenant who are not in the workspace yet, found by name only.
  candidates(id: string, params: Params): Promise<Paginated<MemberCandidate>> {
    return http.get<Paginated<MemberCandidate>>(`/project-workspaces/${id}/member-candidates`, { query: params })
  },

  async addMember(id: string, userId: string, role: WorkspaceRole): Promise<ProjectWorkspaceMember> {
    return (await http.post<{ data: ProjectWorkspaceMember }>(`/project-workspaces/${id}/members`, { user_id: userId, role })).data
  },

  async changeRole(id: string, userId: string, role: WorkspaceRole): Promise<ProjectWorkspaceMember> {
    return (await http.patch<{ data: ProjectWorkspaceMember }>(`/project-workspaces/${id}/members/${userId}`, { role })).data
  },

  async removeMember(id: string, userId: string): Promise<void> {
    await http.delete<void>(`/project-workspaces/${id}/members/${userId}`)
  },
}
