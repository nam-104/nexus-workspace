import { daysBetween } from '@/modules/projects/sprintDays'
import { MAX_SPRINT_DAYS } from '@/modules/projects/types'

// What the API asks of the code, name and description of a project workspace and of a project alike. Each answers the key of
// the words to show (in the texts of either), or null when the value is fine.
const CODE = /^[A-Z0-9][A-Z0-9_-]{0,49}$/
const MAX_NAME = 255
const MAX_COLUMN_NAME = 50
const MAX_SPRINT_NAME = 100
const MAX_DESCRIPTION = 5000
const MAX_GOAL = 2000

const hasControlCharacter = (text: string): boolean => [...text].some((char) => char.charCodeAt(0) < 32 || char.charCodeAt(0) === 127)

export function codeProblem(code: string): string | null {
  if (code === '') return 'codeRequired'
  return CODE.test(code) ? null : 'codeInvalid'
}

export function nameProblem(name: string): string | null {
  if (name === '') return 'nameRequired'
  if (name.length > MAX_NAME) return 'nameTooLong'
  return hasControlCharacter(name) ? 'nameInvalid' : null
}

export function columnNameProblem(name: string): string | null {
  return name.length > MAX_COLUMN_NAME ? 'nameTooLong' : nameProblem(name)
}

export function descriptionProblem(description: string | null): string | null {
  return (description?.length ?? 0) > MAX_DESCRIPTION ? 'descriptionTooLong' : null
}

export function sprintNameProblem(name: string): string | null {
  return name.length > MAX_SPRINT_NAME ? 'nameTooLong' : nameProblem(name)
}

export function goalProblem(goal: string | null): string | null {
  return (goal?.length ?? 0) > MAX_GOAL ? 'goalTooLong' : null
}

// A day a date box gives (YYYY-MM-DD, or nothing while it is not a whole date), within the years the API takes.
export function dayProblem(day: string): string | null {
  if (day === '') return 'dayRequired'
  return day >= '2000-01-01' && day < '2100-01-01' ? null : 'dayOutOfRange'
}

export function sprintLengthProblem(start: string, end: string): string | null {
  const days = daysBetween(start, end) + 1
  if (days < 1) return 'endBeforeStart'
  return days > MAX_SPRINT_DAYS ? 'tooLong' : null
}
