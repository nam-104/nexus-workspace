import { expect, test, type Browser, type Page } from '@playwright/test'
import { TEAM, TEAM_OWNER_EMAIL, TEAM_SLUG, apiOf, basePassword, expireInvitation, greeting, invitationLinkFor, nextPassword, revoke, signIn, unique, type Api } from './support'

// Task P2-11: the members screen (members, invitations) and the page that accepts an invitation, against the real backend
// (P2-02 invitations, P2-07 suspension by an employee leaving, P2-11.1 suspension by hand). Mail is read from Mailpit, as the
// invited person would; what the screens offer no door for (letting an invitation lapse, taking a member out) goes through the
// e2e artisan commands. The data a test makes is taken away again. Accounts (support.ts, TEAM): the owner holds everything, the
// HR manager may view members (and so see the members tab alone), the member holds the defaults (no access to the screen).

const heading = (page: Page, name: string) => expect(page.getByRole('heading', { level: 1, name })).toBeVisible()
const toast = (page: Page, text: string | RegExp) => expect(page.getByText(text).first()).toBeVisible()
const row = (page: Page, text: string) => page.getByRole('row').filter({ hasText: text })
const FORBIDDEN = 'Bạn không có quyền xem trang này'
const INVALID = 'Lời mời không dùng được'
const passwordFields = (page: Page) => page.locator('input[autocomplete="new-password"]')

async function signInTo(page: Page, email: string, password = basePassword()): Promise<void> {
  await signIn(page, email, password)
  await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
}

async function asOwner(page: Page): Promise<Api> {
  await signInTo(page, TEAM_OWNER_EMAIL)
  return apiOf(page)
}

async function findMember(page: Page, text: string): Promise<void> {
  await page.goto('/members')
  await heading(page, 'Thành viên')
  await page.getByRole('searchbox', { name: 'Tìm thành viên' }).fill(text)
  await expect.poll(() => new URL(page.url()).searchParams.get('search')).toBe(text)
  await expect(row(page, text)).toBeVisible()
}

// A person in a window of their own, who has nothing to do with the session of the page that looks at the screens.
async function inOwnWindow(browser: Browser): Promise<Page> {
  return (await browser.newContext({ locale: 'vi-VN' })).newPage()
}

async function inviteByApi(api: Api, email: string, name: string): Promise<string> {
  const made = await api.post('/invitations', { email, full_name: name })
  expect(made.status, JSON.stringify(made.body)).toBe(201)
  return made.body.data.id
}

async function forget(api: Api, email: string): Promise<void> {
  const open = await api.get('/invitations?per_page=100&filter[status]=open')
  for (const item of (open.body?.data ?? []) as { id: string; email: string }[]) if (item.email === email) await api.delete(`/invitations/${item.id}`)
  const expired = await api.get('/invitations?per_page=100&filter[status]=expired')
  for (const item of (expired.body?.data ?? []) as { id: string; email: string }[]) if (item.email === email) await api.delete(`/invitations/${item.id}`)
}

// The page of the invitation: the password is chosen here when the account was made for the invitation.
async function acceptWith(page: Page, link: string, password: string): Promise<void> {
  await page.goto(link)
  await heading(page, 'Chấp nhận lời mời')
  await passwordFields(page).first().fill(password)
  await passwordFields(page).last().fill(password)
  await page.getByRole('button', { name: 'Tham gia' }).click()
  await expect(page).toHaveURL(/\/login/)
}

