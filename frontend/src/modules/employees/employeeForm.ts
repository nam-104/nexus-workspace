import type { ConfidentialGroup, EmployeeBody, EmployeeDetail } from '@/modules/employees/types'

// The form of an employee as text boxes hold it: every value is a string, an empty one meaning "nothing". What goes to the API
// (EmployeeBody) is worked out from it here, so the rules for "what changed" and "what may be sent" live in one place.
export interface EmployeeFormValues {
  employee_code: string
  full_name: string
  email: string
  phone: string
  joined_date: string
  department_id: string
  position_id: string
  salary_amount: string
  salary_currency: string
  contract_type: string
  contract_start_date: string
  contract_end_date: string
  national_id: string
  date_of_birth: string
  address: string
  bank_account: string
}

export type FormErrors = Partial<Record<keyof EmployeeFormValues, string>>

// The groups the person may write (`employee.<group>.update`): a group outside it is not shown and never sent.
export type WritableGroups = Readonly<Record<ConfidentialGroup, boolean>>

export const DEFAULT_CURRENCY = 'VND'

export const emptyForm = (): EmployeeFormValues => ({
  employee_code: '',
  full_name: '',
  email: '',
  phone: '',
  joined_date: '',
  department_id: '',
  position_id: '',
  salary_amount: '',
  salary_currency: DEFAULT_CURRENCY,
  contract_type: '',
  contract_start_date: '',
  contract_end_date: '',
  national_id: '',
  date_of_birth: '',
  address: '',
  bank_account: '',
})

// A confidential field the person may not see is absent from the answer: its box starts empty (and is only sent once typed in).
export function formFromEmployee(employee: EmployeeDetail): EmployeeFormValues {
  return {
    employee_code: employee.employee_code,
    full_name: employee.full_name,
    email: employee.email ?? '',
    phone: employee.phone ?? '',
    joined_date: employee.joined_date ?? '',
    department_id: employee.department_id ?? '',
    position_id: employee.position_id ?? '',
    salary_amount: employee.salary == null ? '' : String(employee.salary.amount),
    salary_currency: employee.salary?.currency ?? DEFAULT_CURRENCY,
    contract_type: employee.contract?.type ?? '',
    contract_start_date: employee.contract?.start_date ?? '',
    contract_end_date: employee.contract?.end_date ?? '',
    national_id: employee.national_id ?? '',
    date_of_birth: employee.date_of_birth ?? '',
    address: employee.address ?? '',
    bank_account: employee.bank_account ?? '',
  }
}

const SIMPLE_FIELDS = ['employee_code', 'full_name', 'email', 'phone', 'joined_date', 'department_id', 'position_id'] as const
const PERSONAL_FIELDS = ['national_id', 'date_of_birth', 'address', 'bank_account'] as const
const orNull = (value: string): string | null => (value.trim() === '' ? null : value.trim())

const hasSalary = (values: EmployeeFormValues): boolean => values.salary_amount.trim() !== ''
const hasContract = (values: EmployeeFormValues): boolean => values.contract_type.trim() !== '' || values.contract_start_date !== '' || values.contract_end_date !== ''

function salaryOf(values: EmployeeFormValues): EmployeeBody[string] {
  if (!hasSalary(values)) return null
  return { amount: Number(values.salary_amount.trim()), currency: values.salary_currency.trim().toUpperCase() || DEFAULT_CURRENCY }
}

function contractOf(values: EmployeeFormValues): EmployeeBody[string] {
  if (!hasContract(values)) return null
  return { type: values.contract_type.trim(), start_date: values.contract_start_date, end_date: orNull(values.contract_end_date) }
}

const sameSalary = (a: EmployeeFormValues, b: EmployeeFormValues): boolean =>
  a.salary_amount.trim() === b.salary_amount.trim() && (!hasSalary(a) || a.salary_currency.trim().toUpperCase() === b.salary_currency.trim().toUpperCase())

const sameContract = (a: EmployeeFormValues, b: EmployeeFormValues): boolean =>
  a.contract_type.trim() === b.contract_type.trim() && a.contract_start_date === b.contract_start_date && a.contract_end_date === b.contract_end_date

// The body of a create. An empty optional box is left out (not sent as null), and a confidential group the person may not write is
// never in it, because the key alone, with any value, is refused (403 `forbidden`).
export function createBody(values: EmployeeFormValues, groups: WritableGroups): EmployeeBody {
  const body: EmployeeBody = {}
  for (const field of SIMPLE_FIELDS) {
    const value = orNull(values[field])
    if (value !== null) body[field] = value
  }
  if (groups.salary && hasSalary(values)) body.salary = salaryOf(values)
  if (groups.contract && hasContract(values)) body.contract = contractOf(values)
  if (groups.personal_data) {
    for (const field of PERSONAL_FIELDS) {
      const value = orNull(values[field])
      if (value !== null) body[field] = value
    }
  }
  return body
}

