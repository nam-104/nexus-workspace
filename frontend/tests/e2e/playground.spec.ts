import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'

type Scheme = 'light' | 'dark'

// Evidence of P1-13: one full-page image per viewport and colour mode, read by a person (not compared by pixels).
const SHOTS: Record<string, readonly Scheme[]> = {
  mobile: ['light', 'dark'],
  tablet: ['light'],
  desktop: ['light', 'dark'],
  wide: ['light'],
}
const PART_HEIGHT = 1400
const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-13/screenshots/playground/', import.meta.url))

async function openPlayground(page: Page, scheme: Scheme): Promise<void> {
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await page.goto('/playground')
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
  await page.evaluate(() => document.fonts.ready)
}

test.describe('screenshots', () => {
  test.beforeEach(({ browserName }) => test.skip(browserName !== 'chromium', 'the pictures are the evidence of one engine'))

  for (const scheme of ['light', 'dark'] as const) {
    test(`playground, ${scheme}`, async ({ page }, info) => {
      const width = info.project.use.viewport?.width
      test.skip(!SHOTS[info.project.name]?.includes(scheme), 'not part of the evidence set')
      mkdirSync(`${SHOT_DIR}parts`, { recursive: true })
      await openPlayground(page, scheme)
      await page.screenshot({ path: `${SHOT_DIR}playground-${width}-${scheme}.png`, fullPage: true })
      // A tall page shrinks when it is opened in a viewer, so the same page is also cut into parts that are read at full size.
      const height = await page.evaluate(() => document.documentElement.scrollHeight)
      for (let part = 0; part * PART_HEIGHT < height; part++) {
        const y = part * PART_HEIGHT
        await page.screenshot({
          path: `${SHOT_DIR}parts/playground-${width}-${scheme}-${part + 1}.png`,
          fullPage: true,
          clip: { x: 0, y, width: width ?? 0, height: Math.min(PART_HEIGHT, height - y) },
        })
      }
    })
  }
})

test.describe('real browser behaviour', () => {
  test.beforeEach(async ({ page }, info) => {
    test.skip(info.project.name !== 'desktop', 'one viewport is enough for behaviour')
    await openPlayground(page, 'light')
  })

  test('arrow keys move between tabs and skip nothing it should not', async ({ page }) => {
    const profile = page.getByRole('tab', { name: 'Hồ sơ' })
    const contract = page.getByRole('tab', { name: 'Hợp đồng' })
    await profile.focus()
    await expect(profile).toHaveAttribute('aria-selected', 'true')
    await page.keyboard.press('ArrowRight')
    await expect(contract).toBeFocused()
    await expect(contract).toHaveAttribute('aria-selected', 'true')
    await expect(page.getByRole('tabpanel')).toContainText('Nội dung hợp đồng lao động.')
    await page.keyboard.press('ArrowLeft')
    await expect(profile).toBeFocused()
    await expect(profile).toHaveAttribute('aria-selected', 'true')
  })

  for (const [name, trigger, role] of [
    ['dialog', 'Mở hộp thoại', 'dialog'],
    ['right drawer', 'Ngăn kéo bên phải', 'dialog'],
    ['left drawer', 'Ngăn kéo bên trái', 'dialog'],
  ] as const) {
    test(`Escape closes the ${name} and returns the focus`, async ({ page }) => {
      const opener = page.getByRole('button', { name: trigger })
      // Opened from the keyboard: Safari does not focus a button on a click, so a click would leave nothing to return to.
      await opener.focus()
      await page.keyboard.press('Enter')
      const layer = page.getByRole(role)
      await expect(layer).toBeVisible()
      await page.keyboard.press('Escape')
      await expect(layer).toBeHidden()
      await expect(opener).toBeFocused()
    })
  }

  test('the confirmation dialog ignores a click on the backdrop but Escape cancels it', async ({ page }) => {
    await page.getByRole('button', { name: 'Xoá nhân viên', exact: true }).click()
    const alert = page.getByRole('alertdialog')
    await expect(alert).toBeVisible()
    await expect(alert.getByRole('button', { name: 'Huỷ' })).toBeFocused()
    await page.mouse.click(5, 5)
    await expect(alert).toBeVisible()
    await page.keyboard.press('Escape')
    await expect(alert).toBeHidden()
  })
})

test.describe('accessibility (axe)', () => {
  for (const scheme of ['light', 'dark'] as const) {
    test(`no serious or critical violation, ${scheme}`, async ({ page, browserName }, info) => {
      test.skip(browserName !== 'chromium' || (info.project.name !== 'desktop' && info.project.name !== 'mobile'), 'axe runs once, in Chromium, on two viewports')
      await openPlayground(page, scheme)
      const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
      const blocking = violations.filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
      expect(
        blocking.map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`),
      ).toEqual([])
    })
  }
})
