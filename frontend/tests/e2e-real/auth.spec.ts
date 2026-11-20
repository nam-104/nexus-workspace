import { expect, test, type Page } from '@playwright/test'
import { OWNER_EMAIL, OWNER_SLUGS, SOLO_EMAIL, SOLO_SLUG, basePassword, greeting, revoke, seed, signIn, unique, workspaceName } from './support'

// Task P1-14, step 14.4: the sign-in and workspace flows against the real backend (sessions, CSRF, tenants, mail).

const [ALPHA, BETA] = OWNER_SLUGS
const workspaceButton = (page: Page, slug: string) => page.getByRole('button', { name: new RegExp(workspaceName(slug)) })
const switcher = (page: Page) => page.getByRole('button', { name: /Không gian làm việc:/ })

async function chooseWorkspace(page: Page, slug: string): Promise<void> {
  await workspaceButton(page, slug).click()
  await expect(page.getByText(greeting(slug))).toBeVisible()
}

async function signInAsOwner(page: Page, path = '/login'): Promise<void> {
  await signIn(page, OWNER_EMAIL, basePassword(), path)
  await expect(page.getByRole('heading', { level: 1, name: 'Chọn không gian làm việc' })).toBeVisible()
}

test.describe('signing in', () => {
  test('a wrong password and an unknown address get the same answer', async ({ page }) => {
    await signIn(page, OWNER_EMAIL, `${basePassword()}-wrong`)
    const known = await page.getByRole('alert').first().innerText()
    expect(known).toBe('Email hoặc mật khẩu không chính xác.')

    await signIn(page, `nobody-${unique()}@e2e.test`, basePassword())
    await expect(page.getByRole('alert').first()).toHaveText(known)
    await expect(page).toHaveURL(/\/login/)
  })

  test('the right password opens the choice of workspace, with both workspaces of the owner', async ({ page }) => {
    await signInAsOwner(page)
    await expect(page.getByRole('list', { name: 'Danh sách không gian làm việc' }).getByRole('listitem')).toHaveCount(OWNER_SLUGS.length)
    await expect(workspaceButton(page, ALPHA)).toBeVisible()
    await expect(workspaceButton(page, BETA)).toBeVisible()
  })

  test('a person with one workspace goes straight into it', async ({ page }) => {
    await signIn(page, SOLO_EMAIL, basePassword())
    await expect(page.getByText(greeting(SOLO_SLUG))).toBeVisible()
    await expect(page).toHaveURL(/\/$/)
  })

  test('a signed-in person is sent away from the sign-in page', async ({ page }) => {
    await signInAsOwner(page)
    await chooseWorkspace(page, ALPHA)
    await page.goto('/login')
    await expect(page.getByText(greeting(ALPHA))).toBeVisible()
  })

  test('five wrong passwords in a row lock the form, with the wait shown once and in the form', async ({ page }) => {
    const email = `locked-${unique()}@e2e.test`
    for (let attempt = 0; attempt < 5; attempt++) {
      await signIn(page, email, 'a wrong password')
      await expect(page.getByRole('alert').first()).toHaveText('Email hoặc mật khẩu không chính xác.')
    }
    await signIn(page, email, 'a wrong password')
    await expect(page.getByRole('status')).toContainText('giây')
    await expect(page.getByRole('button', { name: 'Đăng nhập' })).toBeDisabled()
    // The wait is in the form; no second message floats over it.
    await expect(page.getByRole('region', { name: 'Thông báo' }).getByRole('listitem')).toHaveCount(0)
  })
})