// The body of a change: only what is not what the form started with. A box emptied is `null` (the endpoint clears the field); the
// three required boxes are checked (validateForm) before this is called, so none of them goes out empty. A group the person may not write is never in it.
export function changesBody(initial: EmployeeFormValues, values: EmployeeFormValues, groups: WritableGroups): EmployeeBody {
  const body: EmployeeBody = {}
  for (const field of SIMPLE_FIELDS) {
    if (orNull(values[field]) === orNull(initial[field])) continue
    body[field] = orNull(values[field])
  }
  if (groups.salary && !sameSalary(initial, values)) body.salary = salaryOf(values)
  if (groups.contract && !sameContract(initial, values)) body.contract = contractOf(values)
  if (groups.personal_data) {
    for (const field of PERSONAL_FIELDS) {
      if (orNull(values[field]) !== orNull(initial[field])) body[field] = orNull(values[field])
    }
  }
  return body
}

const CODE_PATTERN = /^[A-Za-z0-9][A-Za-z0-9._-]{0,49}$/
const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/
const DATE_PATTERN = /^\d{4}-\d{2}-\d{2}$/
const CURRENCY_PATTERN = /^[A-Z]{3}$/

// The checks the server would also make, said before the request so a typing slip does not cost a round trip. The server stays
// the judge: a 422 it sends is shown against the same boxes. The messages are locale keys.
export function validateForm(values: EmployeeFormValues, groups: WritableGroups, today: string): FormErrors {
  const errors: FormErrors = {}
  const required = (field: 'employee_code' | 'full_name' | 'email'): boolean => {
    if (values[field].trim() !== '') return false
    errors[field] = 'employees.errorRequired'
    return true
  }
  if (!required('employee_code') && !CODE_PATTERN.test(values.employee_code.trim())) errors.employee_code = 'employees.errorCodeInvalid'
  if (!required('full_name') && values.full_name.trim().length > 255) errors.full_name = 'employees.errorNameTooLong'
  if (!required('email') && !EMAIL_PATTERN.test(values.email.trim())) errors.email = 'employees.errorEmailInvalid'
  if (values.phone.trim().length > 50) errors.phone = 'employees.errorPhoneTooLong'
  if (values.joined_date !== '' && !DATE_PATTERN.test(values.joined_date)) errors.joined_date = 'employees.errorDateInvalid'

  if (groups.salary && hasSalary(values)) {
    if (!/^\d{1,15}$/.test(values.salary_amount.trim())) errors.salary_amount = 'employees.errorAmountInvalid'
    if (!CURRENCY_PATTERN.test(values.salary_currency.trim().toUpperCase())) errors.salary_currency = 'employees.errorCurrencyInvalid'
  }

  if (groups.contract && hasContract(values)) {
    const type = values.contract_type.trim()
    if (type === '') errors.contract_type = 'employees.errorRequired'
    else if (type.length > 50) errors.contract_type = 'employees.errorContractTypeTooLong'
    if (values.contract_start_date === '') errors.contract_start_date = 'employees.errorRequired'
    else if (!DATE_PATTERN.test(values.contract_start_date)) errors.contract_start_date = 'employees.errorDateInvalid'
    if (values.contract_end_date !== '') {
      if (!DATE_PATTERN.test(values.contract_end_date)) errors.contract_end_date = 'employees.errorDateInvalid'
      else if (values.contract_start_date !== '' && values.contract_end_date < values.contract_start_date) errors.contract_end_date = 'employees.errorEndBeforeStart'
    }
  }

  if (groups.personal_data) {
    const nationalId = values.national_id.replace(/[\s.-]/g, '')
    if (values.national_id.trim() !== '' && !/^(\d{9}|\d{12})$/.test(nationalId)) errors.national_id = 'employees.errorNationalIdInvalid'
    if (values.date_of_birth !== '') {
      if (!DATE_PATTERN.test(values.date_of_birth)) errors.date_of_birth = 'employees.errorDateInvalid'
      else if (values.date_of_birth >= today) errors.date_of_birth = 'employees.errorBirthInFuture'
    }
    if (values.address.trim().length > 500) errors.address = 'employees.errorAddressTooLong'
    if (values.bank_account.trim().length > 50) errors.bank_account = 'employees.errorBankAccountTooLong'
  }

  return errors
}
