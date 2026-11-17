import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { SIDEBAR_STORAGE_KEY, useSidebar } from '@/composables/useSidebar'
import { fakeViewport } from '../support/viewport'

function setup(width: number) {
  const viewport = fakeViewport(width)
  setActivePinia(createPinia())
  return { viewport, sidebar: useSidebar() }
}

beforeEach(() => localStorage.clear())
afterEach(() => vi.unstubAllGlobals())

describe('collapsed without a choice of the person', () => {
  it.each([
    [1920, false],
    [1280, false],
    [1279, true],
    [1100, true],
    [1024, true],
  ])('on a desktop %ipx wide: collapsed is %s', (width, collapsed) => {
    expect(setup(width).sidebar.collapsed).toBe(collapsed)
  })

  it('is never collapsed below 1024px, where there is a drawer instead', () => {
    const { sidebar } = setup(800)
    expect(sidebar.isDesktop).toBe(false)
    expect(sidebar.collapsed).toBe(false)
  })

  it('follows the window as it is resized', () => {
    const { sidebar, viewport } = setup(1400)
    expect(sidebar.collapsed).toBe(false)
    viewport.setWidth(1100)
    expect(sidebar.collapsed).toBe(true)
    viewport.setWidth(500)
    expect(sidebar.isDesktop).toBe(false)
    viewport.setWidth(1500)
    expect(sidebar.collapsed).toBe(false)
  })
})

describe('toggle on a desktop', () => {
  it('collapses an open sidebar and remembers it', () => {
    const { sidebar } = setup(1400)
    sidebar.toggle()
    expect(sidebar.collapsed).toBe(true)
    expect(localStorage.getItem(SIDEBAR_STORAGE_KEY)).toBe('collapsed')
  })

  it('opens a collapsed sidebar and remembers it', () => {
    const { sidebar } = setup(1100)
    sidebar.toggle()
    expect(sidebar.collapsed).toBe(false)
    expect(localStorage.getItem(SIDEBAR_STORAGE_KEY)).toBe('open')
  })

  it('goes back and forth', () => {
    const { sidebar } = setup(1400)
    sidebar.toggle()
    sidebar.toggle()
    expect(sidebar.collapsed).toBe(false)
    sidebar.toggle()
    expect(sidebar.collapsed).toBe(true)
  })

  it('does not open the drawer', () => {
    const { sidebar } = setup(1400)
    sidebar.toggle()
    expect(sidebar.drawerOpen).toBe(false)
  })
})

describe('the remembered choice', () => {
  it('wins over the width: collapsed on a wide screen', () => {
    localStorage.setItem(SIDEBAR_STORAGE_KEY, 'collapsed')
    expect(setup(1920).sidebar.collapsed).toBe(true)
  })

  it('wins over the width: open on a narrow desktop', () => {
    localStorage.setItem(SIDEBAR_STORAGE_KEY, 'open')
    expect(setup(1100).sidebar.collapsed).toBe(false)
  })

  it('is ignored when it is not one of the two words', () => {
    localStorage.setItem(SIDEBAR_STORAGE_KEY, 'half')
    expect(setup(1100).sidebar.collapsed).toBe(true)
  })

  it('still works when the storage cannot be used', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('blocked')
    })
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('blocked')
    })
    const { sidebar } = setup(1400)
    expect(sidebar.collapsed).toBe(false)
    sidebar.toggle()
    expect(sidebar.collapsed).toBe(true)
    vi.restoreAllMocks()
  })
})

describe('the drawer below 1024px', () => {
  it('opens and closes with the button', () => {
    const { sidebar } = setup(500)
    sidebar.toggle()
    expect(sidebar.drawerOpen).toBe(true)
    sidebar.toggle()
    expect(sidebar.drawerOpen).toBe(false)
  })

  it('does not touch the remembered choice of the desktop', () => {
    const { sidebar } = setup(500)
    sidebar.toggle()
    expect(localStorage.getItem(SIDEBAR_STORAGE_KEY)).toBeNull()
  })

  it('closes on demand', () => {
    const { sidebar } = setup(500)
    sidebar.toggle()
    sidebar.closeDrawer()
    expect(sidebar.drawerOpen).toBe(false)
  })

  it('is closed when the window grows into a desktop, and stays closed when it shrinks again', async () => {
    const { sidebar, viewport } = setup(500)
    sidebar.toggle()
    viewport.setWidth(1400)
    await nextTick()
    expect(sidebar.drawerOpen).toBe(false)
    viewport.setWidth(500)
    await nextTick()
    expect(sidebar.drawerOpen).toBe(false)
  })
})

it('assumes a desktop when the browser has no matchMedia', () => {
  vi.stubGlobal('matchMedia', undefined)
  setActivePinia(createPinia())
  const sidebar = useSidebar()
  expect(sidebar.isDesktop).toBe(true)
  expect(sidebar.collapsed).toBe(false)
})