test.describe('workspaces', () => {
  test('choose one, switch to the other in the top bar, and sign out', async ({ page }) => {
    await signInAsOwner(page)
    await chooseWorkspace(page, ALPHA)
    await expect(switcher(page)).toContainText(workspaceName(ALPHA))

    await switcher(page).click()
    await page.getByRole('menuitem', { name: workspaceName(BETA) }).click()
    await expect(page.getByText(greeting(BETA))).toBeVisible()
    expect(await page.evaluate(() => sessionStorage.getItem('nexus.tenant'))).not.toBeNull()

    // The menu of the person is there on every width; on the phone it is the same button.
    await page.getByRole('button', { name: /Nguyễn|E2E User/ }).click()
    await page.getByRole('menuitem', { name: 'Đăng xuất' }).click()
    await expect(page).toHaveURL(/\/login/)

    await page.goto('/')
    await expect(page).toHaveURL(/\/login/)
  })

  test('F5 keeps the workspace of the tab', async ({ page }) => {
    await signInAsOwner(page)
    await chooseWorkspace(page, BETA)
    await page.reload()
    await expect(page.getByText(greeting(BETA))).toBeVisible()
  })

  test('two tabs of one browser keep two workspaces, each after F5 too', async ({ page, context }) => {
    await signInAsOwner(page)
    await chooseWorkspace(page, ALPHA)

    const other = await context.newPage()
    await other.goto('/workspaces')
    await expect(other.getByRole('heading', { level: 1, name: 'Chọn không gian làm việc' })).toBeVisible()
    await chooseWorkspace(other, BETA)

    await page.reload()
    await other.reload()
    await expect(page.getByText(greeting(ALPHA))).toBeVisible()
    await expect(other.getByText(greeting(BETA))).toBeVisible()
    await expect(switcher(page)).toContainText(workspaceName(ALPHA))
    await expect(switcher(other)).toContainText(workspaceName(BETA))
  })

  test('a workspace the person was taken out of disappears on F5, and the other one can be chosen', async ({ page }) => {
    const slug = `e2e-gone-${unique()}`
    seed(OWNER_EMAIL, slug)
    await signInAsOwner(page)
    await chooseWorkspace(page, slug)

    revoke(OWNER_EMAIL, slug)
    await page.reload()

    await expect(page.getByRole('heading', { level: 1, name: 'Chọn không gian làm việc' })).toBeVisible()
    await expect(workspaceButton(page, slug)).toHaveCount(0)
    await chooseWorkspace(page, ALPHA)
  })

  test('a workspace taken away behind the person is refused by the server, who is told and asked to choose again', async ({ page }) => {
    const slug = `e2e-stale-${unique()}`
    seed(OWNER_EMAIL, slug)
    await signInAsOwner(page)
    await chooseWorkspace(page, ALPHA)

    // The list in the switcher still offers the workspace; the server no longer lets the person in.
    await switcher(page).click()
    await expect(page.getByRole('menuitem', { name: workspaceName(slug) })).toBeVisible()
    revoke(OWNER_EMAIL, slug)
    await page.getByRole('menuitem', { name: workspaceName(slug) }).click()

    await expect(page).toHaveURL(/\/workspaces\?.*reason=removed/)
    await expect(page.getByText('không còn là thành viên')).toBeVisible()
    await expect(workspaceButton(page, slug)).toHaveCount(0)
    await chooseWorkspace(page, BETA)
  })
})

test.describe('the session ends', () => {
  test('after the session is gone, a reload goes to sign-in and back to the page that was open', async ({ page, context }) => {
    await signInAsOwner(page)
    await chooseWorkspace(page, ALPHA)
    await page.goto('/403')
    await expect(page.getByRole('heading', { level: 1, name: 'Bạn không có quyền xem trang này' })).toBeVisible()

    await context.clearCookies()
    await page.reload()
    await expect(page).toHaveURL(/\/login\?redirect=(%2F|\/)403$/)

    await signIn(page, OWNER_EMAIL, basePassword(), '/login?redirect=%2F403')
    await expect(page.getByRole('heading', { level: 1, name: 'Bạn không có quyền xem trang này' })).toBeVisible()
  })

  test('while a page is open, the next request that finds the session gone sends the person to sign in', async ({ page, context }) => {
    await signInAsOwner(page)
    await chooseWorkspace(page, ALPHA)
    await page.goto('/403')
    await expect(page.getByRole('heading', { level: 1, name: 'Bạn không có quyền xem trang này' })).toBeVisible()

    await context.clearCookies()
    await page.getByRole('link', { name: 'Đổi không gian làm việc' }).click()
    await expect(page).toHaveURL(/\/login\?redirect=(%2F|\/)workspaces$/)
  })

  test('the redirect in the address cannot take the person to another site', async ({ page }) => {
    await signIn(page, SOLO_EMAIL, basePassword(), `/login?redirect=${encodeURIComponent('https://evil.example/steal')}`)
    await expect(page.getByText(greeting(SOLO_SLUG))).toBeVisible()
    expect(new URL(page.url()).origin).toBe('http://localhost:5173')
  })
})
