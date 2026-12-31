import type { BurndownDay } from '@/modules/projects/types'

export interface ChartPoint {
  x: number
  y: number
}

export interface BurndownChart {
  // Where each day is, from the left.
  at: number[]
  remaining: (ChartPoint | null)[]
  remainingLine: string
  idealLine: string
  // The numbers up the side and the days along the bottom that get a label.
  ticks: { value: number; y: number }[]
  labelled: number[]
}

const STEPS = [1, 2, 5]
const MOST_TICKS = 5
const MOST_LABELS = 5

// The smallest of 1, 2, 5, 10, 20, 50... that needs no more than MOST_TICKS lines: tasks are whole, so no step is below 1.
function stepFor(most: number): number {
  for (let size = 1; ; size *= 10) {
    const step = STEPS.map((base) => base * size).find((candidate) => Math.ceil(most / candidate) < MOST_TICKS)
    if (step !== undefined) return step
  }
}

const path = (points: readonly ChartPoint[]): string => points.map(({ x, y }, index) => `${index === 0 ? 'M' : 'L'}${x} ${y}`).join(' ')

// Where everything of a burndown goes, in percent of the plot from its top left corner. A day without numbers has no point:
// the line stops there and does not fall to 0.
export function burndownChart(days: readonly BurndownDay[]): BurndownChart {
  const most = Math.max(1, ...days.flatMap(({ remaining, ideal }) => [remaining ?? 0, ideal ?? 0]))
  const step = stepFor(most)
  const top = Math.ceil(most / step) * step
  const at = days.map((_, index) => (days.length === 1 ? 50 : round((index / (days.length - 1)) * 100)))
  const point = (value: number | null, index: number): ChartPoint | null => (value === null ? null : { x: at[index]!, y: round(100 - (value / top) * 100) })
  const known = (points: readonly (ChartPoint | null)[]): ChartPoint[] => points.filter((item) => item !== null)
  const remaining = days.map((day, index) => point(day.remaining, index))

  const labels = Math.min(MOST_LABELS, days.length)
  return {
    at,
    remaining,
    remainingLine: path(known(remaining)),
    idealLine: path(known(days.map((day, index) => point(day.ideal, index)))),
    ticks: Array.from({ length: top / step + 1 }, (_, index) => ({ value: index * step, y: round(100 - ((index * step) / top) * 100) })),
    labelled: Array.from({ length: labels }, (_, index) => (labels === 1 ? 0 : Math.round((index * (days.length - 1)) / (labels - 1)))),
  }
}

function round(value: number): number {
  return Math.round(value * 100) / 100
}
