import { expect, test, type Page } from '@playwright/test'
import { OWNER_EMAIL, OWNER_SLUGS, SOLO_EMAIL, SOLO_SLUG, TEAM, TEAM_OWNER_EMAIL, TEAM_SLUG, apiOf, basePassword, greeting, signIn, unique, workspaceName, type Api } from './support'

// Task P3-11 against the real backend: project workspaces and projects, the people in them, the refusals of the server as
// the screens tell them, what a member sees who is in nothing, and the links of the e-mails that name their workspace with
// ?tenant=. The workspaces and projects of a test carry the code prefix P311 and are deleted after it.

const [ALPHA, BETA] = OWNER_SLUGS
const PREFIX = 'P311-'

const heading = (page: Page, name: string) => expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true })
const row = (page: Page, text: string) => page.getByRole('row').filter({ hasText: text })
const dialog = (page: Page) => page.getByRole('dialog')
const confirming = (page: Page) => page.getByRole('alertdialog')
const said = (page: Page, text: string) => expect(page.getByText(text).first()).toBeVisible()

async function signInTo(page: Page, email: string): Promise<void> {
  await signIn(page, email, basePassword())
  await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
}

async function choose(page: Page, label: string, option: string): Promise<void> {
  await page.getByRole('combobox', { name: label, exact: true }).click()
  await page.getByRole('option', { name: option, exact: true }).click()
}

async function closeDialog(page: Page): Promise<void> {
  await dialog(page).getByRole('button', { name: 'Xong' }).click()
  await expect(dialog(page)).toHaveCount(0)
}

interface Made {
  id: string
  name: string
  code: string
}

async function makeWorkspace(api: Api, name: string): Promise<Made> {
  const code = `${PREFIX}${unique().toUpperCase()}`
  const made = await api.post('/project-workspaces', { name, code, description: null })
  expect(made.status, JSON.stringify(made.body)).toBe(201)
  return { id: made.body.data.id, name, code }
}

async function makeProject(api: Api, workspaceId: string, name: string): Promise<Made> {
  const code = `${PREFIX}${unique().toUpperCase()}`
  const made = await api.post('/projects', { workspace_id: workspaceId, name, code, description: null })
  expect(made.status, JSON.stringify(made.body)).toBe(201)
  return { id: made.body.data.id, name, code }
}

async function userIdOf(api: Api, email: string): Promise<string> {
  return ((await api.get(`/members?search=${encodeURIComponent(email)}`)).body.data as { id: string; email: string }[]).find((item) => item.email === email)!.id
}

// Projects first: a workspace that still has one is not deleted. Archived projects are in the list too when nothing is asked.
async function clean(api: Api): Promise<void> {
  for (const kind of ['projects', 'project-workspaces']) {
    const found = await api.get(`/${kind}?per_page=100&filter[q]=${PREFIX}`)
    expect(found.status).toBe(200)
    for (const item of found.body.data as { id: string; code: string }[]) {
      if (item.code.startsWith(PREFIX)) expect((await api.delete(`/${kind}/${item.id}`)).status).toBe(204)
    }
  }
}

