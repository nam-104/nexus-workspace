import { describe, expect, it } from 'vitest'
import { formatDate, formatDateTime, formatDay } from '@/utils/formatDate'

describe('formatDate', () => {
  it('writes a date from the API the Vietnamese way', () => {
    expect(formatDate('2026-11-04T12:00:00+00:00')).toMatch(/2026/)
    expect(formatDate('2026-11-04T12:00:00+00:00')).toMatch(/04|4/)
  })

  it('adds the time for a date and time', () => {
    expect(formatDateTime('2026-11-04T12:30:00+00:00')).toMatch(/\d{1,2}:\d{2}/)
    expect(formatDateTime('2026-11-04T12:30:00+00:00')).toMatch(/2026/)
  })

  it('shows a value it cannot read as it came, never "Invalid Date"', () => {
    expect(formatDate('not a date')).toBe('not a date')
    expect(formatDateTime('')).toBe('')
  })

  it('shows a day of the API as that day in every time zone', () => {
    expect(formatDay('2027-01-04')).toBe('4 thg 1, 2027')
    expect(formatDay('x')).toBe('x')
  })
})
