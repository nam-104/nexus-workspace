import { expect, test, type Page } from '@playwright/test'
import { TEAM, TEAM_SLUG, basePassword, greeting, signIn, unique } from './support'

// Task P2-09: what the department and position screens do against the real backend (P2-01, P2-02). Departments and positions
// are created, changed and deleted for real; every test deletes what it made. The accounts are those of the e2e command
// (support.ts, TEAM): the admin holds every department and position permission, the member only views (departments with
// scope OWN: with no employee linked yet, nothing is in reach), the HR manager views, creates and changes departments but
// may not delete them and has no position permission, the accountant has none of them.
// Not covered here: a department-wide scope (needs an employee linked to a user, P2-06) and the two refusals that need an
// employee (department_has_employees, position_in_use): they stay with the Vitest and mocked-browser tests until P2-03/06
// bring employees into the e2e command.

const heading = (page: Page, name: string) => expect(page.getByRole('heading', { level: 1, name })).toBeVisible()

async function signInTo(page: Page, email: string): Promise<void> {
  await signIn(page, email, basePassword())
  await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
}

// On a phone the menu is in a drawer: it is opened before its links are looked at.
async function openMenu(page: Page): Promise<void> {
  const toggle = page.getByRole('button', { name: 'Mở menu' })
  if (await toggle.isVisible()) await toggle.click()
}

async function openGroup(page: Page): Promise<void> {
  await openMenu(page)
  const group = page.getByRole('button', { name: 'Tổ chức', exact: true })
  if ((await group.getAttribute('aria-expanded')) !== 'true') await group.click()
}

const menuLink = (page: Page, name: string) => page.getByRole('link', { name, exact: true })
const treeItem = (page: Page, name: string) => page.getByRole('treeitem', { name: new RegExp(name) })
const rowMenu = (page: Page, name: string) => page.getByRole('button', { name: `Thao tác với phòng ban ${name}` })
const toast = (page: Page, text: string) => expect(page.getByText(text)).toBeVisible()

async function chooseAction(page: Page, name: string, action: string): Promise<void> {
  await rowMenu(page, name).click()
  await page.getByRole('menuitem', { name: action, exact: true }).click()
}

async function createDepartment(page: Page, name: string, code: string): Promise<void> {
  await page.getByRole('button', { name: 'Tạo phòng ban' }).first().click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Tên phòng ban').fill(name)
  await dialog.getByLabel('Mã phòng ban').fill(code)
  await dialog.getByRole('button', { name: 'Tạo phòng ban' }).click()
}

async function deleteDepartment(page: Page, name: string): Promise<void> {
  await chooseAction(page, name, 'Xoá')
  await page.getByRole('button', { name: 'Xoá phòng ban', exact: true }).click()
}

test.describe('the menu and the addresses follow the role', () => {
  test('the admin sees the group Tổ chức with both screens', async ({ page }) => {
    await signInTo(page, TEAM.admin.email)
    await openGroup(page)
    await expect(menuLink(page, 'Phòng ban')).toBeVisible()
    await expect(menuLink(page, 'Vị trí')).toBeVisible()
  })

  test('the member sees both, since departments and positions can be viewed', async ({ page }) => {
    await signInTo(page, TEAM.member.email)
    await openGroup(page)
    await expect(menuLink(page, 'Phòng ban')).toBeVisible()
    await expect(menuLink(page, 'Vị trí')).toBeVisible()
  })

  test('the HR manager sees Phòng ban only: there is no position permission in that role', async ({ page }) => {
    await signInTo(page, TEAM.hr.email)
    await openGroup(page)
    await expect(menuLink(page, 'Phòng ban')).toBeVisible()
    await expect(menuLink(page, 'Vị trí')).toHaveCount(0)
    await page.goto('/organization/positions')
    await heading(page, 'Bạn không có quyền xem trang này')
  })

  test('the accountant has no group, and the addresses answer with the 403 page', async ({ page }) => {
    await signInTo(page, TEAM.accountant.email)
    await openMenu(page)
    await expect(page.getByRole('button', { name: 'Tổ chức', exact: true })).toHaveCount(0)
    await page.goto('/organization/departments')
    await heading(page, 'Bạn không có quyền xem trang này')
    await page.goto('/organization/positions')
    await heading(page, 'Bạn không có quyền xem trang này')
  })
})

