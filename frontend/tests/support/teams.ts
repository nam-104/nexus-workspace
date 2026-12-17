import type { Team, TeamMember } from '@/modules/teams/types'

export const team = (overrides: Partial<Team> = {}): Team => ({ id: 't-be', department_id: 'd-sales', name: 'Backend', created_at: '2026-11-04T01:00:00+00:00', ...overrides })

export const member = (overrides: Partial<TeamMember> = {}): TeamMember => ({ team_id: 't-be', employee_id: 'e-an', created_at: '2026-11-05T01:00:00+00:00', ...overrides })

const paged = <T>(data: T[], meta: Partial<{ current_page: number; per_page: number; total: number }> = {}) => ({
  data,
  meta: { current_page: 1, per_page: 20, total: data.length, ...meta },
})

export const pagedTeams = (data: Team[], meta: Partial<{ current_page: number; per_page: number; total: number }> = {}) => paged(data, meta)
export const pagedMembers = (data: TeamMember[], meta: Partial<{ current_page: number; per_page: number; total: number }> = {}) => paged(data, meta)
