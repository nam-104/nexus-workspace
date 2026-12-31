import { isApiError } from '@/services/http'
import { formatDay } from '@/utils/formatDate'

type Translate = (key: string, values?: Record<string, unknown>) => string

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
  project_column_name_taken: 'board.errorNameTaken',
  project_column_limit: 'board.errorLimit',
  project_columns_changed: 'board.errorColumnsChanged',
  project_column_not_empty: 'board.errorColumnsChanged',
  project_column_last_of_status: 'board.errorLastOfStatus',
  project_column_target_invalid: 'board.errorColumnsChanged',
  task_move_conflict: 'tasks.errorMoveConflict',
  task_anchor_invalid: 'tasks.errorMoveConflict',
  task_column_invalid: 'tasks.errorColumnGone',
  task_sprint_invalid: 'tasks.errorSprintGone',
  sprint_completed: 'tasks.errorSprintCompleted',
}

// What the sprint endpoints refuse, in the words of the sprint screens (sprint_completed reads differently for a task).
const SPRINT_KEYS: Record<string, string> = {
  sprint_already_active: 'sprints.errorAlreadyActive',
  sprint_not_planned: 'sprints.errorNotPlanned',
  sprint_not_active: 'sprints.errorNotActive',
  sprint_start_date_locked: 'sprints.errorStartLocked',
  sprint_completed: 'sprints.errorCompleted',
  sprint_dates_invalid: 'sprints.errorDatesInvalid',
  sprint_target_invalid: 'sprints.errorTargetInvalid',
}

export function projectErrorMessage(error: unknown, t: Translate): string | null {
  if (!isApiError(error)) return null
  const key = KEYS[error.code]
  return key === undefined ? null : t(key)
}

// The same for one task: it may also be gone. Null when the shared hooks have announced the failure already.
export function taskErrorMessage(error: unknown, code: string, t: Translate): string | null {
  if (!isApiError(error)) return null
  if (error.status === 404) return t('tasks.gone', { code })
  return projectErrorMessage(error, t) ?? (error.status === 409 || error.status === 422 ? t('projects.errorGeneric') : null)
}

// The same for a sprint. `names` finds the sprint that has the days already; one made a moment ago may not be in it yet.
export function sprintErrorMessage(error: unknown, names: ReadonlyMap<string, string>, t: Translate): string | null {
  if (!isApiError(error)) return null
  if (error.code === 'sprint_dates_overlap') {
    const { sprint_id: id, start_date: start, end_date: end } = error.details
    if (typeof start !== 'string' || typeof end !== 'string') return t('sprints.errorOverlap')
    const days = { start: formatDay(start), end: formatDay(end) }
    const name = names.get(String(id))
    return name === undefined ? t('sprints.errorOverlapDays', days) : t('sprints.errorOverlapWith', { name, ...days })
  }
  const key = SPRINT_KEYS[error.code]
  if (key !== undefined) return t(key)
  return projectErrorMessage(error, t) ?? (error.status === 409 || (error.status === 422 && Object.keys(error.fields).length === 0) ? t('projects.errorGeneric') : null)
}
