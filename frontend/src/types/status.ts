// The one place that says which colour a business status gets: one status, one colour, in every module.
// BaseStatus only knows the variants; a module with its own statuses adds them here.
export type StatusVariant = 'success' | 'warning' | 'danger' | 'info' | 'neutral'

export const STATUS_VARIANT: Readonly<Record<string, StatusVariant>> = {
  ACTIVE: 'success',
  INVITED: 'info',
  OPEN: 'info',
  ACCEPTED: 'success',
  REVOKED: 'neutral',
  PENDING: 'info',
  SUSPENDED: 'warning',
  LEAVE: 'warning',
  EXPIRED: 'danger',
  BLOCKED: 'danger',
  TERMINATED: 'danger',
  INACTIVE: 'neutral',
  PLANNED: 'neutral',
  ON_HOLD: 'warning',
  COMPLETED: 'info',
  ARCHIVED: 'neutral',
  TODO: 'neutral',
  IN_PROGRESS: 'info',
  IN_REVIEW: 'warning',
  DONE: 'success',
  CANCELLED: 'neutral',
}

/** Variant for a status code; an unknown code is neutral rather than an error. */
export function statusVariant(code: string): StatusVariant {
  return STATUS_VARIANT[code] ?? 'neutral'
}
