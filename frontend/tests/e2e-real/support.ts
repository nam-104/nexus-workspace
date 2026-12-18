import { execFileSync } from 'node:child_process'
import { fileURLToPath } from 'node:url'
import { expect, type Page } from '@playwright/test'

// Helpers of the tests that run against the real backend. Everything the application does not offer a screen for
// (creating workspaces, ending a membership, reading a mail) goes through the same doors a person or an operator has:
// the two e2e artisan commands and the Mailpit HTTP API.

const BACKEND_DIR = fileURLToPath(new URL('../../../backend/', import.meta.url))
const MAILPIT = process.env.MAILPIT_URL ?? 'http://localhost:8025'

export const OWNER_EMAIL = 'owner@e2e.test'
export const SOLO_EMAIL = 'solo@e2e.test'
export const OWNER_SLUGS = ['e2e-alpha', 'e2e-beta'] as const
export const SOLO_SLUG = 'e2e-solo'

// P1-15: one workspace with an owner and a member of each kind, to see what each role can reach. The owner has this one
// workspace only, so signing in leads straight into it. The names of the members come from their addresses (the e2e
// command registers "hr@..." as "Hr"). Built-in roles carry their English names ("Admin", "Member"); the two custom roles
// are created by the command with their Vietnamese ones.
export const TEAM_SLUG = 'e2e-team'
export const TEAM_OWNER_EMAIL = 'team-owner@e2e.test'
export const TEAM = {
  admin: { email: 'admin@e2e.test', name: 'Admin', roles: 'admin' },
  member: { email: 'member@e2e.test', name: 'Member', roles: 'member' },
  hr: { email: 'hr@e2e.test', name: 'Hr', roles: 'hr_manager' },
  accountant: { email: 'accountant@e2e.test', name: 'Accountant', roles: 'accountant' },
} as const
export type TeamRole = keyof typeof TEAM

// The password of the test accounts comes from the environment, never from the code: the tests choose it through the
// reset link, like a person would.
export function basePassword(): string {
  const value = process.env.E2E_USER_PASSWORD
  if (value === undefined || value.length < 12) throw new Error('Set E2E_USER_PASSWORD (at least 12 characters) to run the tests against the real backend.')
  return value
}

export const nextPassword = (suffix: string): string => `${basePassword()}-${suffix}`

export const unique = (): string => `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`

