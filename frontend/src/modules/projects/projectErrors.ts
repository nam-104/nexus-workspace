import { isApiError } from '@/services/http'

type Translate = (key: string) => string

// The words for what the project workspace and project endpoints refuse for a business reason (409 and 422). Validation of
// fields belongs to the forms, and 401, a plain 403, 429, 5xx and a lost network were already announced by the shared hooks.
const KEYS: Record<string, string> = {
  workspace_code_taken: 'projectWorkspaces.errorCodeTaken',
  workspace_has_projects: 'projectWorkspaces.errorHasProjects',
  workspace_last_owner: 'projectWorkspaces.errorLastOwner',
  workspace_member_exists: 'projectWorkspaces.errorMemberExists',
  workspace_member_not_found: 'projectWorkspaces.errorMemberNotFound',
  workspace_not_found: 'projects.errorWorkspaceNotFound',
  project_code_taken: 'projects.errorCodeTaken',
  project_archived: 'projects.errorArchived',
  project_not_archived: 'projects.errorNotArchived',
  project_status_invalid: 'projects.errorStatusInvalid',
  project_member_exists: 'projects.errorMemberExists',
  project_member_not_in_workspace: 'projects.errorMemberNotInWorkspace',
  task_move_conflict: 'tasks.errorMoveConflict',
  task_anchor_invalid: 'tasks.errorMoveConflict',
  task_column_invalid: 'tasks.errorColumnGone',
  task_sprint_invalid: 'tasks.errorSprintGone',
  sprint_completed: 'tasks.errorSprintCompleted',
}

export function projectErrorMessage(error: unknown, t: Translate): string | null {
  if (!isApiError(error)) return null
  const key = KEYS[error.code]
  return key === undefined ? null : t(key)
}
