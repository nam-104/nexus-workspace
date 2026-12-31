import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { Board, Burndown, MemberCandidate, Project, ProjectColumn, ProjectMember, ProjectRole, ProjectStatus, Sprint, TaskStatus } from '@/modules/projects/types'

export interface ProjectInput {
  workspace_id: string
  code: string
  name: string
  description: string | null
}

// The code and the workspace of a project never change, and the status has its own endpoints.
export type ProjectChanges = Partial<Pick<ProjectInput, 'name' | 'description'>>

export interface SprintInput {
  name: string
  goal: string | null
  start_date: string
  end_date: string
}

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

  async createColumn(id: string, input: { name: string; status: TaskStatus }): Promise<ProjectColumn> {
    return (await http.post<{ data: ProjectColumn }>(`/projects/${id}/columns`, input)).data
  },

  async renameColumn(id: string, columnId: string, name: string): Promise<ProjectColumn> {
    return (await http.patch<{ data: ProjectColumn }>(`/projects/${id}/columns/${columnId}`, { name })).data
  },

  // Every column of the project, in the new order.
  async orderColumns(id: string, columnIds: readonly string[]): Promise<void> {
    await http.put<unknown>(`/projects/${id}/columns/order`, { column_ids: columnIds })
  },

  // The tasks of the column go to `targetId`, another column of the same status, named in the address: the API does not read
  // the body of a DELETE.
  async removeColumn(id: string, columnId: string, targetId: string): Promise<void> {
    await http.delete<void>(`/projects/${id}/columns/${columnId}`, { query: { target_column_id: targetId } })
  },

  async board(id: string, params: Params): Promise<Board> {
    return (await http.get<{ data: Board }>(`/projects/${id}/board`, { query: params })).data
  },

  sprints(id: string, params: Params): Promise<Paginated<Sprint>> {
    return http.get<Paginated<Sprint>>(`/projects/${id}/sprints`, { query: params })
  },

  async createSprint(id: string, input: SprintInput): Promise<Sprint> {
    return (await http.post<{ data: Sprint }>(`/projects/${id}/sprints`, input)).data
  },

  // Only the fields sent change.
  async updateSprint(id: string, sprintId: string, changes: Partial<SprintInput>): Promise<Sprint> {
    return (await http.patch<{ data: Sprint }>(`/projects/${id}/sprints/${sprintId}`, changes)).data
  },

  async startSprint(id: string, sprintId: string): Promise<Sprint> {
    return (await http.post<{ data: Sprint }>(`/projects/${id}/sprints/${sprintId}/start`)).data
  },

  // The tasks still to do go to `targetId`, a planned sprint, or to the backlog (null).
  async completeSprint(id: string, sprintId: string, targetId: string | null): Promise<Sprint> {
    return (await http.post<{ data: Sprint }>(`/projects/${id}/sprints/${sprintId}/complete`, { target_sprint_id: targetId })).data
  },

  async removeSprint(id: string, sprintId: string): Promise<void> {
    await http.delete<void>(`/projects/${id}/sprints/${sprintId}`)
  },

  async burndown(id: string, sprintId: string, timezone: string): Promise<Burndown> {
    return (await http.get<{ data: Burndown }>(`/projects/${id}/sprints/${sprintId}/burndown`, { query: { timezone } })).data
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
