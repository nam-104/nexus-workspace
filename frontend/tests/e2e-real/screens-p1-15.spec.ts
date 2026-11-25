import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'
import { TEAM_OWNER_EMAIL, TEAM_SLUG, basePassword, greeting, signIn } from './support'

// Task P1-15, step 15.6: the screens of P1-15 looked at with the real backend behind them (axe in light and dark, and
// pictures at the four widths of the project). Like screens.spec.ts of P1-14, run by hand until the real-backend job
// exists (a gate of P1-16).

type Scheme = 'light' | 'dark'

const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-15/screenshots-real/', import.meta.url))
const DARK_WIDTHS = [375, 1280]

interface Screen {
  name: string
  open: (page: Page) => Promise<void>
  ready: (page: Page) => Promise<void>
}

const heading = (name: string) => async (page: Page) => {
  await expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
}

async function asOwner(page: Page, path: string): Promise<void> {
  await signIn(page, TEAM_OWNER_EMAIL, basePassword())
  await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
  await page.goto(path)
}

const SCREENS: Screen[] = [
  { name: 'roles', open: (page) => asOwner(page, '/roles'), ready: heading('Vai trò và quyền') },
  {
    name: 'role',
    open: async (page) => {
      await asOwner(page, '/roles')
      await page.getByRole('link', { name: 'Quản lý nhân sự' }).click()
    },
    ready: heading('Quản lý nhân sự'),
  },
  {
    name: 'role-editing',
    open: async (page) => {
      await asOwner(page, '/roles')
      await page.getByRole('link', { name: 'Quản lý nhân sự' }).click()
      await heading('Quản lý nhân sự')(page)
      await page.getByRole('button', { name: 'Chỉnh sửa quyền' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('button', { name: 'Huỷ chỉnh sửa' })).toBeVisible()
    },
  },
  {
    name: 'members',
    open: (page) => asOwner(page, '/members'),
    ready: async (page) => {
      await heading('Thành viên')(page)
      await expect(page.getByRole('button', { name: /^Đổi vai trò của / }).first()).toBeVisible()
    },
  },
  {
    name: 'member-roles',
    open: async (page) => {
      await asOwner(page, '/members')
      await page.getByRole('button', { name: 'Đổi vai trò của Member' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByRole('switch', { name: 'Member', exact: true })).toBeChecked()
    },
  },
  { name: 'integration-tokens', open: (page) => asOwner(page, '/integration-tokens'), ready: heading('Token tích hợp') },
  {
    name: 'integration-token-create',
    open: async (page) => {
      await asOwner(page, '/integration-tokens')
      await page.getByRole('button', { name: 'Tạo token' }).first().click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByLabel('Tên token')).toBeVisible()
    },
  },
  { name: 'settings', open: (page) => asOwner(page, '/settings'), ready: heading('Cài đặt không gian làm việc') },
  { name: 'server-error', open: (page) => page.goto('/500').then(() => undefined), ready: heading('Đã có sự cố') },
]

async function visit(page: Page, screen: Screen, scheme: Scheme): Promise<void> {
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await screen.open(page)
  await screen.ready(page)
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
  await page.evaluate(() => document.fonts.ready)
}

test.describe('the screens of P1-15 on the real backend', () => {
  for (const screen of SCREENS) {
    for (const scheme of ['light', 'dark'] as const) {
      test(`${screen.name}, ${scheme}: no serious or critical axe violation`, async ({ page }, info) => {
        test.skip(info.project.name !== 'desktop' && info.project.name !== 'mobile', 'axe on desktop and phone')
        await visit(page, screen, scheme)
        const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
        const blocking = violations
          .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
          .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
        expect(blocking).toEqual([])
      })

      test(`${screen.name}, ${scheme}: picture`, async ({ page }, info) => {
        const width = info.project.use.viewport?.width ?? 0
        test.skip(scheme === 'dark' && !DARK_WIDTHS.includes(width), 'dark pictures at 375 and 1280 only')
        await visit(page, screen, scheme)
        mkdirSync(SHOT_DIR, { recursive: true })
        await page.screenshot({ path: `${SHOT_DIR}${screen.name}-${scheme}-${width}.png`, fullPage: false })
      })
    }
  }
})
