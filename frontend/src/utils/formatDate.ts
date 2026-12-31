// How a date from the API (UTC, ISO 8601) is shown to a person: in their own time zone, in Vietnamese. The API never sends
// a formatted date (docs/architecture/api-conventions.md); formatting is the screen's job.
const DATE = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'medium' })
const DATE_TIME = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'medium', timeStyle: 'short' })

const DAY = new Intl.DateTimeFormat('vi-VN', { dateStyle: 'medium', timeZone: 'UTC' })

function parse(iso: string): Date | null {
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? null : date
}

// An unreadable value is shown as it came rather than as "Invalid Date".
export function formatDate(iso: string): string {
  const date = parse(iso)
  return date === null ? iso : DATE.format(date)
}

export function formatDateTime(iso: string): string {
  const date = parse(iso)
  return date === null ? iso : DATE_TIME.format(date)
}

// A day of the API (YYYY-MM-DD) is the same day everywhere, whatever the time zone of the person.
export function formatDay(day: string): string {
  const date = parse(day)
  return date === null ? day : DAY.format(date)
}
