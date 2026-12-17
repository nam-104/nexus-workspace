// The shapes the employee endpoints answer with (docs/architecture/api-conventions.md; Scribe group Employees).
export const EMPLOYEE_STATUSES = ['ACTIVE', 'LEAVE', 'TERMINATED'] as const
export type EmployeeStatus = (typeof EMPLOYEE_STATUSES)[number]

// One row of GET /employees. The confidential fields (salary, contract, national id, date of birth, address, bank account)
// are in the answer only for a person who holds their permission, so none of them is read from a list row here.
export interface Employee {
  id: string
  employee_code: string
  full_name: string
  email: string | null
  phone: string | null
  status: EmployeeStatus
  department_id: string | null
  position_id: string | null
  joined_date: string | null
  created_at: string
}
