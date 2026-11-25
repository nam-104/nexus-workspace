import { expect, request, test, type Page } from '@playwright/test'
import { TEAM, TEAM_OWNER_EMAIL, TEAM_SLUG, basePassword, greeting, signIn, unique, type TeamRole } from './support'

// Task P1-15, step 15.6: what the screens of P1-15 do against the real backend. Roles, members and tokens are changed
// for real and put back; the workspace is the one of the e2e command (support.ts, TEAM), whose members hold one role each.
// Not run in CI yet (the real-backend job is a gate of P1-16): it needs Postgres, Redis, Mailpit and the Laravel server.

const heading = (page: Page, name: string) => expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
const row = (page: Page, code: string) => page.locator(`[data-permission="${code}"]`)
const changeRoles = (page: Page, name: string) => page.getByRole('button', { name: `Đổi vai trò của ${name}` })

async function signInTo(page: Page, email: string): Promise<void> {
  await signIn(page, email, basePassword())
  await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
}

// On a phone the menu is in a drawer: it is opened before its links are looked at.
async function openMenu(page: Page): Promise<void> {
  const toggle = page.getByRole('button', { name: 'Mở menu' })
  if (await toggle.isVisible()) await toggle.click()
}

const menuLink = (page: Page, name: string) => page.getByRole('link', { name, exact: true })

const ENTRIES = ['Thành viên', 'Token tích hợp', 'Vai trò và quyền', 'Cài đặt'] as const

// What each account sees in the menu: the owner and the admin everything; the built-in member and the HR manager the
// members and the settings; the accountant (who may not list members) the settings only.
const MENU: Record<'owner' | TeamRole, readonly (typeof ENTRIES)[number][]> = {
  owner: ENTRIES,
  admin: ENTRIES,
  member: ['Thành viên', 'Cài đặt'],
  hr: ['Thành viên', 'Cài đặt'],
  accountant: ['Cài đặt'],
}

const EMAIL: Record<'owner' | TeamRole, string> = {
  owner: TEAM_OWNER_EMAIL,
  admin: TEAM.admin.email,
  member: TEAM.member.email,
  hr: TEAM.hr.email,
  accountant: TEAM.accountant.email,
}

