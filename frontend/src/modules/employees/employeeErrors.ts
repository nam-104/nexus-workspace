import { isApiError } from '@/services/http'

type Translate = (key: string) => string

// The words for what the employee endpoints refuse for a business reason (409 and 422). Validation of fields belongs to the
// form, and 401, a plain 403, 429, 5xx and a lost network were already announced by the shared hooks.
const KEYS: Record<string, string> = {
  employee_code_taken: 'employees.errorCodeTaken',
  employee_email_taken: 'employees.errorEmailTaken',
  national_id_taken: 'employees.errorNationalIdTaken',
  department_not_found: 'employees.errorDepartmentGone',
  position_not_found: 'employees.errorPositionGone',
  owner_cannot_be_offboarded: 'employees.errorOwnerCannotLeave',
  employee_status_conflict: 'employees.errorStatusConflict',
  employee_linked_to_member: 'employees.errorLinkedToMember',
  import_in_progress: 'employees.importInProgress',
  csv_too_large: 'employees.importTooLarge',
  csv_too_many_rows: 'employees.importTooManyRows',
  csv_not_utf8: 'employees.importNotUtf8',
  csv_binary: 'employees.importBinary',
  csv_empty: 'employees.importEmpty',
  csv_no_rows: 'employees.importNoRows',
  csv_bad_header: 'employees.importBadHeader',
}

export function employeeErrorMessage(error: unknown, t: Translate): string | null {
  if (!isApiError(error)) return null
  const key = KEYS[error.code]
  return key === undefined ? null : t(key)
}

// The fields a 403 `forbidden` names in `details.fields` (the confidential fields the person may not write); empty for a plain 403.
export function refusedFields(error: unknown): string[] {
  if (!isApiError(error) || error.status !== 403) return []
  const fields = error.details.fields
  return Array.isArray(fields) ? fields.filter((field): field is string => typeof field === 'string') : []
}
