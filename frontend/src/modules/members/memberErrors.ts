import { isApiError } from '@/services/http'

type Translate = (key: string) => string

// What the member endpoints refuse for a business reason: PUT /members/{user}/roles, POST suspend and reactivate, and PUT or DELETE of the employee link. The roles it names that the person lacks (role_exceeds_your_permissions)
// are read by missingPermissions of the authorization module; validation and server trouble are not here (see roleErrors).
const KEYS: Record<string, string> = {
  own_roles: 'members.errorOwnRoles',
  role_owner_only: 'members.errorOwnerOnly',
  role_exceeds_your_permissions: 'members.errorExceeds',
  owner_role_not_assignable: 'members.errorOwnerRole',
  not_found: 'members.errorGone',
  owner_cannot_be_suspended: 'members.errorOwnerSuspend',
  cannot_suspend_yourself: 'members.errorSelfSuspend',
  member_not_active: 'members.errorNotActive',
  member_already_suspended: 'members.errorAlreadySuspended',
  member_not_suspended: 'members.errorNotSuspended',
  member_employee_terminated: 'members.errorEmployeeTerminated',
  member_already_linked: 'members.errorAlreadyLinked',
  member_not_linked: 'members.errorNotLinked',
  employee_already_linked: 'members.errorEmployeeLinked',
  employee_not_found: 'members.errorEmployeeGone',
  employee_terminated: 'members.errorEmployeeLeft',
}

export function memberErrorMessage(error: unknown, t: Translate): string | null {
  if (!isApiError(error)) return null
  const key = KEYS[error.code]
  return key === undefined ? null : t(key)
}