test.describe('departments, as the admin', () => {
  test('creates, nests, is refused for a duplicate code, a cycle and a branch with children, moves to the top and deletes', async ({ page }) => {
    const id = unique()
    const top = `Khối ${id}`
    const topCode = `T${id}`.toUpperCase()
    const child = `Phòng ${id}`
    const childCode = `C${id}`.toUpperCase()

    await signInTo(page, TEAM.admin.email)
    await page.goto('/organization/departments')
    await heading(page, 'Phòng ban')

    // A department at the top: the request names no parent.
    await createDepartment(page, top, topCode)
    await toast(page, `Đã tạo phòng ban ${top}`)
    await expect(treeItem(page, top)).toBeVisible()
    await expect(treeItem(page, top)).toHaveAttribute('aria-level', '1')

    // A department under it, from the menu of its row: the parent is already chosen.
    await chooseAction(page, top, 'Thêm phòng ban con')
    const dialog = page.getByRole('dialog')
    await expect(dialog.getByRole('combobox', { name: /Phòng ban cha/ })).toContainText(top)
    await dialog.getByLabel('Tên phòng ban').fill(child)
    await dialog.getByLabel('Mã phòng ban').fill(childCode)
    await dialog.getByRole('button', { name: 'Tạo phòng ban' }).click()
    await toast(page, `Đã tạo phòng ban ${child}`)
    await treeItem(page, top).focus()
    await page.keyboard.press('ArrowRight')
    await expect(treeItem(page, child)).toHaveAttribute('aria-level', '2')

    // The same code again: the real 409 lands on the code field, and what was typed stays.
    await page.getByRole('button', { name: 'Tạo phòng ban' }).first().click()
    await dialog.getByLabel('Tên phòng ban').fill(`Bản sao ${id}`)
    await dialog.getByLabel('Mã phòng ban').fill(topCode)
    await dialog.getByRole('button', { name: 'Tạo phòng ban' }).click()
    await expect(dialog.getByText('Mã này đã được phòng ban khác dùng')).toBeVisible()
    await expect(dialog.getByLabel('Mã phòng ban')).toHaveAttribute('aria-invalid', 'true')
    await expect(dialog.getByLabel('Tên phòng ban')).toHaveValue(`Bản sao ${id}`)
    await dialog.getByRole('button', { name: 'Huỷ' }).click()

    // A branch with a department in it is not deleted.
    await deleteDepartment(page, top)
    await toast(page, 'Phòng ban còn phòng ban con')

    // The server refuses a move under its own sub-department, and the dialog stays open to say why.
    await chooseAction(page, top, 'Chuyển')
    await dialog.getByRole('combobox', { name: 'Phòng ban cha mới' }).click()
    await page.getByRole('option', { name: new RegExp(child) }).click()
    await dialog.getByRole('button', { name: 'Chuyển' }).click()
    await expect(dialog.getByRole('alert')).toContainText('chính nó hoặc phòng ban con của nó')
    await expect(dialog).toBeVisible()
    await dialog.getByRole('button', { name: 'Huỷ' }).click()

    // To the top: parent_id is sent as null, and the tree shows it at the first level.
    await chooseAction(page, child, 'Chuyển')
    await dialog.getByRole('combobox', { name: 'Phòng ban cha mới' }).click()
    await page.getByRole('option', { name: 'Không có (phòng ban gốc)' }).click()
    const request = page.waitForRequest((req) => req.method() === 'POST' && /\/departments\/[^/]+\/move$/.test(req.url()))
    await dialog.getByRole('button', { name: 'Chuyển' }).click()
    const body = (await request).postDataJSON() as Record<string, unknown>
    expect(Object.hasOwn(body, 'parent_id')).toBe(true)
    expect(body.parent_id).toBeNull()
    await toast(page, `Đã chuyển phòng ban ${child}`)
    await expect(treeItem(page, child)).toHaveAttribute('aria-level', '1')

    // Both are empty now: they can be deleted, and their codes are free again.
    await deleteDepartment(page, child)
    await toast(page, `Đã xoá phòng ban ${child}`)
    await expect(treeItem(page, child)).toHaveCount(0)
    await deleteDepartment(page, top)
    await toast(page, `Đã xoá phòng ban ${top}`)
    await expect(treeItem(page, top)).toHaveCount(0)
  })

  test('the chart shows the same tree, is a tab kept in the address and has no editing button', async ({ page }) => {
    const id = unique()
    const top = `Sơ đồ ${id}`
    const child = `Nhánh ${id}`
    await signInTo(page, TEAM.admin.email)
    await page.goto('/organization/departments')
    await createDepartment(page, top, `S${id}`.toUpperCase())
    await toast(page, `Đã tạo phòng ban ${top}`)
    await chooseAction(page, top, 'Thêm phòng ban con')
    await page.getByRole('dialog').getByLabel('Tên phòng ban').fill(child)
    await page.getByRole('dialog').getByLabel('Mã phòng ban').fill(`N${id}`.toUpperCase())
    await page.getByRole('dialog').getByRole('button', { name: 'Tạo phòng ban' }).click()
    await toast(page, `Đã tạo phòng ban ${child}`)

    await page.getByRole('tab', { name: 'Sơ đồ' }).click()
    await expect(page).toHaveURL(/view=chart/)
    const chart = page.getByRole('region', { name: 'Sơ đồ tổ chức' })
    await expect(chart.getByText(top)).toBeVisible()
    await expect(chart.getByText(child)).toBeVisible()
    await expect(chart.getByRole('button', { name: /^Thao tác/ })).toHaveCount(0)

    await page.reload()
    await expect(page.getByRole('tab', { name: 'Sơ đồ' })).toHaveAttribute('aria-selected', 'true')
    await expect(page.getByRole('region', { name: 'Sơ đồ tổ chức' }).getByText(child)).toBeVisible()

    await page.getByRole('tab', { name: 'Cây' }).click()
    await deleteDepartment(page, child)
    await toast(page, `Đã xoá phòng ban ${child}`)
    await deleteDepartment(page, top)
    await toast(page, `Đã xoá phòng ban ${top}`)
  })

  test('a dialog opened from a row menu leaves the page usable, and the focus goes back to the row', async ({ page }) => {
    const id = unique()
    const name = `Focus ${id}`
    await signInTo(page, TEAM.admin.email)
    await page.goto('/organization/departments')
    await createDepartment(page, name, `F${id}`.toUpperCase())
    await toast(page, `Đã tạo phòng ban ${name}`)
    await chooseAction(page, name, 'Sửa')
    await expect(page.getByRole('dialog').getByLabel('Tên phòng ban')).toHaveValue(name)
    await page.keyboard.press('Escape')
    await expect(page.getByRole('dialog')).toHaveCount(0)
    expect(await page.evaluate(() => getComputedStyle(document.body).pointerEvents)).not.toBe('none')
    await expect(rowMenu(page, name)).toBeFocused()
    await deleteDepartment(page, name)
    await toast(page, `Đã xoá phòng ban ${name}`)
  })
})

