import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'

type Scheme = 'light' | 'dark'

// Evidence of 13.7: the frame of a workspace page at every viewport, with the sidebar open, collapsed, and as a drawer.
const SHOTS: Record<string, readonly Scheme[]> = {
  mobile: ['light', 'dark'],
  tablet: ['light'],
  desktop: ['light', 'dark'],
  wide: ['light'],
}
const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-13/screenshots/layout/', import.meta.url))

interface Options {
  scheme?: Scheme
  variant?: 'workspace' | 'platform'
  // Set before the page loads, as the remembered choice of the person.
  sidebar?: 'open' | 'collapsed'
  section?: string
}

async function openLayout(page: Page, { scheme = 'light', variant = 'workspace', sidebar, section = '/dashboard' }: Options = {}): Promise<void> {
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  if (sidebar !== undefined) await page.addInitScript((value) => localStorage.setItem('nexus.sidebar', value), sidebar)
  await page.goto(`/playground/layout${section}${variant === 'platform' ? '?variant=platform' : ''}`)
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
  await page.evaluate(() => document.fonts.ready)
}

async function shoot(page: Page, name: string): Promise<void> {
  // The pictures are the evidence of one engine: another engine renders fonts differently and must not overwrite them.
  if (page.context().browser()?.browserType().name() !== 'chromium') return
  mkdirSync(SHOT_DIR, { recursive: true })
  await page.screenshot({ path: `${SHOT_DIR}${name}.png`, fullPage: true })
}

const isPhone = (name: string) => name === 'mobile' || name === 'tablet'
const menuButton = (page: Page) => page.getByRole('button', { name: 'Mở menu' })

test.describe('screenshots', () => {
  for (const scheme of ['light', 'dark'] as const) {
    test(`frame, ${scheme}`, async ({ page }, info) => {
      test.skip(!SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set')
      await openLayout(page, { scheme })
      await shoot(page, `layout-${info.project.use.viewport?.width}-${scheme}`)
    })

    test(`collapsed sidebar, ${scheme}`, async ({ page }, info) => {
      test.skip(isPhone(info.project.name) || !SHOTS[info.project.name]?.includes(scheme), 'a drawer takes its place below 1024px')
      await openLayout(page, { scheme, sidebar: 'collapsed', section: '/employees' })
      await shoot(page, `layout-collapsed-${info.project.use.viewport?.width}-${scheme}`)
    })

    test(`drawer open, ${scheme}`, async ({ page }, info) => {
      test.skip(!isPhone(info.project.name) || !SHOTS[info.project.name]?.includes(scheme), 'only below 1024px')
      await openLayout(page, { scheme, section: '/employees' })
      await menuButton(page).click()
      await expect(page.getByRole('dialog')).toBeVisible()
      await shoot(page, `layout-drawer-${info.project.use.viewport?.width}-${scheme}`)
    })
  }

  test('platform frame, light', async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop' && info.project.name !== 'mobile', 'desktop and phone only')
    await openLayout(page, { variant: 'platform' })
    await shoot(page, `layout-platform-${info.project.use.viewport?.width}-light`)
  })

  test('workspace menu open, light', async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop', 'desktop only')
    await openLayout(page)
    await page.getByRole('button', { name: /Công ty Alpha/ }).click()
    await expect(page.getByRole('menuitem', { name: 'Công ty Beta' })).toBeVisible()
    await shoot(page, 'layout-workspace-menu-1280-light')
  })
})

