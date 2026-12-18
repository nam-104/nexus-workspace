import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'
import { DEPT_EMAIL, OWNER_EMAIL, TEAM, TEAM_OWNER_EMAIL, TEAM_SLUG, apiOf, basePassword, expireInvitation, greeting, invitationLinkFor, nextPassword, revoke, signIn, unique, type Api } from './support'

// Task P2-11, step 11.4: the members screen (both tabs, with their dialogs) and the page that accepts an invitation, looked at with
// the real backend behind them (axe in light and dark, and pictures at the four widths of the project). Like the screens of the
// earlier tasks, run by hand until the real-backend job exists. The data is made for the run through the API as the owner and the
// e2e artisan commands, and taken away after it: a member suspended by hand, one suspended because their employee left, and
// invitations in each state, with the link of each as the mail carried it. The only answer that is not the server's is the
// failure of the invitation list, which a test cannot ask the server for.

type Scheme = 'light' | 'dark'

const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P2-11/screenshots/', import.meta.url))
const DARK_WIDTHS = [375, 1280]
const U = unique()
const PREFIX = 'P211S'
const mail = (tag: string) => `p211s-${tag}-${U}@e2e.test`
const EMAILS = { fresh: mail('new'), open: mail('open'), expired: mail('expired'), used: mail('used'), revoked: mail('revoked'), list: mail('list') }
const OPEN_FOR_EXISTING = OWNER_EMAIL
const PASSWORD = nextPassword(`p211s-${U}`)
const EMPLOYEE_NAME = `Nhân viên ${PREFIX} ${U}`
const FREE_NAME = `Nhân viên ${PREFIX} tự do ${U}`
const links: Record<'fresh' | 'existing' | 'expired' | 'used', string> = { fresh: '', existing: '', expired: '', used: '' }
const extraAccepted: string[] = []

interface Screen {
  name: string
  // The whole page is taken, not the first screen: for the lists, whose table is under the filters on a phone.
  full?: boolean
  open: (page: Page) => Promise<void>
  ready: (page: Page) => Promise<void>
}

const heading = (name: string) => async (page: Page) => {
  await expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
}

async function signInTo(page: Page, email: string): Promise<void> {
  await signIn(page, email, basePassword())
  await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
}

async function asOwner(page: Page, path: string): Promise<void> {
  await signInTo(page, TEAM_OWNER_EMAIL)
  await page.goto(path)
}

const rowOf = (page: Page, text: string) => page.getByRole('row').filter({ hasText: text })
const passwordFields = (page: Page) => page.locator('input[autocomplete="new-password"]')

async function userIdOf(api: Api, email: string): Promise<string> {
  return ((await api.get(`/members?search=${encodeURIComponent(email)}`)).body.data as { id: string; email: string }[]).find((item) => item.email === email)!.id
}

async function acceptWith(page: Page, link: string, password: string): Promise<void> {
  await page.goto(link)
  await expect(page.getByRole('heading', { level: 1, name: 'Chấp nhận lời mời' })).toBeVisible()
  await passwordFields(page).first().fill(password)
  await passwordFields(page).last().fill(password)
  await page.getByRole('button', { name: 'Tham gia' }).click()
  await expect(page).toHaveURL(/\/login/)
}

async function invite(api: Api, email: string): Promise<{ id: string; link: Promise<string> }> {
  const since = Date.now()
  const made = await api.post('/invitations', { email, full_name: `Khách mời ${email.split('@')[0]}` })
  expect(made.status, JSON.stringify(made.body)).toBe(201)
  return { id: made.body.data.id, link: invitationLinkFor(email, since) }
}

async function forgetInvitations(api: Api): Promise<void> {
  for (const status of ['open', 'expired']) {
    const found = await api.get(`/invitations?per_page=100&filter[status]=${status}`)
    for (const item of (found.body?.data ?? []) as { id: string; email: string }[]) {
      if (item.email.startsWith('p211s-') || item.email === OPEN_FOR_EXISTING) await api.delete(`/invitations/${item.id}`)
    }
  }
}

