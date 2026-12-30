import type { MemberCandidate, Project, ProjectAbilities, ProjectMember, ProjectWorkspace, ProjectWorkspaceAbilities, ProjectWorkspaceMember } from '@/modules/projects/types'

const NONE: ProjectWorkspaceAbilities = { update: false, delete: false, manage_members: false, create_project: false }
export const ALL: ProjectWorkspaceAbilities = { update: true, delete: true, manage_members: true, create_project: true }

export const workspace = (overrides: Partial<ProjectWorkspace> = {}): ProjectWorkspace => ({
  id: 'w-mobile',
  code: 'MOBILE',
  name: 'Ứng dụng di động',
  description: 'Mọi dự án của ứng dụng',
  created_by: 'u-me',
  created_at: '2026-12-01T01:00:00+00:00',
  updated_at: '2026-12-01T01:00:00+00:00',
  abilities: NONE,
  ...overrides,
})

export const workspaceMember = (overrides: Partial<ProjectWorkspaceMember> = {}): ProjectWorkspaceMember => ({
  workspace_id: 'w-mobile',
  user_id: 'u-binh',
  full_name: 'Trần Thị Bình',
  role: 'MEMBER',
  status: 'ACTIVE',
  created_at: '2026-12-02T01:00:00+00:00',
  ...overrides,
})

export const CAN: ProjectAbilities = { update: true, restore: false, manage_members: true, delete: true }
export const CAN_ARCHIVED: ProjectAbilities = { update: false, restore: true, manage_members: false, delete: true }

export const projectMember = (overrides: Partial<ProjectMember> = {}): ProjectMember => ({
  project_id: 'p-app',
  user_id: 'u-binh',
  full_name: 'Trần Thị Bình',
  role: 'MEMBER',
  status: 'ACTIVE',
  created_at: '2026-12-04T01:00:00+00:00',
  ...overrides,
})

export const project = (overrides: Partial<Project> = {}): Project => ({
  id: 'p-app',
  workspace_id: 'w-mobile',
  code: 'APP',
  name: 'Ứng dụng khách hàng',
  description: null,
  status: 'ON_HOLD',
  status_before_archive: null,
  created_by: 'u-me',
  created_at: '2026-12-03T01:00:00+00:00',
  updated_at: '2026-12-03T01:00:00+00:00',
  abilities: { update: false, restore: false, manage_members: false, delete: false },
  ...overrides,
})

export const candidate = (id: string, full_name: string): MemberCandidate => ({ id, full_name })

export const paged = <T>(data: T[], meta: Partial<{ current_page: number; per_page: number; total: number }> = {}) => ({
  data,
  meta: { current_page: 1, per_page: 20, total: data.length, ...meta },
})