test.describe('who sees the members screen', () => {
  test('the accountant, who may neither view members nor invite, gets the 403 page on both addresses', async ({ page }) => {
    await signInTo(page, TEAM.accountant.email)
    await page.goto('/members')
    await heading(page, FORBIDDEN)
    await page.goto('/members?tab=invitations')
    await heading(page, FORBIDDEN)
  })

  test('the member, who may view members but not invite, sees the list without tabs and without the invite button', async ({ page }) => {
    await signInTo(page, TEAM.member.email)
    await page.goto('/members?tab=invitations')
    await heading(page, 'Thành viên')
    await expect(page.getByRole('tab')).toHaveCount(0)
    await expect(page.getByRole('button', { name: 'Mời thành viên' })).toHaveCount(0)
  })

  test('the HR manager, who may view members but not invite, sees the list alone: no tabs, and the address of the other tab shows the list', async ({ page }) => {
    await signInTo(page, TEAM.hr.email)
    await page.goto('/members?tab=invitations')
    await heading(page, 'Thành viên')
    await expect(page.getByRole('tab')).toHaveCount(0)
    await expect(page.getByRole('searchbox', { name: 'Tìm thành viên' })).toBeVisible()
    await expect(page.getByRole('button', { name: 'Mời thành viên' })).toHaveCount(0)
    // No actions column: the HR manager holds neither role.assign nor member.update here.
    await expect(page.getByRole('button', { name: /^Tạm khoá / })).toHaveCount(0)
  })

  test('the owner sees both tabs, and the tab is kept in the address', async ({ page }) => {
    await asOwner(page)
    await page.goto('/members')
    await expect(page.getByRole('tab')).toHaveText(['Thành viên', 'Lời mời'])
    await page.getByRole('tab', { name: 'Lời mời' }).click()
    await expect(page).toHaveURL(/tab=invitations/)
    await page.reload()
    await expect(page.getByRole('tab', { name: 'Lời mời' })).toHaveAttribute('aria-selected', 'true')
    await page.getByRole('tab', { name: 'Thành viên' }).click()
    await expect.poll(() => new URL(page.url()).searchParams.has('tab')).toBe(false)
  })
})

