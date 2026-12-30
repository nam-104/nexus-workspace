import { isApiError } from '@/services/http'

type Translate = (key: string) => string

// The words for what the project workspace endpoints refuse for a business reason (409 and 422). Validation of fields belongs
// to the form, and 401, a plain 403, 429, 5xx and a lost network were already announced by the shared hooks.
const KEYS: Record<string, string> = {
  workspace_code_taken: 'projectWorkspaces.errorCodeTaken',
  workspace_has_projects: 'projectWorkspaces.errorHasProjects',
  workspace_last_owner: 'projectWorkspaces.errorLastOwner',
  workspace_member_exists: 'projectWorkspaces.errorMemberExists',
  workspace_member_not_found: 'projectWorkspaces.errorMemberNotFound',
}

export function workspaceErrorMessage(error: unknown, t: Translate): string | null {
  if (!isApiError(error)) return null
  const key = KEYS[error.code]
  return key === undefined ? null : t(key)
}