export function artisan(...args: string[]): string {
  return execFileSync('php', ['artisan', ...args], { cwd: BACKEND_DIR, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
}

export const seed = (email: string, ...slugs: string[]): string => artisan('e2e:seed', email, ...slugs)

// The workspace of P1-15 with its four members, each holding the role named in TEAM (running it again changes nothing).
export const seedTeam = (): string =>
  artisan('e2e:seed', TEAM_OWNER_EMAIL, TEAM_SLUG, ...Object.values(TEAM).map((member) => `--member=${member.email}:${member.roles}`))
export const revoke = (email: string, slug: string): string => artisan('e2e:revoke-membership', email, slug)
// Lets the open invitation of an address lapse at once (P2-11).
export const expireInvitation = (email: string, slug: string): string => artisan('e2e:expire-invitation', email, slug)

interface MailSummary {
  ID: string
  Created: string
  To: Array<{ Address: string }>
}

// The link of the newest mail to an address that has one in the shape asked for, once it has arrived (mail goes out after
// the response).
async function mailLinkFor(email: string, since: number, shape: RegExp, what: string): Promise<string> {
  let link: string | null = null
  await expect
    .poll(
      async () => {
        const found = (await (await fetch(`${MAILPIT}/api/v1/search?query=${encodeURIComponent(`to:${email}`)}`)).json()) as { messages: MailSummary[] }
        const fresh = found.messages.filter((message) => Date.parse(message.Created) >= since - 2000)
        for (const message of fresh) {
          const detail = (await (await fetch(`${MAILPIT}/api/v1/message/${message.ID}`)).json()) as { Text: string }
          const match = shape.exec(detail.Text)
          if (match !== null) {
            link = match[0]
            return true
          }
        }
        return false
      },
      { message: `${what} to ${email}`, timeout: 20_000, intervals: [250, 500, 1000] },
    )
    .toBe(true)
  return link as unknown as string
}

export const resetLinkFor = (email: string, since: number): Promise<string> => mailLinkFor(email, since, /https?:\/\/\S+\/reset-password\?\S+/, 'a reset mail')

// The link to accept an invitation, from the mail the invited person was sent.
export const invitationLinkFor = (email: string, since: number): Promise<string> => mailLinkFor(email, since, /https?:\/\/\S+\/accept-invitation\?\S+/, 'an invitation mail')

export async function mailCountFor(email: string): Promise<number> {
  const found = (await (await fetch(`${MAILPIT}/api/v1/search?query=${encodeURIComponent(`to:${email}`)}`)).json()) as { messages_count: number }
  return found.messages_count
}

const passwordFields = (page: Page) => page.locator('input[autocomplete="new-password"]')

// Opens the link of a mail and chooses a password on the reset screen.
export async function choosePassword(page: Page, link: string, password: string): Promise<void> {
  await page.goto(link)
  await expect(page.getByRole('heading', { level: 1, name: 'Đặt lại mật khẩu' })).toBeVisible()
  await passwordFields(page).first().fill(password)
  await passwordFields(page).last().fill(password)
  await page.getByRole('button', { name: 'Đặt lại mật khẩu' }).click()
  await expect(page).toHaveURL(/\/login/)
}

// Asks for a reset mail on the forgot-password screen and chooses the password from it: how an account that was only
// invited (or that forgot its password) gets one.
export async function setPasswordByMail(page: Page, email: string, password: string): Promise<void> {
  const since = Date.now()
  await page.goto('/forgot-password')
  await page.getByLabel('Email').fill(email)
  await page.getByRole('button', { name: 'Gửi liên kết' }).click()
  await expect(page.getByRole('heading', { level: 1, name: 'Kiểm tra email của bạn' })).toBeVisible()
  await choosePassword(page, await resetLinkFor(email, since), password)
}

export async function signIn(page: Page, email: string, password: string, path = '/login'): Promise<void> {
  await page.goto(path)
  await page.getByLabel('Email').fill(email)
  await page.locator('input[autocomplete="current-password"]').fill(password)
  await page.getByRole('button', { name: 'Đăng nhập' }).click()
}

// Ends the session of the page for good. The storage goes first (about:blank has no sessionStorage and throws), then
// the page leaves the app so that no request of it can plant the session cookie again, and only then are the cookies cleared.
export async function endSession(page: Page): Promise<void> {
  if (page.url() !== 'about:blank') await page.evaluate(() => sessionStorage.clear())
  await page.goto('about:blank')
  await page.context().clearCookies()
}

export const workspaceName = (slug: string): string => `E2E ${slug}`
export const greeting = (slug: string): string => `Chào mừng đến ${workspaceName(slug)}`

// P2-10: a member who holds a role of department scope, to look at the list as someone whose reach is one department.
export const DEPT_EMAIL = 'dept@e2e.test'
export const seedDepartmentMember = (): string => artisan('e2e:seed', TEAM_OWNER_EMAIL, TEAM_SLUG, `--member=${DEPT_EMAIL}:member`)

// Sanctum treats a request as the application's own (cookie session) only when it names the application as its origin, as a
// browser always does and a bare HTTP client does not.
const ORIGIN = 'http://localhost:5173'

export interface ApiAnswer {
  status: number
  body: any // eslint-disable-line @typescript-eslint/no-explicit-any -- the shape is the test's to check, call by call
}

// Asks the API from inside the signed-in browser session, as the person of the page is allowed to: the same cookies, the
// workspace of the page and the CSRF token the application would send. Used to prepare and to clean up data that the
// screens under test are then looked at with; what a test checks is done on the screen.
export function apiOf(page: Page) {
  async function call(method: string, path: string, data?: unknown): Promise<ApiAnswer> {
    const tenant = await page.evaluate(() => sessionStorage.getItem('nexus.tenant'))
    const cookies = await page.context().cookies()
    const xsrf = decodeURIComponent(cookies.find((cookie) => cookie.name === 'XSRF-TOKEN')?.value ?? '')
    const response = await page.request.fetch(`/api/v1${path}`, { method, data, headers: { Accept: 'application/json', Origin: ORIGIN, Referer: `${ORIGIN}/`, 'X-Tenant-ID': tenant ?? '', 'X-XSRF-TOKEN': xsrf } })
    const text = await response.text()
    return { status: response.status(), body: text === '' ? null : JSON.parse(text) }
  }
  return {
    get: (path: string) => call('GET', path),
    post: (path: string, data?: unknown) => call('POST', path, data),
    put: (path: string, data?: unknown) => call('PUT', path, data),
    patch: (path: string, data?: unknown) => call('PATCH', path, data),
    delete: (path: string) => call('DELETE', path),
  }
}
export type Api = ReturnType<typeof apiOf>