test.describe('inviting a person and their joining', () => {
  test('the owner invites from the screen, the person sets a password from the mail and signs in; the owner sees both ends', async ({ page, browser }) => {
    const u = unique()
    const email = `p211-${u}@e2e.test`
    const name = `Khách mời ${u}`
    const password = nextPassword(`p211-${u}`)
    const api = await asOwner(page)
    const since = Date.now()
    try {
      await page.goto('/members?tab=invitations')
      await page.getByRole('button', { name: 'Mời thành viên' }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByLabel('Email của người 1').fill(email)
      await dialog.getByLabel('Họ và tên của người 1').fill(name)
      await dialog.getByRole('switch', { name: 'Member' }).check()
      await dialog.getByRole('button', { name: 'Gửi 1 lời mời' }).click()
      await toast(page, 'Đã gửi 1 lời mời')
      await expect(row(page, email)).toContainText('Đang chờ')
      await expect(row(page, email)).toContainText('Member')

      // Inviting the same address again is refused in words, on its row.
      await page.getByRole('button', { name: 'Mời thành viên' }).click()
      await page.getByRole('dialog').getByLabel('Email của người 1').fill(email)
      await page.getByRole('dialog').getByLabel('Họ và tên của người 1').fill(name)
      await page.getByRole('dialog').getByRole('button', { name: 'Gửi 1 lời mời' }).click()
      await expect(page.getByRole('dialog')).toContainText('đã có lời mời đang chờ')
      await page.getByRole('dialog').getByRole('button', { name: 'Huỷ' }).click()

      // The person: nothing signed in, a window of their own. The page asks a password for an account made for the invitation.
      const link = await invitationLinkFor(email, since)
      const guest = await inOwnWindow(browser)
      await acceptWith(guest, link, password)
      await signInTo(guest, email, password)

      // The owner reads the screens again: the invitation has been accepted and the person is an active member with the role.
      await page.reload()
      await expect(row(page, email)).toContainText('Đã chấp nhận')
      await findMember(page, email)
      await expect(row(page, email)).toContainText('Đang hoạt động')
      await expect(row(page, email)).toContainText('Member')
      await guest.context().close()
    } finally {
      revoke(email, TEAM_SLUG)
      await forget(api, email)
    }
  })

  test('an address that is a member already is refused on its row, and the other rows still go', async ({ page }) => {
    const u = unique()
    const email = `p211-${u}@e2e.test`
    const api = await asOwner(page)
    try {
      await page.goto('/members?tab=invitations')
      await page.getByRole('button', { name: 'Mời thành viên' }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByRole('button', { name: 'Thêm người' }).click()
      await dialog.getByLabel('Email của người 1').fill(TEAM.member.email)
      await dialog.getByLabel('Họ và tên của người 1').fill('Đã là thành viên')
      await dialog.getByLabel('Email của người 2').fill(email)
      await dialog.getByLabel('Họ và tên của người 2').fill(`Người mới ${u}`)
      await dialog.getByRole('button', { name: 'Gửi 2 lời mời' }).click()
      await expect(dialog).toContainText('đã là thành viên của không gian làm việc')
      await expect(dialog).toContainText(`Đã gửi lời mời cho ${email}`)
      await expect(dialog).toContainText('Đã gửi 1 lời mời, còn 1 dòng chưa gửi được')
      await dialog.getByRole('button', { name: 'Huỷ' }).click()
      await expect(row(page, email)).toContainText('Đang chờ')
    } finally {
      await forget(api, email)
    }
  })
})

test.describe('an invitation that cannot be used', () => {
  test('a link with no token, or one that nobody knows, says it is no good', async ({ page }) => {
    await page.goto('/accept-invitation')
    await heading(page, INVALID)
    await page.goto('/accept-invitation?token=khong-co-token-nay')
    await heading(page, INVALID)
    await expect(page.getByText('đã hết hạn, đã được dùng hoặc đã bị thu hồi')).toBeVisible()
    await page.getByRole('link', { name: 'Về trang đăng nhập' }).click()
    await expect(page).toHaveURL(/\/login/)
  })

  test('an invitation that has lapsed is refused, the owner sends it again, the old link stays dead, the new one works once', async ({ page, browser }) => {
    const u = unique()
    const email = `p211-${u}@e2e.test`
    const password = nextPassword(`p211-${u}`)
    const api = await asOwner(page)
    try {
      const sentAt = Date.now()
      await inviteByApi(api, email, `Hết hạn ${u}`)
      const oldLink = await invitationLinkFor(email, sentAt)
      expireInvitation(email, TEAM_SLUG)

      const guest = await inOwnWindow(browser)
      await guest.goto(oldLink)
      await heading(guest, INVALID)

      await page.goto('/members?tab=invitations')
      await expect(row(page, email)).toContainText('Hết hạn')
      const resentAt = Date.now()
      await page.getByRole('button', { name: `Gửi lại lời mời cho ${email}` }).click()
      await toast(page, `Đã gửi lại lời mời cho ${email}`)
      await expect(row(page, email)).toContainText('Đang chờ')
      const newLink = await invitationLinkFor(email, resentAt)
      expect(newLink).not.toBe(oldLink)

      await guest.goto(oldLink)
      await heading(guest, INVALID)
      await acceptWith(guest, newLink, password)
      // Used: the same link again is as dead as a wrong one.
      await guest.goto(newLink)
      await heading(guest, INVALID)
      await page.reload()
      await expect(row(page, email)).toContainText('Đã chấp nhận')
      await expect(page.getByRole('button', { name: `Gửi lại lời mời cho ${email}` })).toHaveCount(0)
      await guest.context().close()
    } finally {
      revoke(email, TEAM_SLUG)
      await forget(api, email)
    }
  })

  test('a withdrawn invitation is dead, and the owner is asked before it is withdrawn', async ({ page, browser }) => {
    const u = unique()
    const email = `p211-${u}@e2e.test`
    const api = await asOwner(page)
    try {
      const sentAt = Date.now()
      await inviteByApi(api, email, `Thu hồi ${u}`)
      const link = await invitationLinkFor(email, sentAt)
      await page.goto('/members?tab=invitations')
      await page.getByRole('button', { name: `Thu hồi lời mời của ${email}` }).click()
      await expect(page.getByRole('alertdialog')).toContainText(`Thu hồi lời mời của ${email}?`)
      await page.getByRole('alertdialog').getByRole('button', { name: 'Huỷ' }).click()
      await expect(row(page, email)).toContainText('Đang chờ')
      await page.getByRole('button', { name: `Thu hồi lời mời của ${email}` }).click()
      await page.getByRole('alertdialog').getByRole('button', { name: 'Thu hồi' }).click()
      await toast(page, `Đã thu hồi lời mời của ${email}`)
      await expect(row(page, email)).toContainText('Đã thu hồi')
      const guest = await inOwnWindow(browser)
      await guest.goto(link)
      await heading(guest, INVALID)
      await guest.context().close()
    } finally {
      await forget(api, email)
    }
  })

  test('somebody signed in as another person is told the invitation is not theirs, and can sign out', async ({ page }) => {
    const u = unique()
    const email = `p211-${u}@e2e.test`
    const api = await asOwner(page)
    try {
      const sentAt = Date.now()
      await inviteByApi(api, email, `Không phải bạn ${u}`)
      const link = await invitationLinkFor(email, sentAt)
      await page.goto(link)
      await heading(page, 'Chấp nhận lời mời')
      await passwordFields(page).first().fill(nextPassword(`p211-${u}`))
      await passwordFields(page).last().fill(nextPassword(`p211-${u}`))
      await page.getByRole('button', { name: 'Tham gia' }).click()
      await expect(page.getByRole('alert').filter({ hasText: 'đăng nhập bằng tài khoản khác' })).toBeVisible()
      await page.getByRole('button', { name: 'Đăng xuất' }).click()
      await expect(page.getByRole('alert').filter({ hasText: 'đăng nhập bằng tài khoản khác' })).toHaveCount(0)
    } finally {
      await forget(api, email)
    }
  })
})

test.describe('suspending a member', () => {
  test('the next request of a suspended member is refused with 403 not_a_member at once, and is served again when they are let back', async ({ page, browser }) => {
    const owner = await asOwner(page)
    const member = await inOwnWindow(browser)
    try {
      await signInTo(member, TEAM.hr.email)
      const theirs = apiOf(member)
      expect((await theirs.get('/me/permissions')).status).toBe(200)

      await findMember(page, TEAM.hr.email)
      await expect(row(page, TEAM.hr.email)).toContainText('Đang hoạt động')
      await page.getByRole('button', { name: `Tạm khoá ${TEAM.hr.name}` }).click()
      await expect(page.getByRole('alertdialog')).toContainText(`Tạm khoá ${TEAM.hr.name}?`)
      await page.getByRole('alertdialog').getByRole('button', { name: 'Huỷ' }).click()
      expect((await theirs.get('/me/permissions')).status).toBe(200)

      await page.getByRole('button', { name: `Tạm khoá ${TEAM.hr.name}` }).click()
      await page.getByRole('alertdialog').getByRole('button', { name: 'Tạm khoá' }).click()
      await toast(page, `Đã tạm khoá ${TEAM.hr.name}`)
      await expect(row(page, TEAM.hr.email)).toContainText('Tạm khoá thủ công')

      const refused = await theirs.get('/me/permissions')
      expect(refused.status).toBe(403)
      expect(refused.body.error.code).toBe('not_a_member')
      expect((await theirs.get('/members')).status).toBe(403)

      await page.getByRole('button', { name: `Kích hoạt lại ${TEAM.hr.name}` }).click()
      await toast(page, `Đã kích hoạt lại ${TEAM.hr.name}`)
      await expect(row(page, TEAM.hr.email)).toContainText('Đang hoạt động')
      expect((await theirs.get('/me/permissions')).status).toBe(200)
      await member.reload()
      await expect(member.getByText(greeting(TEAM_SLUG))).toBeVisible()
    } finally {
      const list = await owner.get(`/members?search=${encodeURIComponent(TEAM.hr.email)}`)
      const found = (list.body?.data ?? []).find((item: { email: string }) => item.email === TEAM.hr.email)
      if (found?.membership_status === 'SUSPENDED') await owner.post(`/members/${found.id}/reactivate`, {})
      await member.context().close()
    }
  })

  test('the owner, the person themselves and an invited person cannot be suspended: the buttons are there, locked, and say why', async ({ page }) => {
    const u = unique()
    const email = `p211-${u}@e2e.test`
    const api = await asOwner(page)
    try {
      await inviteByApi(api, email, `Chưa nhận ${u}`)
      await page.goto('/members')
      await heading(page, 'Thành viên')
      await expect(page.getByRole('button', { name: 'Bạn không thể tự tạm khoá chính mình' })).toBeDisabled()
      await page.getByRole('searchbox', { name: 'Tìm thành viên' }).fill(email)
      await expect(row(page, email)).toBeVisible()
      await expect(row(page, email).getByRole('button', { name: 'Người này chưa nhận lời mời' }).first()).toBeDisabled()
      // The other owner-less rows are not locked: the HR manager can be suspended.
      await page.getByRole('searchbox', { name: 'Tìm thành viên' }).fill(TEAM.hr.email)
      await expect(row(page, TEAM.hr.email).getByRole('button', { name: `Tạm khoá ${TEAM.hr.name}` })).toBeEnabled()
    } finally {
      await forget(api, email)
    }
  })
})

test.describe('a member and their employee', () => {
  test('link, the employee leaves, the member is suspended for it, cannot be let back while linked, and is let back once unlinked', async ({ page }) => {
    const u = unique()
    const name = `Nhân viên P211 ${u}`
    const owner = await asOwner(page)
    const accountant = TEAM.accountant
    let employeeId = ''
    let userId = ''
    try {
      const made = await owner.post('/employees', { employee_code: `P211-${u}`, full_name: name, email: `p211-${u}@e2e.test` })
      expect(made.status, JSON.stringify(made.body)).toBe(201)
      employeeId = made.body.data.id

      await findMember(page, accountant.email)
      await page.getByRole('button', { name: `Liên kết nhân viên của ${accountant.name}` }).click()
      const dialog = page.getByRole('dialog')
      await dialog.getByLabel('Tìm nhân viên').fill(`P211-${u}`)
      await dialog.getByRole('button', { name: `Liên kết với nhân viên ${name}` }).click()
      await toast(page, `Đã liên kết ${accountant.name} với nhân viên ${name}`)
      userId = ((await owner.get(`/members?search=${encodeURIComponent(accountant.email)}`)).body.data[0] as { id: string }).id

      // The same employee cannot be given to another member: the server says so in words.
      await page.getByRole('searchbox', { name: 'Tìm thành viên' }).fill(TEAM.hr.email)
      await expect(row(page, TEAM.hr.email)).toBeVisible()
      await page.getByRole('button', { name: `Liên kết nhân viên của ${TEAM.hr.name}` }).click()
      await page.getByRole('dialog').getByLabel('Tìm nhân viên').fill(`P211-${u}`)
      await page.getByRole('dialog').getByRole('button', { name: `Liên kết với nhân viên ${name}` }).click()
      await expect(page.getByRole('dialog')).toContainText('đã liên kết với một thành viên khác')
      await page.getByRole('dialog').getByRole('button', { name: 'Đóng', exact: true }).last().click()

      // The employee leaves: the member is suspended for that reason, and the screen tells it from a suspension by hand.
      expect((await owner.post(`/employees/${employeeId}/status`, { status: 'TERMINATED' })).status).toBe(200)
      await findMember(page, accountant.email)
      await expect(row(page, accountant.email)).toContainText('Tạm khoá')
      await expect(row(page, accountant.email)).toContainText('Do nghỉ việc')

      // Not let back while the employee they are linked to has left.
      await page.getByRole('button', { name: `Kích hoạt lại ${accountant.name}` }).click()
      await toast(page, /Nhân viên mà thành viên này liên kết đã nghỉ việc/)
      // On a phone the message lies over the buttons of the row, and stays while the pointer is on it: close it, as a person would.
      await page.getByRole('button', { name: 'Đóng thông báo' }).click()
      await expect(row(page, accountant.email)).toContainText('Do nghỉ việc')

      // Unlinked, they are let back.
      await page.getByRole('button', { name: `Liên kết nhân viên của ${accountant.name}` }).click()
      await expect(page.getByRole('dialog')).toContainText('đã liên kết với một nhân viên')
      await page.getByRole('dialog').getByRole('button', { name: 'Gỡ liên kết' }).click()
      await page.getByRole('alertdialog').getByRole('button', { name: 'Gỡ liên kết' }).click()
      await toast(page, `Đã gỡ liên kết nhân viên của ${accountant.name}`)
      await page.getByRole('button', { name: `Kích hoạt lại ${accountant.name}` }).click()
      await toast(page, `Đã kích hoạt lại ${accountant.name}`)
      await expect(row(page, accountant.email)).toContainText('Đang hoạt động')
    } finally {
      if (userId !== '') {
        await owner.delete(`/members/${userId}/employee`)
        await owner.post(`/members/${userId}/reactivate`, {})
      }
      if (employeeId !== '') await owner.delete(`/employees/${employeeId}`)
    }
  })

  test('the link is offered only to a person who may also view employees, and the hidden action is not in the page at all', async ({ page }) => {
    await signInTo(page, TEAM.hr.email)
    await page.goto('/members')
    await heading(page, 'Thành viên')
    await expect(page.getByRole('button', { name: /^Liên kết nhân viên của/ })).toHaveCount(0)
  })
})
