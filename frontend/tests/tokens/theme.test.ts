import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { THEME_STORAGE_KEY, initTheme, useTheme } from '@/composables/useTheme'

type Listener = (event: MediaQueryListEvent) => void

function stubSystem(initialDark: boolean) {
  const listeners = new Set<Listener>()
  const query = {
    matches: initialDark,
    addEventListener: (_type: string, listener: Listener) => listeners.add(listener),
    removeEventListener: (_type: string, listener: Listener) => listeners.delete(listener),
  }
  vi.stubGlobal('matchMedia', () => query)
  return {
    listeners,
    change(dark: boolean) {
      query.matches = dark
      listeners.forEach((listener) => listener({ matches: dark } as MediaQueryListEvent))
    },
  }
}

const theme = () => document.documentElement.dataset.theme

describe('useTheme', () => {
  let stop: () => void = () => {}

  beforeEach(() => {
    localStorage.clear()
    delete document.documentElement.dataset.theme
  })

  afterEach(() => {
    stop()
    vi.unstubAllGlobals()
  })

  it('follows the system preference by default', () => {
    stubSystem(true)
    stop = initTheme()
    expect(theme()).toBe('dark')
    expect(useTheme().mode.value).toBe('system')
  })

  it('is light when the system is light', () => {
    stubSystem(false)
    stop = initTheme()
    expect(theme()).toBe('light')
  })

  it('applies and stores an explicit choice', () => {
    stubSystem(false)
    stop = initTheme()
    useTheme().setMode('dark')
    expect(theme()).toBe('dark')
    expect(localStorage.getItem(THEME_STORAGE_KEY)).toBe('dark')
  })

  it('restores the stored choice on start, ahead of the system preference', () => {
    localStorage.setItem(THEME_STORAGE_KEY, 'light')
    stubSystem(true)
    stop = initTheme()
    expect(theme()).toBe('light')
    expect(useTheme().mode.value).toBe('light')
  })

  it('ignores an invalid stored value', () => {
    localStorage.setItem(THEME_STORAGE_KEY, 'purple')
    stubSystem(true)
    stop = initTheme()
    expect(useTheme().mode.value).toBe('system')
    expect(theme()).toBe('dark')
  })

  it('tracks system changes only while the mode is system', () => {
    const system = stubSystem(false)
    stop = initTheme()
    system.change(true)
    expect(theme()).toBe('dark')
    useTheme().setMode('light')
    system.change(true)
    expect(theme()).toBe('light')
    useTheme().setMode('system')
    expect(theme()).toBe('dark')
  })

  it('stops listening after the stop function runs', () => {
    const system = stubSystem(false)
    stop = initTheme()
    expect(system.listeners.size).toBe(1)
    stop()
    expect(system.listeners.size).toBe(0)
  })

  it('survives blocked storage', () => {
    stubSystem(true)
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('blocked')
    })
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('blocked')
    })
    stop = initTheme()
    expect(theme()).toBe('dark')
    expect(() => useTheme().setMode('light')).not.toThrow()
    expect(theme()).toBe('light')
    vi.restoreAllMocks()
  })
})

describe('public/theme-init.js (runs before first paint)', () => {
  const script = readFileSync(resolve(__dirname, '../../public/theme-init.js'), 'utf8')
  const run = () => new Function(script)()

  beforeEach(() => {
    localStorage.clear()
    delete document.documentElement.dataset.theme
  })

  afterEach(() => vi.unstubAllGlobals())

  it('uses the same storage key as useTheme', () => {
    expect(script).toContain(`'${THEME_STORAGE_KEY}'`)
  })

  it.each([
    ['dark', true, 'dark'],
    ['dark', false, 'dark'],
    ['light', true, 'light'],
    ['system', true, 'dark'],
    ['system', false, 'light'],
    [null, true, 'dark'],
    ['garbage', false, 'light'],
    ['garbage', true, 'dark'],
  ])('stored %s with a dark system %s gives %s', (stored, systemDark, expected) => {
    stubSystem(systemDark)
    if (stored !== null) localStorage.setItem(THEME_STORAGE_KEY, stored)
    run()
    expect(theme()).toBe(expected)
  })

  it('does not throw when storage is blocked', () => {
    stubSystem(true)
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('blocked')
    })
    expect(run).not.toThrow()
    expect(theme()).toBe('dark')
    vi.restoreAllMocks()
  })
})
