import type { Member } from '@/modules/members/types'

export const member = (overrides: Partial<Member> = {}): Member => ({
  id: 'u-hr',
  full_name: 'Lê Thị Hoa',
  email: 'hoa@acme.test',
  membership_status: 'ACTIVE',
  suspension_reason: null,
  is_owner: false,
  employee_id: null,
  roles: [{ id: 'r1', name: 'Quản lý nhân sự', code: 'hr_manager' }],
  joined_at: '2026-11-04T01:00:00+00:00',
  ...overrides,
})

export const OWNER_MEMBER = member({ id: 'u-owner', full_name: 'Trần Văn Chủ', email: 'chu@acme.test', is_owner: true, roles: [{ id: 'r-owner', name: 'Chủ sở hữu', code: 'owner' }] })
export const ME = member({ id: 'u-me', full_name: 'Nguyễn Văn Tôi', email: 'toi@acme.test', roles: [{ id: 'r-admin', name: 'Quản trị', code: 'admin' }] })
export const SUSPENDED_MEMBER = member({ id: 'u-sus', full_name: 'Phạm Tạm Khoá', email: 'khoa@acme.test', membership_status: 'SUSPENDED', suspension_reason: null, roles: [] })
