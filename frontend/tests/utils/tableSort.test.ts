import { describe, expect, it } from 'vitest'
import { directionOf, isValidSort, nextSort, parseSort } from '@/utils/tableSort'

describe('parseSort', () => {
  it('reads fields in order, "-" meaning descending', () => {
    expect(parseSort('-created_at,name')).toEqual([
      { field: 'created_at', direction: 'desc' },
      { field: 'name', direction: 'asc' },
    ])
  })

  it('reads an empty sort as no terms', () => {
    expect(parseSort('')).toEqual([])
  })
})

describe('directionOf', () => {
  it('finds the direction of a field inside a longer sort', () => {
    expect(directionOf('-created_at,name', 'name')).toBe('asc')
    expect(directionOf('-created_at,name', 'created_at')).toBe('desc')
  })

  it('is null for a field that is not sorted', () => {
    expect(directionOf('name', 'email')).toBeNull()
    expect(directionOf('', 'name')).toBeNull()
  })

  it('does not match a field by prefix', () => {
    expect(directionOf('created_at', 'created')).toBeNull()
  })
})

describe('isValidSort', () => {
  const sortable = ['name', 'created_at']

  it('accepts whitelisted fields, with or without "-"', () => {
    expect(isValidSort('name', sortable)).toBe(true)
    expect(isValidSort('-created_at,name', sortable)).toBe(true)
  })

  it('rejects a field outside the whitelist', () => {
    expect(isValidSort('password', sortable)).toBe(false)
    expect(isValidSort('name,-password', sortable)).toBe(false)
  })

  it('rejects a field named twice, a double "-" and an empty term', () => {
    expect(isValidSort('name,-name', sortable)).toBe(false)
    expect(isValidSort('--name', sortable)).toBe(false)
    expect(isValidSort('name,', sortable)).toBe(false)
    expect(isValidSort('-', sortable)).toBe(false)
  })
})

describe('nextSort', () => {
  it('goes ascending, then descending, then back to the default', () => {
    expect(nextSort('-created_at', 'name', '-created_at')).toBe('name')
    expect(nextSort('name', 'name', '-created_at')).toBe('-name')
    expect(nextSort('-name', 'name', '-created_at')).toBe('-created_at')
  })

  it('flips instead of landing on the sort it already has', () => {
    expect(nextSort('-created_at', 'created_at', '-created_at')).toBe('created_at')
    expect(nextSort('created_at', 'created_at', '-created_at')).toBe('-created_at')
  })

  it('with no default order, the third click clears the sort', () => {
    expect(nextSort('', 'name', '')).toBe('name')
    expect(nextSort('name', 'name', '')).toBe('-name')
    expect(nextSort('-name', 'name', '')).toBe('')
  })

  it('replaces a multi-field sort by the clicked column alone', () => {
    expect(nextSort('-created_at,name', 'email', '-created_at')).toBe('email')
  })
})
