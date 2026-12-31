import type { Board, BoardTask, MemberCandidate, Project, ProjectAbilities, ProjectColumn, ProjectMember, ProjectWorkspace, ProjectWorkspaceAbilities, ProjectWorkspaceMember, Sprint, Task } from '@/modules/projects/types'

// The filters only take real ids, so the sprints have one.
export const SPRINT_3 = '0198a1c2-0000-7000-8000-0000000000b3'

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

export const CAN: ProjectAbilities = { update: true, restore: false, manage_members: true, delete: true, create_task: true }
export const CAN_ARCHIVED: ProjectAbilities = { update: false, restore: true, manage_members: false, delete: true, create_task: false }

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
  abilities: { update: false, restore: false, manage_members: false, delete: false, create_task: false },
  ...overrides,
})

export const candidate = (id: string, full_name: string): MemberCandidate => ({ id, full_name })

export const paged = <T>(data: T[], meta: Partial<{ current_page: number; per_page: number; total: number }> = {}) => ({
  data,
  meta: { current_page: 1, per_page: 20, total: data.length, ...meta },
})

export const task = (overrides: Partial<Task> = {}): Task => ({
  id: 't-7',
  project_id: 'p-app',
  parent_task_id: null,
  number: 7,
  code: 'APP-7',
  title: 'Thanh toán khi nhận hàng',
  description: null,
  status: 'IN_REVIEW',
  sprint_id: SPRINT_3,
  column_id: 'c-review',
  position: 1024,
  board_version: 4,
  priority: 'HIGH',
  due_date: '2027-01-04',
  assignee_id: 'u-binh',
  assignee_name: 'Trần Thị Bình',
  labels: [],
  created_by: 'u-me',
  created_at: '2026-12-05T01:00:00+00:00',
  updated_at: '2026-12-05T01:00:00+00:00',
  abilities: { update: true, delete: true },
  ...overrides,
})

export const sprint = (overrides: Partial<Sprint> = {}): Sprint => ({
  id: SPRINT_3,
  project_id: 'p-app',
  name: 'Sprint 3',
  goal: null,
  start_date: '2026-12-28',
  end_date: '2027-01-10',
  status: 'ACTIVE',
  started_at: '2026-12-28T01:00:00+00:00',
  completed_at: null,
  created_at: '2026-12-20T01:00:00+00:00',
  updated_at: '2026-12-28T01:00:00+00:00',
  ...overrides,
})

export const column = (id: string, name: string, status: ProjectColumn['status'], position: number): ProjectColumn => ({ id, project_id: 'p-app', name, status, position, created_at: '2026-12-03T01:00:00+00:00', updated_at: '2026-12-03T01:00:00+00:00' })

const card = (id: string, overrides: Partial<Task>): BoardTask => {
  const made: Partial<Task> = task({ id, code: id.toUpperCase().replace('T-', 'APP-'), ...overrides })
  delete made.description
  return made as BoardTask
}

// Three columns; the last one has more cards (9) than were read (1).
export const board = (overrides: Partial<Task> = {}): Board => ({
  cards_per_column: 1,
  columns: [
    { ...column('c-todo', 'Cần làm', 'TODO', 1), total: 2, tasks: [card('t-1', { column_id: 'c-todo', status: 'TODO', title: 'Đăng nhập', ...overrides }), card('t-3', { column_id: 'c-todo', status: 'TODO', ...overrides })] },
    { ...column('c-review', 'Chờ duyệt', 'IN_REVIEW', 2), total: 1, tasks: [card('t-7', overrides)] },
    { ...column('c-done', 'Hoàn thành', 'DONE', 3), total: 9, tasks: [card('t-9', { column_id: 'c-done', status: 'DONE', ...overrides })] },
  ],
})
