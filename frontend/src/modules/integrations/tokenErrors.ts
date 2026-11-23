import { isApiError } from '@/services/http'

type Translate = (key: string) => string

// What the token endpoints refuse for a business reason. Validation (422) belongs to the form, a 403 for a missing
// permission and server trouble were already announced by the hooks.
const KEYS: Record<string, string> = {
  integration_token_limit_reached: 'integrationTokens.errorLimit',
}

export function tokenErrorMessage(error: unknown, t: Translate): string | null {
  if (!isApiError(error)) return null
  const key = KEYS[error.code]
  return key === undefined ? null : t(key)
}
