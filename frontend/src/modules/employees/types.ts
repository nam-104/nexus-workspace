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

// An import of employees (POST /employees/imports, GET /employees/imports/{id}). The request names the mode in lower case; the answer
// names it in capitals.
export type ImportMode = 'dry_run' | 'commit'
export type ImportStatus = 'PENDING' | 'RUNNING' | 'SUCCEEDED' | 'FAILED'

// What is wrong: the row of the file (the header is row 1; 0 means the file as a whole), the column, and a code. A value of the
// file is never in it.
export interface ImportRowError {
  row: number
  column: string | null
  code: string
}

export interface ImportJob {
  id: string
  mode: 'DRY_RUN' | 'COMMIT'
  status: ImportStatus
  total_rows: number | null
  created_count: number
  error_count: number
  errors: ImportRowError[]
  started_at: string | null
  finished_at: string | null
  created_at: string
}
