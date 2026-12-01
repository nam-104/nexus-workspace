import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'
import { OWNER_EMAIL, OWNER_SLUGS, SOLO_EMAIL, SOLO_SLUG, basePassword, greeting, signIn, unique } from './support'

// Task P1-14, step 14.4: every screen of P1-14, looked at with the real backend behind it (axe in light and dark, and
// pictures at the viewport of the project: 375, 768, 1280 and 1920 wide).

type Scheme = 'light' | 'dark'

const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P1-14/screenshots-real/', import.meta.url))
const DARK_WIDTHS = [375, 1280]

interface Screen {
  name: string
  open: (page: Page) => Promise<void>
  ready: (page: Page) => Promise<void>
}

const heading = (name: string) => async (page: Page) => {
  await expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
}

const SCREENS: Screen[] = [
  { name: 'login', open: (page) => page.goto('/login').then(() => undefined), ready: heading('Đăng nhập') },
  {
    name: 'login-wrong-password',
    open: (page) => signIn(page, OWNER_EMAIL, `${basePassword()}-wrong`),
    ready: async (page) => {
      await expect(page.getByRole('alert').first()).toHaveText('Email hoặc mật khẩu không chính xác.')
    },
  },
  {
    name: 'login-locked',
    open: async (page) => {
      const email = `locked-${unique()}@e2e.test`
      // Each failure is waited for before the next attempt, as in auth.spec.ts. The server answers with several workers
      // (CI), and an attempt sent while the one before it is still being counted passes the limit check: the sixth would
      // then be a fifth-and-a-half failure, not the 429 this picture is of.
      for (let attempt = 0; attempt < 5; attempt++) {
        await signIn(page, email, 'a wrong password')
        await expect(page.getByRole('alert').first()).toHaveText('Email hoặc mật khẩu không chính xác.')
      }
      await signIn(page, email, 'a wrong password')
    },
    ready: async (page) => {
      await expect(page.getByRole('status')).toContainText('giây')
    },
  },
  { name: 'forgot-password', open: (page) => page.goto('/forgot-password').then(() => undefined), ready: heading('Quên mật khẩu') },
  {
    name: 'forgot-password-sent',
    open: async (page) => {
      await page.goto('/forgot-password')
      await page.getByLabel('Email').fill(`nobody-${unique()}@e2e.test`)
      await page.getByRole('button', { name: 'Gửi liên kết' }).click()
    },
    ready: heading('Kiểm tra email của bạn'),
  },
  {
    name: 'reset-password',
    open: (page) => page.goto('/reset-password?token=made-up&email=owner%40e2e.test').then(() => undefined),
    ready: heading('Đặt lại mật khẩu'),
  },
  {
    name: 'reset-password-token-refused',
    open: async (page) => {
      await page.goto('/reset-password?token=made-up&email=owner%40e2e.test')
      const fields = page.locator('input[autocomplete="new-password"]')
      await fields.first().fill(`${basePassword()}-refused`)
      await fields.last().fill(`${basePassword()}-refused`)
      await page.getByRole('button', { name: 'Đặt lại mật khẩu' }).click()
    },
    ready: heading('Liên kết không dùng được'),
  },
  {
    name: 'workspaces',
    open: async (page) => {
      await signIn(page, OWNER_EMAIL, basePassword())
    },
    ready: async (page) => {
      await heading('Chọn không gian làm việc')(page)
      await expect(page.getByRole('list', { name: 'Danh sách không gian làm việc' }).getByRole('listitem')).toHaveCount(OWNER_SLUGS.length)
    },
  },
  {
    name: 'home',
    open: async (page) => {
      await signIn(page, SOLO_EMAIL, basePassword())
    },
    ready: async (page) => {
      await expect(page.getByText(greeting(SOLO_SLUG))).toBeVisible()
    },
  },
  {
    name: 'forbidden',
    open: async (page) => {
      await signIn(page, SOLO_EMAIL, basePassword())
      await expect(page.getByText(greeting(SOLO_SLUG))).toBeVisible()
      await page.goto('/403')
    },
    ready: heading('Bạn không có quyền xem trang này'),
  },
]

async function visit(page: Page, screen: Screen, scheme: Scheme): Promise<void> {
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await screen.open(page)
  await screen.ready(page)
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
  await page.evaluate(() => document.fonts.ready)
}

test.describe('the screens of P1-14 on the real backend', () => {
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
        await page.screenshot({ path: `${SHOT_DIR}${screen.name}-${scheme}-${width}.png`, fullPage: true })
      })
    }
  }

})
