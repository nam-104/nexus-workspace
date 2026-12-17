import type { Employee } from '@/modules/employees/types'

export const employee = (overrides: Partial<Employee> = {}): Employee => ({
  id: 'e-an',
  employee_code: 'E-0001',
  full_name: 'Nguyễn Văn An',
  email: 'an@example.test',
  phone: null,
  status: 'ACTIVE',
  department_id: 'd-sales',
  position_id: 'p-dev',
  joined_date: '2025-03-01',
  created_at: '2026-11-04T01:00:00+00:00',
  ...overrides,
})

export const pagedEmployees = (data: Employee[], meta: Partial<{ current_page: number; per_page: number; total: number }> = {}) => ({
  data,
  meta: { current_page: 1, per_page: 20, total: data.length, ...meta },
})
