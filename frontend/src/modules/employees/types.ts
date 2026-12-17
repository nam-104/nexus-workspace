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

// `amount` is a whole number of the smallest unit of the currency (ISO 4217, capitals).
export interface EmployeeSalary {
  amount: number
  currency: string
}

export interface EmployeeContract {
  type: string
  start_date: string
  end_date: string | null
}

// GET /employees/{id}, and what a create, a change and a status change answer with. Each confidential field is absent, not
// null, for a person who may not see it: absent means "not allowed", null means "nothing recorded".
export interface EmployeeDetail extends Employee {
  salary?: EmployeeSalary | null
  contract?: EmployeeContract | null
  national_id?: string | null
  date_of_birth?: string | null
  address?: string | null
  bank_account?: string | null
}

// The three groups of confidential fields, each behind its own permission pair (`employee.<group>.view` / `.update`).
export const CONFIDENTIAL_GROUPS = ['salary', 'contract', 'personal_data'] as const
export type ConfidentialGroup = (typeof CONFIDENTIAL_GROUPS)[number]

export const CONFIDENTIAL_FIELDS: Readonly<Record<ConfidentialGroup, readonly ('salary' | 'contract' | 'national_id' | 'date_of_birth' | 'address' | 'bank_account')[]>> = {
  salary: ['salary'],
  contract: ['contract'],
  personal_data: ['national_id', 'date_of_birth', 'address', 'bank_account'],
}

// A body for POST /employees (and, with only the changed fields, PATCH /employees/{id}). A confidential key in it needs its
// `.update` permission whatever its value, so a group the person may not write is never put in.
export type EmployeeBody = Record<string, string | number | null | EmployeeSalary | EmployeeContract>