test.describe('project workspaces and projects', () => {
  test.afterEach(async ({ browser }) => {
    const page = await (await browser.newContext({ locale: 'vi-VN' })).newPage()
    await signInTo(page, TEAM_OWNER_EMAIL)
    await clean(apiOf(page))
    await page.context().close()
  })

  test('the owner makes a workspace, is told a taken code, puts people in, changes a role and takes one out', async ({ page }) => {
    const u = unique()
    const name = `Không gian ${u}`
    const code = `${PREFIX}${u.toUpperCase()}`
    await signInTo(page, TEAM_OWNER_EMAIL)
    const taken = await makeWorkspace(apiOf(page), `Đã có ${u}`)

    await page.goto('/project-workspaces')
    await heading(page, 'Không gian dự án')
    await button(page, 'Tạo không gian').first().click()
    await dialog(page).getByRole('textbox', { name: 'Tên', exact: true }).fill(name)
    const codeField = dialog(page).getByRole('textbox', { name: 'Mã', exact: true })
    // Typed in small letters, sent in capitals, and refused by the server.
    await codeField.fill(taken.code.toLowerCase())
    await dialog(page).getByRole('button', { name: 'Tạo không gian' }).click()
    await expect(dialog(page)).toContainText('Mã này đã được một không gian khác dùng.')
    await codeField.fill(code)
    await dialog(page).getByRole('button', { name: 'Tạo không gian' }).click()

    await heading(page, name)
    await expect(page).toHaveURL(/\/project-workspaces\/[0-9a-f-]{36}\?tab=members$/)
    await expect(row(page, '(bạn)')).toContainText('Chủ không gian')

    await button(page, 'Thêm người').click()
    await dialog(page).getByRole('searchbox', { name: 'Tìm theo họ tên' }).fill(TEAM.member.name)
    await dialog(page).getByRole('button', { name: `Thêm ${TEAM.member.name}`, exact: true }).click()
    await expect(dialog(page).getByText('Đã thêm: Thành viên')).toBeVisible()
    // The dialog stays: the next one goes in with another role.
    await choose(page, 'Vai trò của người được thêm', 'Người xem')
    await dialog(page).getByRole('searchbox', { name: 'Tìm theo họ tên' }).fill(TEAM.admin.name)
    await dialog(page).getByRole('button', { name: `Thêm ${TEAM.admin.name}`, exact: true }).click()
    await expect(dialog(page).getByText('Đã thêm: Người xem')).toBeVisible()
    await closeDialog(page)
    await expect(row(page, TEAM.member.name)).toContainText('Thành viên')
    await expect(row(page, TEAM.admin.name)).toContainText('Người xem')
    // Only names: no address of anyone is on the page.
    await expect(page.getByRole('table')).not.toContainText('@')

    await button(page, `Đổi vai trò của ${TEAM.admin.name}`).click()
    await choose(page, 'Vai trò', 'Thành viên')
    await dialog(page).getByRole('button', { name: 'Lưu thay đổi' }).click()
    await said(page, `${TEAM.admin.name} giờ có vai trò Thành viên`)
    await expect(row(page, TEAM.admin.name)).toContainText('Thành viên')

    await button(page, `Đưa ${TEAM.admin.name} ra khỏi không gian`).click()
    await confirming(page).getByRole('button', { name: 'Đưa ra' }).click()
    await said(page, `Đã đưa ${TEAM.admin.name} ra khỏi không gian`)
    await expect(row(page, TEAM.admin.name)).toHaveCount(0)
  })

  test('the last owner of a workspace cannot leave it or step down, and is told why', async ({ page }) => {
    await signInTo(page, TEAM_OWNER_EMAIL)
    const workspace = await makeWorkspace(apiOf(page), `Một chủ ${unique()}`)
    await page.goto(`/project-workspaces/${workspace.id}?tab=members`)

    await button(page, 'Rời không gian').click()
    await confirming(page).getByRole('button', { name: 'Rời không gian' }).click()
    await said(page, 'Không gian phải còn ít nhất một chủ đang hoạt động.')

    await page.getByRole('button', { name: /^Đổi vai trò của / }).click()
    await choose(page, 'Vai trò', 'Người xem')
    await dialog(page).getByRole('button', { name: 'Lưu thay đổi' }).click()
    await expect(dialog(page).getByRole('alert')).toContainText('Không gian phải còn ít nhất một chủ đang hoạt động.')
    await dialog(page).getByRole('button', { name: 'Huỷ' }).click()
    await page.reload()
    await expect(row(page, '(bạn)')).toContainText('Chủ không gian')
  })

  test('a project is made, edited, moved through its statuses, archived, restored and deleted; the workspace goes only after it', async ({ page }) => {
    const u = unique()
    await signInTo(page, TEAM_OWNER_EMAIL)
    const workspace = await makeWorkspace(apiOf(page), `Vòng đời ${u}`)
    const code = `${PREFIX}${u.toUpperCase()}`
    const status = page.getByRole('definition').first()

    await page.goto(`/project-workspaces/${workspace.id}`)
    await button(page, 'Tạo dự án').first().click()
    await dialog(page).getByRole('textbox', { name: 'Tên', exact: true }).fill(`Dự án ${u}`)
    await dialog(page).getByRole('textbox', { name: 'Mã', exact: true }).fill(code)
    await dialog(page).getByRole('button', { name: 'Tạo dự án' }).click()
    await heading(page, `Dự án ${u}`)
    await expect(page).toHaveURL(/\/projects\/[0-9a-f-]{36}$/)
    await expect(status).toHaveText('Lên kế hoạch')

    const move = async (step: string, now: string) => {
      await button(page, 'Đổi trạng thái').click()
      await page.getByRole('menuitem', { name: step, exact: true }).click()
      await expect(status).toHaveText(now)
    }
    await move('Bắt đầu dự án', 'Đang hoạt động')
    await move('Tạm dừng', 'Tạm dừng')
    await move('Tiếp tục dự án', 'Đang hoạt động')
    await move('Đánh dấu hoàn thành', 'Hoàn thành')
    await move('Mở lại dự án', 'Đang hoạt động')

    await button(page, 'Sửa').click()
    const name = `Dự án đổi tên ${u}`
    await dialog(page).getByRole('textbox', { name: 'Tên', exact: true }).fill(name)
    await dialog(page).getByRole('button', { name: 'Lưu thay đổi' }).click()
    await heading(page, name)

    await button(page, 'Thao tác khác').click()
    await page.getByRole('menuitem', { name: 'Lưu trữ', exact: true }).click()
    await confirming(page).getByRole('button', { name: 'Lưu trữ' }).click()
    await expect(status).toHaveText('Đã lưu trữ')
    await expect(page.getByText('Khôi phục sẽ đưa về trạng thái Đang hoạt động.')).toBeVisible()
    for (const gone of ['Đổi trạng thái', 'Sửa', 'Thêm người']) await expect(button(page, gone)).toHaveCount(0)

    // Out of the list until it is asked for, and the choice is in the address.
    await page.goto(`/projects?filter[q]=${code}`)
    await expect(page.getByText('Không có dự án khớp')).toBeVisible()
    await choose(page, 'Trạng thái', 'Đã lưu trữ')
    await expect(row(page, name)).toBeVisible()
    await page.reload()
    await expect(row(page, name)).toBeVisible()

    // An archived project still holds its workspace.
    await page.goto(`/project-workspaces/${workspace.id}`)
    await button(page, 'Xoá').click()
    await confirming(page).getByRole('button', { name: 'Xoá không gian' }).click()
    await said(page, 'Không gian vẫn còn dự án')

    await page.goto(`/projects?filter[q]=${code}&filter[status]=ARCHIVED`)
    await button(page, `Khôi phục dự án ${name}`).click()
    await said(page, `Đã khôi phục dự án ${name}`)
    await choose(page, 'Trạng thái', 'Chưa lưu trữ')
    await expect(row(page, name)).toContainText('Đang hoạt động')
    await button(page, `Xoá dự án ${name}`).click()
    await confirming(page).getByRole('button', { name: 'Xoá dự án' }).click()
    await expect(row(page, name)).toHaveCount(0)

    await page.goto(`/project-workspaces/${workspace.id}`)
    await button(page, 'Xoá').click()
    await confirming(page).getByRole('button', { name: 'Xoá không gian' }).click()
    await expect(page).toHaveURL(/\/project-workspaces$/)
    await said(page, `Đã xoá không gian ${workspace.name}`)
  })

  test('a project archived by someone else while the page is open: the change is refused and explained', async ({ page }) => {
    await signInTo(page, TEAM_OWNER_EMAIL)
    const api = apiOf(page)
    const workspace = await makeWorkspace(api, `Đồng thời ${unique()}`)
    const project = await makeProject(api, workspace.id, `Đang mở ${unique()}`)
    await page.goto(`/projects/${project.id}`)
    await button(page, 'Sửa').click()
    await dialog(page).getByRole('textbox', { name: 'Tên', exact: true }).fill('Tên không kịp lưu')
    expect((await api.post(`/projects/${project.id}/archive`)).status).toBe(200)
    await dialog(page).getByRole('button', { name: 'Lưu thay đổi' }).click()
    await expect(dialog(page).getByRole('alert')).toContainText('Dự án đã được lưu trữ nên không sửa được.')
  })

  test('a member in nothing is told so; put in, they see only what they are in; a project takes only people of its workspace', async ({ page, browser }) => {
    const u = unique()
    await signInTo(page, TEAM_OWNER_EMAIL)
    const api = apiOf(page)
    const workspace = await makeWorkspace(api, `Phạm vi ${u}`)
    const project = await makeProject(api, workspace.id, `Được vào ${u}`)
    const hidden = await makeProject(api, workspace.id, `Không thấy ${u}`)

    const theirs = await (await browser.newContext({ locale: 'vi-VN', viewport: page.viewportSize() })).newPage()
    await signInTo(theirs, TEAM.member.email)
    await theirs.goto('/projects')
    await expect(theirs.getByText('Bạn chưa được thêm vào dự án nào.')).toBeVisible()
    await expect(button(theirs, 'Tạo dự án')).toHaveCount(0)
    await theirs.goto('/project-workspaces')
    await expect(theirs.getByText('Bạn chưa được thêm vào không gian nào.')).toBeVisible()
    await theirs.goto(`/projects/${project.id}`)
    await expect(theirs.getByText('Bạn không xem được dự án này')).toBeVisible()
    await expect(theirs.getByText(project.name)).toHaveCount(0)
    await theirs.goto(`/project-workspaces/${workspace.id}`)
    await expect(theirs.getByText('Bạn không xem được không gian này')).toBeVisible()

    // Not in the workspace: the project does not offer them.
    await page.goto(`/projects/${project.id}?tab=members`)
    await button(page, 'Thêm người').click()
    await dialog(page).getByRole('searchbox', { name: 'Tìm theo họ tên' }).fill(TEAM.member.name)
    await expect(dialog(page).getByText('Không tìm thấy ai trong không gian có tên này')).toBeVisible()
    await closeDialog(page)
    expect((await api.post(`/project-workspaces/${workspace.id}/members`, { user_id: await userIdOf(api, TEAM.member.email), role: 'VIEWER' })).status).toBe(201)
    await page.reload()
    await button(page, 'Thêm người').click()
    await dialog(page).getByRole('button', { name: `Thêm ${TEAM.member.name}`, exact: true }).click()
    await expect(dialog(page).getByText('Đã thêm: Thành viên')).toBeVisible()
    await closeDialog(page)

    await theirs.goto('/projects')
    await expect(row(theirs, project.name)).toBeVisible()
    await expect(row(theirs, hidden.name)).toHaveCount(0)
    await theirs.getByRole('link', { name: project.name }).click()
    await heading(theirs, project.name)
    await theirs.getByRole('tab', { name: 'Thành viên' }).click()
    await expect(row(theirs, TEAM.member.name)).toBeVisible()
    // A member of the project looks: nothing of the page changes it.
    for (const none of ['Đổi trạng thái', 'Sửa', 'Thao tác khác', 'Thêm người']) await expect(button(theirs, none)).toHaveCount(0)
    await theirs.context().close()
  })

  test('the accountant, who holds no project permission, has no menu for them and gets the 403 page', async ({ page }) => {
    await signInTo(page, TEAM.accountant.email)
    for (const path of ['/projects', '/project-workspaces']) {
      await page.goto(path)
      await heading(page, 'Bạn không có quyền xem trang này')
      await expect(page.locator(`a[href="${path}"]`)).toHaveCount(0)
    }
  })
})

