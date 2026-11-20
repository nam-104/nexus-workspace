import { isApiError } from '@/services/http'

type Translate = (key: string) => string

// The words for what the role endpoints refuse for a business reason (409 and 403). Anything else (validation, server
// trouble, a lost network) is not here: validation belongs to the form, the rest was already announced by the hooks.
const KEYS: Record<string, string> = {
  role_code_taken: 'roles.errorCodeTaken',
  role_limit_reached: 'roles.errorLimit',
  role_in_use: 'roles.errorInUse',
  system_role_protected: 'roles.errorSystemProtected',
  role_owner_only: 'roles.errorOwnerOnly',
  role_held_by_you: 'roles.errorHeldByYou',
  role_exceeds_your_permissions: 'roles.errorExceeds',
}

export function roleErrorMessage(error: unknown, t: Translate): string | null {
  if (!isApiError(error)) return null
  const key = KEYS[error.code]
  return key === undefined ? null : t(key)
}

// The permission codes a change was missing (role_exceeds_your_permissions), as the server listed them.
export function missingPermissions(error: unknown): string[] {
  if (!isApiError(error, 'role_exceeds_your_permissions')) return []
  const list = error.details.permissions
  return Array.isArray(list) ? list.filter((item): item is string => typeof item === 'string') : []
}

// A code for a role, proposed from its name: lower case, no accents, letters and digits joined by "_".
export function proposeCode(name: string): string {
  return name
    .normalize('NFD')
    .replace(/\p{M}/gu, '')
    .replace(/đ/gi, 'd')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .slice(0, 50)
    .replace(/_+$/g, '')
}

export const ROLE_CODE_PATTERN = /^[a-z][a-z0-9_]{1,49}$/