// What the two members that are suspended look like: one by hand (the member), one because the employee they are linked to left.
async function putBack(api: Api): Promise<void> {
  for (const email of [TEAM.member.email, DEPT_EMAIL]) {
    const id = await userIdOf(api, email)
    await api.delete(`/members/${id}/employee`)
    await api.post(`/members/${id}/reactivate`, {})
  }
  for (const employee of ((await api.get(`/employees?per_page=100&filter[q]=${PREFIX}`)).body?.data ?? []) as { id: string }[]) await api.delete(`/employees/${employee.id}`)
}

async function clean(api: Api): Promise<void> {
  await putBack(api)
  await forgetInvitations(api)
  for (const email of [EMAILS.used, EMAILS.list, ...extraAccepted]) {
    try {
      revoke(email, TEAM_SLUG)
    } catch {
      // Never accepted, or already taken out.
    }
  }
}

test.beforeAll(async ({ browser }) => {
  const context = await browser.newContext({ locale: 'vi-VN' })
  const page = await context.newPage()
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  await putBack(api)
  await forgetInvitations(api)

  // The members: the member suspended by hand, the department member linked to an employee who has then left.
  expect((await api.post(`/members/${await userIdOf(api, TEAM.member.email)}/suspend`, {})).status).toBe(200)
  const employee = await api.post('/employees', { employee_code: `${PREFIX}-${U}`, full_name: EMPLOYEE_NAME, email: `${PREFIX.toLowerCase()}-${U}@e2e.test` })
  expect(employee.status, JSON.stringify(employee.body)).toBe(201)
  const deptId = await userIdOf(api, DEPT_EMAIL)
  expect((await api.put(`/members/${deptId}/employee`, { employee_id: employee.body.data.id })).status).toBe(200)
  expect((await api.post(`/employees/${employee.body.data.id}/status`, { status: 'TERMINATED' })).status).toBe(200)
  // One who is still at work and linked to nobody, for the picture of choosing whom to link.
  const free = await api.post('/employees', { employee_code: `${PREFIX}-F-${U}`, full_name: FREE_NAME, email: `${PREFIX.toLowerCase()}-f-${U}@e2e.test` })
  expect(free.status, JSON.stringify(free.body)).toBe(201)

  // The invitations, one of each state, with the link of each as the mail carried it.
  const fresh = await invite(api, EMAILS.fresh)
  links.fresh = await fresh.link
  const existing = await invite(api, OPEN_FOR_EXISTING)
  links.existing = await existing.link
  const expired = await invite(api, EMAILS.expired)
  links.expired = await expired.link
  expireInvitation(EMAILS.expired, TEAM_SLUG)
  const used = await invite(api, EMAILS.used)
  links.used = await used.link
  const guest = await (await browser.newContext({ locale: 'vi-VN' })).newPage()
  await acceptWith(guest, links.used, PASSWORD)
  await guest.context().close()
  const revoked = await invite(api, EMAILS.revoked)
  await revoked.link
  expect((await api.delete(`/invitations/${revoked.id}`)).status).toBe(204)
  await context.close()
})

test.afterAll(async ({ browser }) => {
  const context = await browser.newContext({ locale: 'vi-VN' })
  const page = await context.newPage()
  await signInTo(page, TEAM_OWNER_EMAIL)
  await clean(apiOf(page))
  await context.close()
})

const invalid = heading('Lời mời không dùng được')