test.describe('the links of the e-mails, which name their workspace with ?tenant=', () => {
  const tenantOf = (page: Page) => page.evaluate(() => sessionStorage.getItem('nexus.tenant'))

  async function enter(page: Page, slug: string): Promise<string> {
    await page.getByRole('button', { name: workspaceName(slug) }).click()
    await expect(page.getByText(greeting(slug))).toBeVisible()
    return (await tenantOf(page)) as string
  }

  // A project in the second workspace of the owner, made and taken away by the owner in a window of their own.
  let beta: { tenant: string; project: Made }
  let alpha: string
  let soloTenant: string

  test.beforeEach(async ({ browser }) => {
    const page = await (await browser.newContext({ locale: 'vi-VN' })).newPage()
    await signIn(page, OWNER_EMAIL, basePassword())
    alpha = await enter(page, ALPHA)
    await page.goto('/workspaces')
    const tenant = await enter(page, BETA)
    const api = apiOf(page)
    const workspace = await makeWorkspace(api, `Thư ${unique()}`)
    beta = { tenant, project: await makeProject(api, workspace.id, `Dự án trong thư ${unique()}`) }
    await page.context().close()

    const other = await (await browser.newContext({ locale: 'vi-VN' })).newPage()
    await signIn(other, SOLO_EMAIL, basePassword())
    await expect(other.getByText(greeting(SOLO_SLUG))).toBeVisible()
    soloTenant = (await tenantOf(other)) as string
    await other.context().close()
  })

  test.afterEach(async ({ browser }) => {
    const page = await (await browser.newContext({ locale: 'vi-VN' })).newPage()
    await signIn(page, OWNER_EMAIL, basePassword())
    await enter(page, BETA)
    await clean(apiOf(page))
    await page.context().close()
  })

  // Every workspace the pages of a window named to the API, to see that a link never makes it name one it should not.
  function named(page: Page): Set<string> {
    const seen = new Set<string>()
    page.on('request', (request) => {
      const id = request.headers()['x-tenant-id']
      if (id !== undefined && request.url().includes('/api/v1/')) seen.add(id)
    })
    return seen
  }

  test('a link of another workspace of the person: this tab moves there first, another tab stays where it is', async ({ page, context }) => {
    await signIn(page, OWNER_EMAIL, basePassword())
    expect(await enter(page, ALPHA)).toBe(alpha)
    const other = await context.newPage()
    await other.goto('/workspaces')
    await enter(other, ALPHA)

    const asked: string[] = []
    page.on('request', (request) => {
      if (request.url().includes(`/api/v1/projects/${beta.project.id}`)) asked.push(request.headers()['x-tenant-id'] ?? '')
    })
    await page.goto(`/projects/${beta.project.id}?tenant=${beta.tenant}`)
    await heading(page, beta.project.name)
    expect(new URL(page.url()).search).toBe('')
    expect(await tenantOf(page)).toBe(beta.tenant)
    // The project was never asked for in the workspace the tab was in before.
    expect(asked.length).toBeGreaterThan(0)
    expect(new Set(asked)).toEqual(new Set([beta.tenant]))

    await other.reload()
    expect(await tenantOf(other)).toBe(alpha)
    await expect(other.getByText(greeting(ALPHA))).toBeVisible()
  })

  test('not signed in: the link lives through the sign-in and opens the project; the link of a task leads to its project', async ({ page }) => {
    const link = `/projects/${beta.project.id}/tasks/00000000-0000-4000-8000-000000000000?tenant=${beta.tenant}`
    await page.goto(link)
    await expect(page).toHaveURL(/\/login\?redirect=/)
    await page.getByLabel('Email').fill(OWNER_EMAIL)
    await page.locator('input[autocomplete="current-password"]').fill(basePassword())
    await page.getByRole('button', { name: 'Đăng nhập' }).click()
    await heading(page, beta.project.name)
    expect(new URL(page.url()).pathname + new URL(page.url()).search).toBe(`/projects/${beta.project.id}`)
    expect(await tenantOf(page)).toBe(beta.tenant)
  })

  test('a link of a workspace the person is not in: refused, and that workspace is never named to the API', async ({ page }) => {
    await signIn(page, OWNER_EMAIL, basePassword())
    await enter(page, ALPHA)
    const seen = named(page)
    await page.goto(`/projects/${beta.project.id}?tenant=${soloTenant}`)
    await heading(page, 'Bạn không mở được liên kết này')
    await expect(page.getByText(beta.project.name)).toHaveCount(0)
    expect(await tenantOf(page)).toBe(alpha)
    expect(seen.has(soloTenant)).toBe(false)
  })

  test('a value that is no workspace, or two of them: refused, and the person stays where they were', async ({ page }) => {
    await signIn(page, OWNER_EMAIL, basePassword())
    await enter(page, ALPHA)
    const seen = named(page)
    for (const query of ['tenant=khong-phai-uuid', 'tenant=', `tenant=${beta.tenant}&tenant=${alpha}`]) {
      await page.goto(`/projects?${query}`)
      await heading(page, 'Bạn không mở được liên kết này')
      expect(await tenantOf(page)).toBe(alpha)
    }
    expect([...seen].filter((id) => id !== alpha)).toEqual([])
    // The workspace they are in still works, and naming it only takes the hint out of the address.
    await page.goto(`/projects?tenant=${alpha}&filter[status]=ACTIVE`)
    await heading(page, 'Danh sách dự án')
    await expect.poll(() => new URL(page.url()).searchParams.has('tenant')).toBe(false)
    expect(new URL(page.url()).searchParams.get('filter[status]')).toBe('ACTIVE')
  })
})
