import { describe, expect, it } from 'vitest'
import { router } from '@/app/router'

// Which frame each page sits in (App.vue picks the layout from meta.layout).
const metaOf = (name: string) => router.resolve({ name }).meta

describe('route layouts', () => {
  it('puts the pages of a workspace in the app layout', () => {
    expect(metaOf('home').layout).toBe('app')
  })

  it.each(['login', 'forgot-password', 'reset-password', 'workspaces', 'forbidden', 'not-found'])('puts %s in the centered layout', (name) => {
    expect(metaOf(name).layout).toBe('auth')
  })

  it('leaves the developer previews bare', () => {
    expect(metaOf('playground').layout).toBeUndefined()
    expect(metaOf('playground-layout').layout).toBeUndefined()
  })

  it('names a layout for every page except the previews', () => {
    const framed = router.getRoutes().filter((route) => !String(route.name).startsWith('playground'))
    expect(framed.length).toBeGreaterThan(5)
    for (const route of framed) expect(['app', 'platform', 'auth'], String(route.name)).toContain(route.meta.layout)
  })

  it('sends an unknown address to the not-found page', () => {
    expect(router.resolve('/nowhere/at/all').name).toBe('not-found')
  })

  it('does not let the preview of the layout swallow the home page', () => {
    expect(router.resolve('/').name).toBe('home')
    expect(router.resolve('/playground/layout/payroll').name).toBe('playground-layout')
    expect(router.resolve('/playground/layout').name).toBe('playground-layout')
  })

  it('gives the home page a title for its header, and asks nothing special to open it', () => {
    const home = metaOf('home')
    expect(home.titleKey).toBe('menu.dashboard')
    expect(home.access).toBeUndefined()
  })
})
