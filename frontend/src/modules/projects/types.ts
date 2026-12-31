// The shapes the project workspace and project endpoints answer with (Scribe groups Project workspaces and Projects). A
// project workspace is a group of projects with its own members; the workspace a person signs in to is a tenant, not this.

// What the person who asks may do, worked out by the API from their permissions, scope and role: the screens show buttons by
// it and never work out the rights themselves. An action may still be refused for its state (409).
export interface ProjectWorkspaceAbilities {
  update: boolean
  delete: boolean
  manage_members: boolean
  create_project: boolean
}

export interface ProjectWorkspace {
  id: string
  code: string
  name: string
  description: string | null
  created_by: string | null
  created_at: string
  updated_at: string
  abilities: ProjectWorkspaceAbilities
}

export const WORKSPACE_ROLES = ['OWNER', 'MEMBER', 'VIEWER'] as const
export type WorkspaceRole = (typeof WORKSPACE_ROLES)[number]

export const PROJECT_ROLES = ['MANAGER', 'MEMBER', 'VIEWER'] as const
export type ProjectRole = (typeof PROJECT_ROLES)[number]

export type MemberRole = WorkspaceRole | ProjectRole

// `status` is that of the person's membership of the tenant: one who is not ACTIVE holds nothing here until they are again.
export interface PlaceMember<Role extends string = MemberRole> {
  user_id: string
  full_name: string | null
  role: Role
  status: string
  created_at: string
}

export interface ProjectWorkspaceMember extends PlaceMember<WorkspaceRole> {
  workspace_id: string
}

export interface ProjectMember extends PlaceMember<ProjectRole> {
  project_id: string
}

// Someone who can be put in a workspace or a project: the API gives the name and nothing else, on purpose.
export interface MemberCandidate {
  id: string
  full_name: string
}

export const PROJECT_STATUSES = ['PLANNED', 'ACTIVE', 'ON_HOLD', 'COMPLETED', 'ARCHIVED'] as const
export type ProjectStatus = (typeof PROJECT_STATUSES)[number]

// Where each status can go (Domain\ProjectStatus::MOVES of the backend, which has the last word). Archiving and restoring
// are not among them: they have their own endpoints.
export const PROJECT_MOVES: Readonly<Record<ProjectStatus, readonly ProjectStatus[]>> = {
  PLANNED: ['ACTIVE'],
  ACTIVE: ['ON_HOLD', 'COMPLETED'],
  ON_HOLD: ['ACTIVE'],
  COMPLETED: ['ACTIVE'],
  ARCHIVED: [],
}

// `update` stands for the fields, the status and archiving; an archived project only knows `restore` and `delete`.
export interface ProjectAbilities {
  update: boolean
  restore: boolean
  manage_members: boolean
  delete: boolean
  create_task: boolean
}

export interface Project {
  id: string
  workspace_id: string
  code: string
  name: string
  description: string | null
  status: ProjectStatus
  status_before_archive: ProjectStatus | null
  created_by: string | null
  created_at: string
  updated_at: string
  abilities: ProjectAbilities
}

export const TASK_STATUSES = ['TODO', 'IN_PROGRESS', 'IN_REVIEW', 'DONE', 'CANCELLED'] as const
export type TaskStatus = (typeof TASK_STATUSES)[number]

export const TASK_PRIORITIES = ['URGENT', 'HIGH', 'MEDIUM', 'LOW'] as const
export type TaskPriority = (typeof TASK_PRIORITIES)[number]

export interface TaskLabel {
  id: string
  name: string
  color: string
}

// `update` stands for the fields, the status, the place on the board, the sprint, the assignee and the labels.
export interface TaskAbilities {
  update: boolean
  delete: boolean
}

// `due_date` is a day (YYYY-MM-DD), not a moment. `board_version` goes back with a move, so that the API can tell whether
// someone else has moved the task since. `assignee_name` is null for nobody, and for a person whose name is not known.
export interface Task {
  id: string
  project_id: string
  parent_task_id: string | null
  number: number
  code: string
  title: string
  description: string | null
  status: TaskStatus
  sprint_id: string | null
  column_id: string
  position: number
  board_version: number
  priority: TaskPriority
  due_date: string | null
  assignee_id: string | null
  assignee_name: string | null
  labels: TaskLabel[]
  created_by: string | null
  created_at: string
  updated_at: string
  abilities: TaskAbilities
}

export const MAX_COLUMNS = 20

// A column of the board: a task put in it takes its status, and several columns may share one.
export interface ProjectColumn {
  id: string
  project_id: string
  name: string
  status: TaskStatus
  position: number
  created_at: string
  updated_at: string
}

// A card of the board is a task without its description. `total` counts the cards of the column that match the filters and
// that the person may see; `tasks` holds the first of them.
export type BoardTask = Omit<Task, 'description'>

export interface BoardColumn extends ProjectColumn {
  total: number
  tasks: BoardTask[]
}

export interface Board {
  cards_per_column: number
  columns: BoardColumn[]
}

export type SprintStatus = 'PLANNED' | 'ACTIVE' | 'COMPLETED'

export interface Sprint {
  id: string
  project_id: string
  name: string
  goal: string | null
  start_date: string
  end_date: string
  status: SprintStatus
  started_at: string | null
  completed_at: string | null
  created_at: string
  updated_at: string
}

// A sprint has at most this many days, its first and last included.
export const MAX_SPRINT_DAYS = 90

// The end of one day of a sprint. A day without numbers (before the start, after the end, still to come) has null, not 0.
export interface BurndownDay {
  date: string
  total: number | null
  remaining: number | null
  ideal: number | null
}

// Counts every task of the sprint, also those the person may not see. `total` and `remaining` are the numbers of now, or of
// when the sprint was completed.
export interface Burndown {
  sprint_id: string
  timezone: string
  total: number | null
  remaining: number | null
  days: BurndownDay[]
}