test.describe('departments, as other roles', () => {
  test('the member sees what the scope reaches (nothing yet), says so and can do nothing', async ({ page }) => {
    await signInTo(page, TEAM.member.email)
    await page.goto('/organization/departments')
    await heading(page, 'Phòng ban')
    await expect(page.getByText('Bạn chỉ thấy các phòng ban trong phạm vi của mình')).toBeVisible()
    await expect(page.getByText('Không có phòng ban nào trong phạm vi của bạn')).toBeVisible()
    await expect(page.getByRole('button', { name: 'Tạo phòng ban' })).toHaveCount(0)
  })

  test('the HR manager can add, change and move but not delete', async ({ page }) => {
    const id = unique()
    const name = `Nhân sự ${id}`
    await signInTo(page, TEAM.hr.email)
    await page.goto('/organization/departments')
    await createDepartment(page, name, `H${id}`.toUpperCase())
    await toast(page, `Đã tạo phòng ban ${name}`)
    await rowMenu(page, name).click()
    await expect(page.getByRole('menuitem', { name: 'Thêm phòng ban con' })).toBeVisible()
    await expect(page.getByRole('menuitem', { name: 'Sửa', exact: true })).toBeVisible()
    await expect(page.getByRole('menuitem', { name: 'Chuyển' })).toBeVisible()
    await expect(page.getByRole('menuitem', { name: 'Xoá' })).toHaveCount(0)
    await page.keyboard.press('Escape')

    // The department is cleaned up by the admin, who may delete.
    await page.context().clearCookies()
    await page.evaluate(() => sessionStorage.clear())
    await signInTo(page, TEAM.admin.email)
    await page.goto('/organization/departments')
    await deleteDepartment(page, name)
    await toast(page, `Đã xoá phòng ban ${name}`)
  })
})

