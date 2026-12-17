import { isApiError } from '@/services/http'

type Translate = (key: string) => string

// The words for what the team endpoints refuse for a business reason (409 and 422). Validation of fields belongs to the form,
// and 401, a plain 403, 429, 5xx and a lost network were already announced by the shared hooks.
const KEYS: Record<string, string> = {
  team_name_taken: 'teams.errorNameTaken',
  team_department_not_found: 'teams.errorDepartmentGone',
  team_has_members: 'teams.errorHasMembers',
  team_member_exists: 'teams.errorMemberExists',
  team_employee_not_found: 'teams.errorEmployeeGone',
}

export function teamErrorMessage(error: unknown, t: Translate): string | null {
  if (!isApiError(error)) return null
  const key = KEYS[error.code]
  return key === undefined ? null : t(key)
}
