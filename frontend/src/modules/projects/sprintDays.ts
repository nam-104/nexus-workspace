import type { Sprint } from '@/modules/projects/types'

// Days as the API has them (YYYY-MM-DD). Counted in UTC, where every day has 24 hours.
const DAY = 86_400_000

export const addDays = (day: string, count: number): string => new Date(Date.parse(day) + count * DAY).toISOString().slice(0, 10)

export const daysBetween = (from: string, to: string): number => Math.round((Date.parse(to) - Date.parse(from)) / DAY)

// The day it is where the person is.
export function today(now = new Date()): string {
  const two = (part: number): string => String(part).padStart(2, '0')
  return `${now.getFullYear()}-${two(now.getMonth() + 1)}-${two(now.getDate())}`
}

// The time zone of the browser. One that does not know its own says so in ways the API refuses.
export function timezone(): string {
  const zone = new Intl.DateTimeFormat().resolvedOptions().timeZone as string | undefined
  return zone === undefined || zone === 'Etc/Unknown' ? 'UTC' : zone
}

const DEFAULT_DAYS = 14

// Two weeks for a new sprint, right behind the last one that is not completed and never in the past.
export function nextDays(sprints: readonly Sprint[], from = today()): { start: string; end: string } {
  const last = sprints.filter(({ status }) => status !== 'COMPLETED').reduce((latest, { end_date: end }) => (end > latest ? end : latest), '')
  const start = last >= from ? addDays(last, 1) : from
  return { start, end: addDays(start, DEFAULT_DAYS - 1) }
}
