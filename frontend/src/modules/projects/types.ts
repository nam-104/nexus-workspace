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

// `status` is that of the person's membership of the tenant: one who is not ACTIVE holds nothing here until they are again.
export interface ProjectWorkspaceMember {
  workspace_id: string
  user_id: string
  full_name: string | null
  role: WorkspaceRole
  status: string
  created_at: string
}

// Someone who can be put in a workspace: the API gives the name and nothing else, on purpose.
export interface MemberCandidate {
  id: string
  full_name: string
}

export type ProjectStatus = 'PLANNED' | 'ACTIVE' | 'ON_HOLD' | 'COMPLETED' | 'ARCHIVED'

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
  abilities: { update: boolean; restore: boolean; manage_members: boolean; delete: boolean }
}
