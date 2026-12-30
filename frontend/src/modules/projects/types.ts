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
