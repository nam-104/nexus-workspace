import { describe, expect, it } from 'vitest'
import { safeRedirect } from '@/app/router/redirect'

describe('safeRedirect', () => {
  it.each(['/', '/employees', '/employees?page=2&sort=-name', '/employees/42#notes', '/a/b/c', '/%2Fencoded'])('keeps the path %s inside the application', (path) => {
    expect(safeRedirect(path)).toBe(path)
  })

  it.each([
    ['another site', 'https://evil.example/login'],
    ['a protocol-relative URL', '//evil.example'],
    ['a protocol-relative URL with a backslash', '/\\evil.example'],
    ['a backslash path', '\\\\evil.example'],
    ['a backslash after the first slash', '/a\\b'],
    ['a javascript URL', 'javascript:alert(1)'],
    ['a path without the leading slash', 'employees'],
    ['a newline', '/a\nb'],
    ['a carriage return', '/a\rb'],
    ['a tab', '/a\tb'],
    ['an empty string', ''],
  ])('sends %s to the home page', (_name, value) => {
    expect(safeRedirect(value)).toBe('/')
  })

  it('sends a missing value to the home page', () => {
    expect(safeRedirect(undefined)).toBe('/')
    expect(safeRedirect(null)).toBe('/')
  })

  it('reads the first value when the key is repeated', () => {
    expect(safeRedirect(['/first', '/second'])).toBe('/first')
    expect(safeRedirect(['https://evil.example', '/second'])).toBe('/')
    expect(safeRedirect([])).toBe('/')
  })
})