const SCREENS: Screen[] = [
  {
    name: 'members-list',
    full: true,
    open: (page) => asOwner(page, '/members'),
    ready: async (page) => {
      await heading('Thành viên')(page)
      await expect(rowOf(page, DEPT_EMAIL)).toContainText('Do nghỉ việc')
      await expect(rowOf(page, TEAM.member.email)).toContainText('Tạm khoá thủ công')
      await expect(rowOf(page, EMAILS.fresh)).toContainText('Đã mời')
    },
  },
  {
    name: 'members-empty',
    open: (page) => asOwner(page, '/members?search=khong-co-ai-mang-ten-nay'),
    ready: async (page) => {
      await expect(page.getByText('Không có thành viên phù hợp')).toBeVisible()
    },
  },
  {
    name: 'members-suspend-confirm',
    open: async (page) => {
      await asOwner(page, `/members?search=${TEAM.hr.email}`)
      await page.getByRole('button', { name: `Tạm khoá ${TEAM.hr.name}` }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('alertdialog')).toContainText(`Tạm khoá ${TEAM.hr.name}?`)
    },
  },
  {
    name: 'members-link-picker',
    open: async (page) => {
      await asOwner(page, `/members?search=${TEAM.accountant.email}`)
      await page.getByRole('button', { name: `Liên kết nhân viên của ${TEAM.accountant.name}` }).click()
      await page.getByRole('dialog').getByLabel('Tìm nhân viên').fill(PREFIX)
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByRole('button', { name: `Liên kết với nhân viên ${FREE_NAME}` })).toBeVisible()
      // The one who left is shown too, and cannot be chosen.
      await expect(page.getByRole('dialog').getByRole('button', { name: `Nhân viên ${EMPLOYEE_NAME} đã nghỉ việc, không liên kết được` })).toBeDisabled()
    },
  },
  {
    name: 'members-link-linked',
    open: async (page) => {
      await asOwner(page, `/members?search=${DEPT_EMAIL}`)
      await page.getByRole('button', { name: /^Liên kết nhân viên của / }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog')).toContainText('đã liên kết với một nhân viên')
      await expect(page.getByRole('dialog').getByRole('button', { name: 'Gỡ liên kết' })).toBeVisible()
    },
  },
  {
    name: 'invitations-list',
    full: true,
    open: (page) => asOwner(page, '/members?tab=invitations'),
    ready: async (page) => {
      await expect(page.getByRole('tab', { name: 'Lời mời' })).toHaveAttribute('aria-selected', 'true')
      await expect(rowOf(page, EMAILS.fresh)).toContainText('Đang chờ')
      await expect(rowOf(page, EMAILS.expired)).toContainText('Hết hạn')
      await expect(rowOf(page, EMAILS.used)).toContainText('Đã chấp nhận')
      await expect(rowOf(page, EMAILS.revoked)).toContainText('Đã thu hồi')
    },
  },
  {
    name: 'invitations-error',
    open: async (page) => {
      await signInTo(page, TEAM_OWNER_EMAIL)
      await page.route(/\/api\/v1\/invitations\?/, (route) => route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: { code: 'server_error', message: 'x' } }) }))
      await page.goto('/members?tab=invitations')
    },
    ready: async (page) => {
      await expect(page.getByText('Không tải được danh sách lời mời')).toBeVisible({ timeout: 20_000 })
    },
  },
  {
    name: 'invitations-revoke-confirm',
    open: async (page) => {
      await asOwner(page, '/members?tab=invitations')
      await page.getByRole('button', { name: `Thu hồi lời mời của ${EMAILS.fresh}` }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('alertdialog')).toContainText(`Thu hồi lời mời của ${EMAILS.fresh}?`)
    },
  },
  {
    name: 'invite-dialog',
    open: async (page) => {
      await asOwner(page, '/members?tab=invitations')
      await page.getByRole('button', { name: 'Mời thành viên' }).click()
      await page.getByRole('dialog').getByLabel('Email của người 1').fill(EMAILS.list)
      await page.getByRole('dialog').getByLabel('Họ và tên của người 1').fill('Nguyễn Văn Khách')
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByRole('switch', { name: 'Member' })).toBeVisible()
      await expect(page.getByRole('dialog').getByRole('switch', { name: 'Liên kết với nhân viên có cùng email' })).toBeVisible()
    },
  },
  {
    name: 'invite-dialog-errors',
    open: async (page) => {
      await asOwner(page, '/members?tab=invitations')
      await page.getByRole('button', { name: 'Mời thành viên' }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByRole('button', { name: 'Thêm người' }).click()
      await dialog.getByLabel('Email của người 1').fill(TEAM.member.email)
      await dialog.getByLabel('Họ và tên của người 1').fill('Đã là thành viên')
      await dialog.getByLabel('Email của người 2').fill('khong-phai-email')
      await dialog.getByLabel('Họ và tên của người 2').fill('Sai địa chỉ')
      await dialog.getByRole('button', { name: 'Gửi 2 lời mời' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog')).toContainText('Email không hợp lệ.')
    },
  },
  {
    name: 'accept-new-account',
    open: async (page) => {
      await page.goto(links.fresh)
    },
    ready: async (page) => {
      await heading('Chấp nhận lời mời')(page)
      await expect(passwordFields(page)).toHaveCount(2)
    },
  },
  {
    name: 'accept-existing-account',
    open: async (page) => {
      await page.goto(links.existing)
    },
    ready: async (page) => {
      await heading('Chấp nhận lời mời')(page)
      await expect(passwordFields(page)).toHaveCount(0)
      await expect(page.getByRole('button', { name: 'Tham gia' })).toBeVisible()
    },
  },
  {
    name: 'accept-expired',
    open: async (page) => {
      await page.goto(links.expired)
    },
    ready: invalid,
  },
  {
    name: 'accept-used',
    open: async (page) => {
      await page.goto(links.used)
    },
    ready: invalid,
  },
  {
    name: 'accept-wrong-token',
    open: async (page) => {
      await page.goto('/accept-invitation?token=khong-co-token-nay')
    },
    ready: invalid,
  },
  {
    name: 'accept-wrong-account',
    open: async (page) => {
      await signInTo(page, TEAM_OWNER_EMAIL)
      await page.goto(links.fresh)
      await passwordFields(page).first().fill(PASSWORD)
      await passwordFields(page).last().fill(PASSWORD)
      await page.getByRole('button', { name: 'Tham gia' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('alert').filter({ hasText: 'đăng nhập bằng tài khoản khác' })).toBeVisible()
      await expect(page.getByRole('button', { name: 'Đăng xuất' })).toBeVisible()
    },
  },
  {
    name: 'accept-done',
    // A person is invited and accepts, each time, so every picture is of a joining that has just happened.
    open: async (page) => {
      const owner = await (await page.context().browser()!.newContext({ locale: 'vi-VN' })).newPage()
      await signInTo(owner, TEAM_OWNER_EMAIL)
      const email = mail(`done${extraAccepted.length}`)
      extraAccepted.push(email)
      const made = await invite(apiOf(owner), email)
      const link = await made.link
      await owner.context().close()
      await acceptWith(page, link, PASSWORD)
    },
    ready: async (page) => {
      await expect(page.getByText(/Bạn đã tham gia E2E e2e-team/)).toBeVisible()
    },
  },
  {
    name: 'members-forbidden',
    open: async (page) => {
      await signInTo(page, TEAM.accountant.email)
      await page.goto('/members')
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

test.describe('the screens of P2-11 on the real backend', () => {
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

      test(`${screen.name}, ${scheme}: picture, and nothing runs sideways`, async ({ page }, info) => {
        const width = info.project.use.viewport?.width ?? 0
        test.skip(scheme === 'dark' && !DARK_WIDTHS.includes(width), 'dark pictures at 375 and 1280 only')
        await visit(page, screen, scheme)
        // The page itself never scrolls sideways (a table may, inside its own box).
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
        expect(overflow).toBeLessThanOrEqual(0)
        mkdirSync(SHOT_DIR, { recursive: true })
        await page.screenshot({ path: `${SHOT_DIR}${screen.name}-${scheme}-${width}.png`, fullPage: screen.full === true })
      })
    }
  }
})
