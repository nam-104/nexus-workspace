import AxeBuilder from '@axe-core/playwright'
import { expect, test } from '@playwright/test'

// Pages outside the app frame that exist before P1-14 (the centered frame; the sign-in screen from 14.1). Every screen that arrives later adds its
// own axe case here or beside its spec (docs/ui-ux/component-catalog.md, "Quy tắc cho màn hình mới").
const PAGES = [
  { path: '/login', heading: 'Đăng nhập' },
  { path: '/forgot-password', heading: 'Quên mật khẩu' },
  { path: '/reset-password', heading: 'Liên kết không dùng được' },
  { path: '/reset-password?token=abc&email=an%40example.com', heading: 'Đặt lại mật khẩu' },
  { path: '/khong-co-trang-nay', heading: 'Không tìm thấy trang' },
] as const

test.describe('accessibility (axe), pages of the centered frame', () => {
  for (const { path, heading } of PAGES) {
    for (const scheme of ['light', 'dark'] as const) {
      test(`${path}, ${scheme}: no serious or critical violation`, async ({ page, browserName }, info) => {
        test.skip(browserName !== 'chromium' || (info.project.name !== 'desktop' && info.project.name !== 'mobile'), 'axe runs once, in Chromium, on two viewports')
        await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
        await page.goto(path)
        await expect(page.getByRole('heading', { level: 1, name: heading })).toBeVisible()
        await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
        const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
        const blocking = violations
          .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
          .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
        expect(blocking).toEqual([])
      })
    }
  }
})