test.describe('real browser behaviour', () => {
  test('the sizes of the frame: topbar 64px, sidebar 256px open and 72px collapsed', async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop', 'one viewport is enough for behaviour')
    await openLayout(page)
    expect((await page.getByRole('banner').boundingBox())?.height).toBe(64)
    expect((await page.locator('#app-sidebar').boundingBox())?.width).toBe(256)
    await page.getByRole('button', { name: 'Thu gọn thanh bên' }).click()
    await expect(page.getByRole('button', { name: 'Mở rộng thanh bên' })).toHaveAttribute('aria-expanded', 'false')
    expect((await page.locator('#app-sidebar').boundingBox())?.width).toBe(72)
  })

  test('the choice of the sidebar survives a reload', async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop', 'one viewport is enough for behaviour')
    await openLayout(page)
    await page.getByRole('button', { name: 'Thu gọn thanh bên' }).click()
    await page.reload()
    await expect(page.getByRole('button', { name: 'Mở rộng thanh bên' })).toBeVisible()
    expect((await page.locator('#app-sidebar').boundingBox())?.width).toBe(72)
  })

  test('a collapsed icon shows its name when hovered', async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop', 'one viewport is enough for behaviour')
    await openLayout(page, { sidebar: 'collapsed' })
    await page.getByRole('link', { name: 'Tiền lương' }).hover()
    await expect(page.getByRole('tooltip')).toHaveText('Tiền lương')
  })

  test('a collapsed group opens its children in a menu', async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop', 'one viewport is enough for behaviour')
    await openLayout(page, { sidebar: 'collapsed' })
    await page.getByRole('button', { name: 'Nhân sự' }).click()
    await page.getByRole('menuitem', { name: 'Phòng ban' }).click()
    await expect(page).toHaveURL(/\/playground\/layout\/departments$/)
  })

  test('the first Tab reaches the skip link, which takes the focus to the content', async ({ page, browserName }, info) => {
    test.skip(info.project.name !== 'desktop', 'one viewport is enough for behaviour')
    test.skip(browserName === 'webkit', 'Safari moves the focus to links only with Option+Tab, not Tab')
    await openLayout(page)
    await page.keyboard.press('Tab')
    const skip = page.getByRole('link', { name: 'Chuyển đến nội dung chính' })
    await expect(skip).toBeFocused()
    await expect(skip).toBeInViewport()
    await page.keyboard.press('Enter')
    await expect(page.locator('main')).toBeFocused()
    await expect(page).toHaveURL(/\/playground\/layout\/dashboard$/)
  })

  test('a group of the menu opens and closes with the keyboard', async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop', 'one viewport is enough for behaviour')
    await openLayout(page)
    const group = page.getByRole('button', { name: 'Nhân sự' })
    await expect(group).toHaveAttribute('aria-expanded', 'false')
    await group.focus()
    await page.keyboard.press('Enter')
    await expect(group).toHaveAttribute('aria-expanded', 'true')
    await expect(page.getByRole('link', { name: 'Phòng ban' })).toBeVisible()
    await page.keyboard.press('Enter')
    await expect(page.getByRole('link', { name: 'Phòng ban' })).toBeHidden()
  })

  test('the drawer opens from the menu button, takes a link, and closes', async ({ page }, info) => {
    test.skip(!isPhone(info.project.name), 'only below 1024px')
    await openLayout(page)
    await expect(page.locator('#app-sidebar')).toHaveCount(0)
    await menuButton(page).click()
    const drawer = page.getByRole('dialog', { name: 'Menu chính' })
    await expect(drawer).toBeVisible()
    await drawer.getByRole('link', { name: 'Tiền lương' }).click()
    await expect(page).toHaveURL(/\/playground\/layout\/payroll$/)
    await expect(drawer).toBeHidden()
  })

  test('Escape closes the drawer and returns the focus to the menu button', async ({ page }, info) => {
    test.skip(!isPhone(info.project.name), 'only below 1024px')
    await openLayout(page)
    // Opened from the keyboard: Safari does not focus a button on a click, so a click would leave nothing to return to.
    await menuButton(page).focus()
    await page.keyboard.press('Enter')
    const drawer = page.getByRole('dialog')
    await expect(drawer).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(drawer).toBeHidden()
    await expect(menuButton(page)).toBeFocused()
  })

  for (const [name, section] of [['open', '/dashboard'], ['collapsed', '/employees']] as const) {
    test(`the page does not scroll sideways, sidebar ${name}`, async ({ page }, info) => {
      await openLayout(page, { sidebar: name === 'collapsed' ? 'collapsed' : undefined, section })
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
      expect(overflow, info.project.name).toBeLessThanOrEqual(0)
    })
  }
})

test.describe('accessibility (axe)', () => {
  const blocking = async (page: Page) => {
    const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
    return violations
      .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
      .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
  }

  for (const scheme of ['light', 'dark'] as const) {
    test(`no serious or critical violation, ${scheme}`, async ({ page, browserName }, info) => {
      test.skip(browserName !== 'chromium' || (info.project.name !== 'desktop' && info.project.name !== 'mobile'), 'axe runs once, in Chromium, on two viewports')
      await openLayout(page, { scheme })
      expect(await blocking(page)).toEqual([])
    })

    test(`no serious or critical violation, sidebar collapsed, ${scheme}`, async ({ page }, info) => {
      test.skip(info.project.name !== 'desktop', 'desktop only')
      await openLayout(page, { scheme, sidebar: 'collapsed', section: '/employees' })
      expect(await blocking(page)).toEqual([])
    })

    test(`no serious or critical violation, drawer open, ${scheme}`, async ({ page }, info) => {
      test.skip(info.project.name !== 'mobile', 'phone only')
      await openLayout(page, { scheme, section: '/employees' })
      await menuButton(page).click()
      await expect(page.getByRole('dialog')).toBeVisible()
      expect(await blocking(page)).toEqual([])
    })

    test(`no serious or critical violation, platform frame, ${scheme}`, async ({ page }, info) => {
      test.skip(info.project.name !== 'desktop', 'desktop only')
      await openLayout(page, { scheme, variant: 'platform' })
      expect(await blocking(page)).toEqual([])
    })
  }
})
