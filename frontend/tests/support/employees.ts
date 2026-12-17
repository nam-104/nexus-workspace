import type { Employee, EmployeeDetail } from '@/modules/employees/types'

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

// What GET /employees/{id} answers with for a person who may see every confidential group.
export const detail = (overrides: Partial<EmployeeDetail> = {}): EmployeeDetail => ({
  ...employee(),
  phone: '0901234567',
  salary: { amount: 15000000, currency: 'VND' },
  contract: { type: 'PERMANENT', start_date: '2025-03-01', end_date: null },
  national_id: '079201003456',
  date_of_birth: '1995-04-17',
  address: '12 Nguyen Hue, Ho Chi Minh City',
  bank_account: '9704221234567890',
  ...overrides,
})

export const pagedEmployees = (data: Employee[], meta: Partial<{ current_page: number; per_page: number; total: number }> = {}) => ({
  data,
  meta: { current_page: 1, per_page: 20, total: data.length, ...meta },
})

export const EVERY_GROUP = ['employee.salary.view', 'employee.salary.update', 'employee.contract.view', 'employee.contract.update', 'employee.personal_data.view', 'employee.personal_data.update']
