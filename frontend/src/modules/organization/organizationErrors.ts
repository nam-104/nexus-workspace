import { isApiError } from '@/services/http'

type Translate = (key: string) => string

// The words for what the department and position endpoints refuse for a business reason (409, 422 and 404). Validation of
// fields belongs to the form, and 401, 403, 429, 5xx and a lost network were already announced by the shared hooks.
const KEYS: Record<string, string> = {
  department_code_taken: 'organization.errorDepartmentCodeTaken',
  department_cycle: 'organization.errorDepartmentCycle',
  department_has_children: 'organization.errorDepartmentHasChildren',
  department_has_employees: 'organization.errorDepartmentHasEmployees',
  department_parent_not_found: 'organization.errorDepartmentParentGone',
  position_code_taken: 'organization.errorPositionCodeTaken',
  position_in_use: 'organization.errorPositionInUse',
}

export function organizationErrorMessage(error: unknown, t: Translate): string | null {
  if (!isApiError(error)) return null
  const key = KEYS[error.code]
  return key === undefined ? null : t(key)
}

// A department code: capital letters and digits, then "_" or "-" too (StoreDepartmentRequest). A position code follows the same rule.
export const ORGANIZATION_CODE_PATTERN = /^[A-Z0-9][A-Z0-9_-]{0,49}$/
