import { isApiError } from '@/services/http'

type Translate = (key: string) => string

// What the invitation endpoints refuse for a business reason. Validation (422 `validation_failed`) goes to the fields, and
// role_exceeds_your_permissions names its permissions, which memberErrors and missingPermissions of the authorization module read.
const SEND_KEYS: Record<string, string> = {
  already_member: 'invitations.errorAlreadyMember',
  invitation_exists: 'invitations.errorExists',
  invitation_limit_reached: 'invitations.errorLimit',
  invitation_not_possible: 'invitations.errorNotPossible',
  role_owner_only: 'members.errorOwnerOnly',
  owner_role_not_assignable: 'members.errorOwnerRole',
  invitation_not_open: 'invitations.errorNotOpen',
  not_found: 'invitations.errorGone',
  too_many_requests: 'invitations.errorThrottled',
}

// What the person who was invited is told when the invitation is refused: a wrong token (all of them answer the same 404) and the
// two 422 that depend on who they are. A 429 is announced by the shared hook with the wait.
const ACCEPT_KEYS: Record<string, string> = {
  not_found: 'accept.invalid',
  invitation_wrong_account: 'accept.wrongAccount',
  invitation_password_not_needed: 'accept.passwordNotNeeded',
  invitation_not_possible: 'accept.notPossible',
}

function lookup(table: Record<string, string>, error: unknown, t: Translate): string | null {
  if (!isApiError(error)) return null
  const key = table[error.code]
  return key === undefined ? null : t(key)
}

export const invitationErrorMessage = (error: unknown, t: Translate): string | null => lookup(SEND_KEYS, error, t)
export const acceptErrorMessage = (error: unknown, t: Translate): string | null => lookup(ACCEPT_KEYS, error, t)