test.describe('the menu and the pages follow the role', () => {
  for (const [who, shown] of Object.entries(MENU) as Array<['owner' | TeamRole, readonly (typeof ENTRIES)[number][]]>) {
    test(`${who}: sees ${shown.join(', ')}`, async ({ page }) => {
      await signInTo(page, EMAIL[who])
      await openMenu(page)
      for (const entry of ENTRIES) {
        if (shown.includes(entry)) await expect(menuLink(page, entry)).toBeVisible()
        else await expect(menuLink(page, entry)).toHaveCount(0)
      }
    })
  }

  test('a member who types the address of the roles gets the 403 page', async ({ page }) => {
    await signInTo(page, TEAM.member.email)
    await page.goto('/roles')
    await heading(page, 'Bạn không có quyền xem trang này')
  })

  test('the accountant, who may not list members, gets the 403 page for the members', async ({ page }) => {
    await signInTo(page, TEAM.accountant.email)
    await page.goto('/members')
    await heading(page, 'Bạn không có quyền xem trang này')
  })

  test('the admin opens the roles', async ({ page }) => {
    await signInTo(page, TEAM.admin.email)
    await page.goto('/roles')
    await heading(page, 'Vai trò và quyền')
    await expect(page.getByRole('link', { name: 'Quản lý nhân sự' })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Kế toán' })).toBeVisible()
  })
})

test.describe('workspace settings', () => {
  test('the owner reads the profile, with no field to change', async ({ page }) => {
    await signInTo(page, TEAM_OWNER_EMAIL)
    await page.goto('/settings')
    await heading(page, 'Cài đặt không gian làm việc')
    const profile = page.getByRole('region', { name: 'Thông tin không gian làm việc' })
    await expect(profile).toContainText(`E2E ${TEAM_SLUG}`)
    await expect(profile).toContainText(TEAM_SLUG)
    await expect(profile).toContainText('Chủ sở hữu')
    await expect(profile).toContainText('Đang hoạt động')
    await expect(profile.locator('input, textarea, select, button')).toHaveCount(0)
  })

  test('a member reads the profile as a member', async ({ page }) => {
    await signInTo(page, TEAM.member.email)
    await page.goto('/settings')
    await expect(page.getByRole('region', { name: 'Thông tin không gian làm việc' })).toContainText('Thành viên')
  })
})

test.describe('roles', () => {
  test('creating a role, granting it a permission, finding it granted after a reload, and deleting it', async ({ page }) => {
    const name = `Kho ${unique()}`
    await signInTo(page, TEAM_OWNER_EMAIL)
    await page.goto('/roles')
    await heading(page, 'Vai trò và quyền')

    await page.getByRole('button', { name: 'Tạo vai trò' }).click()
    await page.getByRole('dialog').getByLabel('Tên vai trò').fill(name)
    await page.getByRole('dialog').getByRole('button', { name: 'Tạo vai trò' }).click()
    await expect(page).toHaveURL(/\/roles\/[0-9a-f-]{36}$/)
    await heading(page, name)

    await page.getByRole('button', { name: 'Chỉnh sửa quyền' }).click()
    await row(page, 'member.view').getByRole('switch').check()
    await page.getByRole('button', { name: 'Lưu thay đổi' }).click()
    await expect(page.getByText('Đã lưu quyền của vai trò.')).toBeVisible()

    await page.reload()
    await heading(page, name)
    await page.getByRole('button', { name: 'Chỉnh sửa quyền' }).click()
    await expect(row(page, 'member.view').getByRole('switch')).toBeChecked()
    await expect(row(page, 'role.delete').getByRole('switch')).not.toBeChecked()
    await page.getByRole('button', { name: 'Huỷ chỉnh sửa' }).click()

    await page.getByRole('button', { name: 'Xoá vai trò' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Xoá vai trò' }).click()
    await expect(page).toHaveURL(/\/roles$/)
    await expect(page.getByText(`Đã xoá vai trò ${name}.`)).toBeVisible()
    await expect(page.getByRole('link', { name })).toHaveCount(0)
  })

  test('a role still held by someone cannot be deleted, and the person is told why', async ({ page }) => {
    await signInTo(page, TEAM_OWNER_EMAIL)
    await page.goto('/roles')
    await page.getByRole('link', { name: 'Kế toán' }).click()
    await heading(page, 'Kế toán')
    await page.getByRole('button', { name: 'Xoá vai trò' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Xoá vai trò' }).click()
    await expect(page.getByText('vẫn còn thành viên đang giữ vai trò này')).toBeVisible()
    await expect(page).toHaveURL(/\/roles\/[0-9a-f-]{36}$/)
  })
})

test.describe('members', () => {
  // A locked row keeps its button, disabled, and its accessible name is the reason it is locked.
  test('a person cannot change their own roles, the others can be changed', async ({ page }) => {
    await signInTo(page, TEAM_OWNER_EMAIL)
    await page.goto('/members')
    await heading(page, 'Thành viên')
    await expect(page.getByText(TEAM.hr.email)).toBeVisible()
    await expect(page.getByRole('button', { name: 'Bạn không thể tự thay đổi vai trò của chính mình' })).toBeDisabled()
    await expect(changeRoles(page, TEAM.member.name)).toBeEnabled()
    await expect(changeRoles(page, TEAM.hr.name)).toBeEnabled()
  })

  test('the owner of the workspace cannot be changed by the admin', async ({ page }) => {
    await signInTo(page, TEAM.admin.email)
    await page.goto('/members')
    await heading(page, 'Thành viên')
    await expect(page.getByRole('button', { name: 'Chủ sở hữu không đổi vai trò ở đây' })).toBeDisabled()
    await expect(page.getByRole('button', { name: 'Bạn không thể tự thay đổi vai trò của chính mình' })).toBeDisabled()
    await expect(changeRoles(page, TEAM.member.name)).toBeEnabled()
  })

  test('the owner gives a member a role and takes it back', async ({ page }) => {
    await signInTo(page, TEAM_OWNER_EMAIL)
    await page.goto('/members')
    await heading(page, 'Thành viên')
    const who = TEAM.member.name

    try {
      await changeRoles(page, who).click()
      await expect(page.getByRole('dialog').getByRole('switch', { name: 'Member', exact: true })).toBeChecked()
      await page.getByRole('dialog').getByRole('switch', { name: 'Kế toán', exact: true }).check()
      await page.getByRole('dialog').getByRole('button', { name: 'Lưu vai trò' }).click()
      await expect(page.getByText(`Đã cập nhật vai trò của ${who}`)).toBeVisible()

      await page.reload()
      await changeRoles(page, who).click()
      await expect(page.getByRole('dialog').getByRole('switch', { name: 'Kế toán', exact: true })).toBeChecked()
      await expect(page.getByRole('dialog').getByRole('switch', { name: 'Member', exact: true })).toBeChecked()
    } finally {
      await page.goto('/members')
      await changeRoles(page, who).click()
      const accounting = page.getByRole('dialog').getByRole('switch', { name: 'Kế toán', exact: true })
      if (await accounting.isChecked()) {
        await accounting.uncheck()
        await page.getByRole('dialog').getByRole('button', { name: 'Lưu vai trò' }).click()
        await expect(page.getByText(`Đã cập nhật vai trò của ${who}`)).toBeVisible()
      }
    }
  })

  test('the admin cannot give the Admin role: only the owner can', async ({ page }) => {
    await signInTo(page, TEAM.admin.email)
    await page.goto('/members')
    await changeRoles(page, TEAM.member.name).click()
    await expect(page.getByRole('dialog').getByRole('switch', { name: 'Admin', exact: true })).toBeDisabled()
  })

  test('the owner can give the Admin role', async ({ page }) => {
    await signInTo(page, TEAM_OWNER_EMAIL)
    await page.goto('/members')
    await changeRoles(page, TEAM.member.name).click()
    await expect(page.getByRole('dialog').getByRole('switch', { name: 'Admin', exact: true })).toBeEnabled()
  })
})

test.describe('integration tokens', () => {
  const ABILITY = 'Đọc thông tin không gian làm việc'

  test('a token is shown once, works against the API, and stops working when it is revoked', async ({ page }) => {
    const name = `ERP ${unique()}`
    await signInTo(page, TEAM_OWNER_EMAIL)
    // The workspace the application is working in, as it keeps it for its own requests (X-Tenant-ID).
    const tenantId = await page.evaluate(() => sessionStorage.getItem('nexus.tenant'))
    expect(tenantId).toMatch(/^[0-9a-f-]{36}$/)

    await page.goto('/integration-tokens')
    await heading(page, 'Token tích hợp')
    await page.getByRole('button', { name: 'Tạo token' }).first().click()
    await page.getByRole('dialog').getByLabel('Tên token').fill(name)
    await page.getByRole('dialog').getByRole('switch', { name: ABILITY, exact: true }).check()
    await page.getByRole('dialog').getByRole('button', { name: 'Tạo token' }).click()

    const shown = page.getByRole('dialog').getByTestId('issued-token')
    await expect(shown).toHaveText(/^[0-9a-f-]+\|\S+$/)
    const secret = (await shown.innerText()).trim()

    // Escape and a click outside leave the secret where it is.
    await page.keyboard.press('Escape')
    await expect(shown).toBeVisible()
    await page.getByRole('dialog').getByRole('button', { name: 'Tôi đã lưu token' }).click()
    await expect(page.getByRole('dialog')).toHaveCount(0)
    await expect(page.getByText(name, { exact: true })).toBeVisible()

    // A client with no cookie, as another system would call: only the token identifies it.
    const outside = await request.newContext({ baseURL: 'http://localhost:5173' })
    // Accept: application/json, as an API client sends it (without it a refused token is answered 500, see docs/evidence/P1-15).
    const call = () => outside.get('/api/v1/ping-tenant', { headers: { Accept: 'application/json', Authorization: `Bearer ${secret}`, 'X-Tenant-ID': tenantId as string } })
    const before = await call()
    expect(before.status()).toBe(200)
    expect(((await before.json()) as { data: { tenant_id: string } }).data.tenant_id).toBe(tenantId)

    await page.getByRole('button', { name: `Thu hồi token ${name}` }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Thu hồi' }).click()
    await expect(page.getByText(`Đã thu hồi token ${name}`)).toBeVisible()
    await expect(page.getByText(name, { exact: true })).toHaveCount(0)

    expect((await call()).status()).toBe(401)
    await outside.dispose()
  })

  test('a person who may not manage tokens has no entry and lands on the 403 page', async ({ page }) => {
    await signInTo(page, TEAM.hr.email)
    await page.goto('/integration-tokens')
    await heading(page, 'Bạn không có quyền xem trang này')
  })
})

test.describe('the error page and the offline strip', () => {
  test('the error page offers to reload and to go home', async ({ page }) => {
    await page.goto('/500')
    await heading(page, 'Đã có sự cố')
    await expect(page.getByRole('button', { name: 'Tải lại trang' })).toBeVisible()
    await expect(page.getByRole('link', { name: 'Về trang chủ' })).toHaveAttribute('href', '/')
  })

  test('losing the network shows the strip and keeps the page; getting it back says so', async ({ page, context }) => {
    await signInTo(page, TEAM_OWNER_EMAIL)
    await context.setOffline(true)
    const strip = page.getByRole('status').filter({ hasText: 'ngoại tuyến' })
    await expect(strip).toBeVisible()
    await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
    await context.setOffline(false)
    await expect(strip).toBeHidden()
    await expect(page.getByText('Đã kết nối lại.')).toBeVisible()
  })
})
