import type { PermissionInfo, Role } from '@/modules/authorization/types'

// A small catalog with every kind of entry: on/off and scoped, in three groups.
export const CATALOG: PermissionInfo[] = [
  { code: 'employee.view', module: 'employee', description: 'View employee records', scoped: true, allowed_scopes: ['OWN', 'DEPARTMENT', 'TENANT'] },
  { code: 'employee.salary.view', module: 'employee', description: 'View salary', scoped: true, allowed_scopes: ['OWN', 'DEPARTMENT', 'TENANT'] },
  { code: 'member.view', module: 'member', description: 'List the members of the workspace', scoped: false, allowed_scopes: ['TENANT'] },
  { code: 'role.view', module: 'role', description: 'List roles and their permissions', scoped: false, allowed_scopes: ['TENANT'] },
  { code: 'role.update', module: 'role', description: 'Change the name or the permissions of a role', scoped: false, allowed_scopes: ['TENANT'] },
]

export const role = (overrides: Partial<Role> = {}): Role => ({
  id: 'r1',
  name: 'Quản lý nhân sự',
  code: 'hr_manager',
  is_system: false,
  editable: true,
  permissions: [
    { code: 'employee.view', data_scope: 'DEPARTMENT' },
    { code: 'member.view', data_scope: 'TENANT' },
  ],
  created_at: '2026-11-04T01:00:00+00:00',
  updated_at: '2026-11-05T02:30:00+00:00',
  ...overrides,
})

export const OWNER_ROLE = role({
  id: 'r-owner',
  name: 'Chủ sở hữu',
  code: 'owner',
  is_system: true,
  editable: false,
  permissions: CATALOG.map((entry) => ({ code: entry.code, data_scope: 'TENANT' as const })),
})

export const ADMIN_ROLE = role({ id: 'r-admin', name: 'Quản trị', code: 'admin', is_system: true })

export const page = <T>(data: T[], overrides: Partial<{ current_page: number; per_page: number; total: number }> = {}) => ({
  data,
  meta: { current_page: 1, per_page: 20, total: data.length, ...overrides },
})