test.describe('positions', () => {
  test('the admin creates with a numeric level, is refused for a duplicate code, filters by the exact code and deletes', async ({ page }) => {
    const id = unique()
    const name = `Vị trí ${id}`
    const code = `P${id}`.toUpperCase()

    await signInTo(page, TEAM.admin.email)
    await page.goto('/organization/positions')
    await heading(page, 'Vị trí')

    const create = async (positionName: string, positionCode: string, level: string) => {
      await page.getByRole('button', { name: 'Tạo vị trí' }).first().click()
      const dialog = page.getByRole('dialog')
      await dialog.getByLabel('Tên vị trí').fill(positionName)
      await dialog.getByLabel('Mã vị trí').fill(positionCode)
      await dialog.getByLabel('Cấp bậc').fill(level)
      await dialog.getByRole('button', { name: 'Tạo vị trí' }).click()
    }

    // A level out of range never leaves the browser.
    let sent = 0
    page.on('request', (req) => {
      if (req.method() === 'POST' && req.url().endsWith('/api/v1/positions')) sent++
    })
    await create(name, code, '100')
    await expect(page.getByRole('dialog').getByText('Cấp bậc phải là số nguyên từ 1 đến 99')).toBeVisible()
    expect(sent).toBe(0)

    // The level goes as a number: the real endpoint refuses the text "5" (integer:strict).
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api/v1/positions'))
    await page.getByRole('dialog').getByLabel('Cấp bậc').fill('5')
    await page.getByRole('dialog').getByRole('button', { name: 'Tạo vị trí' }).click()
    const body = (await request).postDataJSON() as { level: unknown }
    expect(typeof body.level).toBe('number')
    await toast(page, `Đã tạo vị trí ${name}`)
    await expect(page.getByRole('row', { name: new RegExp(name) })).toContainText('5')

    // The real 409 on the same code lands on the code field.
    await create(`Bản sao ${id}`, code, '3')
    await expect(page.getByRole('dialog').getByText('Mã này đã được vị trí khác dùng')).toBeVisible()
    await expect(page.getByRole('dialog').getByLabel('Mã vị trí')).toHaveAttribute('aria-invalid', 'true')
    await page.getByRole('dialog').getByRole('button', { name: 'Huỷ' }).click()

    // The filter matches the whole code only, whatever the case it is typed in; the address keeps it through F5.
    await page.getByLabel('Lọc theo mã vị trí').fill(code.toLowerCase())
    await expect(page.getByLabel('Lọc theo mã vị trí')).toHaveValue(code)
    await expect(page).toHaveURL(new RegExp(`filter(%5B|\\[)code(%5D|\\])=${code}`))
    await expect(page.getByRole('row', { name: new RegExp(name) })).toBeVisible()
    await page.reload()
    await expect(page.getByLabel('Lọc theo mã vị trí')).toHaveValue(code)
    await expect(page.getByRole('row', { name: new RegExp(name) })).toBeVisible()
    await page.getByLabel('Lọc theo mã vị trí').fill(code.slice(0, -1))
    await expect(page.getByText('Không có vị trí khớp')).toBeVisible()
    await page.getByLabel('Lọc theo mã vị trí').fill(code)

    // Only the level changed: only the level is sent.
    await page.getByRole('button', { name: `Sửa vị trí ${name}` }).click()
    const patch = page.waitForRequest((req) => req.method() === 'PATCH' && /\/positions\/[^/]+$/.test(req.url()))
    await page.getByRole('dialog').getByLabel('Cấp bậc').fill('7')
    await page.getByRole('dialog').getByRole('button', { name: 'Lưu thay đổi' }).click()
    expect((await patch).postDataJSON()).toEqual({ level: 7 })
    await toast(page, `Đã cập nhật vị trí ${name}`)
    await expect(page.getByRole('row', { name: new RegExp(name) })).toContainText('7')

    await page.getByRole('button', { name: `Xoá vị trí ${name}` }).click()
    await page.getByRole('button', { name: 'Xoá vị trí', exact: true }).click()
    await toast(page, `Đã xoá vị trí ${name}`)
    await expect(page.getByText('Không có vị trí khớp')).toBeVisible()
  })

  test('the member sees the list and has no way to change it', async ({ page }) => {
    await signInTo(page, TEAM.member.email)
    await page.goto('/organization/positions')
    await heading(page, 'Vị trí')
    await expect(page.getByRole('button', { name: 'Tạo vị trí' })).toHaveCount(0)
    await expect(page.getByRole('button', { name: /^(Sửa|Xoá) vị trí/ })).toHaveCount(0)
  })

  test('the sort on the level goes into the address and the list follows', async ({ page }) => {
    await signInTo(page, TEAM.admin.email)
    await page.goto('/organization/positions')
    await page.getByRole('button', { name: /Cấp bậc/ }).click()
    await expect(page).toHaveURL(/sort=level/)
    await page.getByRole('button', { name: /Cấp bậc/ }).click()
    await expect(page).toHaveURL(/sort=-level/)
    await expect(page.getByRole('table')).toBeVisible()
  })
})
