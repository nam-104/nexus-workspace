import { afterEach, describe, expect, it, vi } from 'vitest'
import { burndownChart } from '@/modules/projects/burndownChart'
import { dayProblem, goalProblem, sprintLengthProblem, sprintNameProblem } from '@/modules/projects/fieldRules'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { addDays, daysBetween, nextDays, timezone, today } from '@/modules/projects/sprintDays'
import { http } from '@/services/http'
import { sprint } from '../../support/projects'

afterEach(() => vi.restoreAllMocks())

describe('the days of a sprint', () => {
  it('counts over the end of a month, a year and a leap day', () => {
    expect(addDays('2026-12-31', 1)).toBe('2027-01-01')
    expect(addDays('2028-02-28', 1)).toBe('2028-02-29')
    expect(daysBetween('2026-12-28', '2027-01-10')).toBe(13)
    expect(daysBetween('2027-01-10', '2027-01-08')).toBe(-2)
  })

  it('takes today from the clock of the person, not from UTC', () => {
    expect(today(new Date(2027, 0, 4, 0, 5))).toBe('2027-01-04')
    expect(today(new Date(2027, 0, 4, 23, 55))).toBe('2027-01-04')
  })

  it('puts a new sprint behind the last one that is not completed, and never in the past', () => {
    expect(nextDays([], '2026-12-31')).toEqual({ start: '2026-12-31', end: '2027-01-13' })
    expect(nextDays([sprint(), sprint({ status: 'COMPLETED', end_date: '2027-05-01' })], '2026-12-31')).toEqual({ start: '2027-01-11', end: '2027-01-24' })
    expect(nextDays([sprint({ end_date: '2026-12-01' })], '2026-12-31').start).toBe('2026-12-31')
  })

  it.each([[undefined, 'UTC'], ['Etc/Unknown', 'UTC'], ['Asia/Saigon', 'Asia/Saigon']])('says the time zone %s as %s', (zone, said) => {
    vi.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({ timeZone: zone } as Intl.ResolvedDateTimeFormatOptions)
    expect(timezone()).toBe(said)
  })

  it('knows the limits of the API', () => {
    expect([sprintNameProblem(''), sprintNameProblem('a'.repeat(100)), sprintNameProblem('a'.repeat(101)), sprintNameProblem('a\tb')]).toEqual(['nameRequired', null, 'nameTooLong', 'nameInvalid'])
    expect([goalProblem(null), goalProblem('a'.repeat(2000)), goalProblem('a'.repeat(2001))]).toEqual([null, null, 'goalTooLong'])
    expect([dayProblem(''), dayProblem('1999-12-31'), dayProblem('2000-01-01'), dayProblem('2100-01-01')]).toEqual(['dayRequired', 'dayOutOfRange', null, 'dayOutOfRange'])
    expect([sprintLengthProblem('2027-01-01', '2026-12-31'), sprintLengthProblem('2027-01-01', '2027-01-01'), sprintLengthProblem('2027-01-01', '2027-03-31'), sprintLengthProblem('2027-01-01', '2027-04-01')]).toEqual(['endBeforeStart', null, null, 'tooLong'])
  })
})

describe('burndownChart', () => {
  const day = (remaining: number | null, ideal: number | null = null) => ({ date: '2027-01-01', total: remaining, remaining, ideal })

  it('stops the line where the numbers stop, and does not fall to 0', () => {
    const chart = burndownChart([day(8, 6), day(4, 3), day(null, 0)])
    expect(chart.remainingLine).toBe('M0 0 L50 50')
    expect(chart.idealLine).toBe('M0 25 L50 62.5 L100 100')
    expect(chart.remaining[2]).toBeNull()
    expect(chart.ticks.map(({ value }) => value)).toEqual([0, 2, 4, 6, 8])
  })

  it('starts where the numbers start, for a sprint started late', () => {
    expect(burndownChart([day(null, 1), day(2, 0)]).remainingLine).toBe('M100 0')
  })

  it.each([[0, [0, 1]], [1, [0, 1]], [3, [0, 1, 2, 3]], [7, [0, 2, 4, 6, 8]], [40, [0, 10, 20, 30, 40]], [480, [0, 200, 400, 600]]])('labels up to %i with whole numbers', (most, values) => {
    expect(burndownChart([day(most)]).ticks.map(({ value }) => value)).toEqual(values)
  })

  it('labels the first and last day and a few between', () => {
    expect(burndownChart(Array.from({ length: 90 }, () => day(1))).labelled).toEqual([0, 22, 45, 67, 89])
    expect(burndownChart([day(1), day(1)]).labelled).toEqual([0, 1])
    expect(burndownChart([day(1)])).toMatchObject({ labelled: [0], at: [50] })
  })
})

describe('the sprint endpoints', () => {
  it('are called as the API has them', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue({ data: 'burndown' })
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: sprint() })
    const patch = vi.spyOn(http, 'patch').mockResolvedValue({ data: sprint() })
    const remove = vi.spyOn(http, 'delete').mockResolvedValue(undefined)
    const input = { name: 'S', goal: null, start_date: '2027-01-01', end_date: '2027-01-02' }
    expect(await projectsApi.createSprint('p1', input)).toEqual(sprint())
    await projectsApi.startSprint('p1', 's1')
    await projectsApi.completeSprint('p1', 's1', null)
    await projectsApi.updateSprint('p1', 's1', { goal: null })
    await projectsApi.removeSprint('p1', 's1')
    expect(await projectsApi.burndown('p1', 's1', 'Asia/Saigon')).toBe('burndown')
    // The target is always said, null too.
    expect(post.mock.calls).toEqual([['/projects/p1/sprints', input], ['/projects/p1/sprints/s1/start'], ['/projects/p1/sprints/s1/complete', { target_sprint_id: null }]])
    expect(patch.mock.calls).toEqual([['/projects/p1/sprints/s1', { goal: null }]])
    expect(remove.mock.calls).toEqual([['/projects/p1/sprints/s1']])
    expect(get.mock.calls).toEqual([['/projects/p1/sprints/s1/burndown', { query: { timezone: 'Asia/Saigon' } }]])
  })
})
