import { expect, test, type Page } from '@playwright/test'
import { addPerson, cardOf, clean, columnOf, day, endOfColumn, expectSaved, finger, grabPoint, made, makeProject, makeTask, mouse, openBoard, savedOrder, signInTo, type Place } from './p3-12.support'
import { TEAM, TEAM_OWNER_EMAIL, apiOf, unique } from './support'

// Task P3-12 against the real backend: the list, the board and the sprints of a project. What a move, a filter or a sprint
// leads to is compared with what the API then says.

// Of this run alone, so that runs next to each other do not clean up one another's projects.
const PREFIX = `P312-${unique().toUpperCase()}-`

const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true })
const dialog = (page: Page) => page.getByRole('dialog')
const row = (page: Page, text: string) => page.getByRole('row').filter({ hasText: text })
const tab = (page: Page, name: string) => page.getByRole('tab', { name, exact: true })
const said = (page: Page, text: string) => expect(page.getByText(text).first()).toBeVisible()
const isPhone = (page: Page) => (page.viewportSize()?.width ?? 0) < 600

async function choose(page: Page, label: string, option: string): Promise<void> {
  await page.getByRole('combobox', { name: label, exact: true }).click()
  await page.getByRole('option', { name: option, exact: true }).click()
}

test.afterEach(async ({ browser }) => {
  const page = await (await browser.newContext({ locale: 'vi-VN' })).newPage()
  await signInTo(page, TEAM_OWNER_EMAIL)
  await clean(apiOf(page), PREFIX)
  await page.context().close()
})

test('the list: created by title, filtered, sorted and paged; the address keeps it all, and the board takes the filters', async ({ page }) => {
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  const place = await makeProject(api, PREFIX, 'Danh sách')
  for (let index = 1; index <= 21; index++) await makeTask(api, place, `Việc số ${String(index).padStart(2, '0')}`)
  const doing = await makeTask(api, place, 'Việc đang làm', { priority: 'URGENT' }, 'IN_PROGRESS')

  await page.goto(`/projects/${place.id}`)
  await expect(tab(page, 'Danh sách')).toHaveAttribute('aria-selected', 'true')
  await button(page, 'Tạo công việc').click()
  for (const title of ['Tạo nhanh một', 'Tạo nhanh hai']) {
    await dialog(page).getByRole('textbox', { name: 'Tên công việc' }).fill(title)
    await dialog(page).getByRole('button', { name: 'Tạo', exact: true }).click()
    await expect(dialog(page).getByRole('listitem').filter({ hasText: title })).toBeVisible()
  }
  await dialog(page).getByRole('button', { name: 'Xong' }).click()
  await expect(row(page, 'Tạo nhanh hai')).toContainText('Cần làm')

  await expect(page.getByText('Hiển thị 1–20 trên 24')).toBeVisible()
  await page.getByRole('columnheader', { name: 'Công việc' }).getByRole('button').click()
  await expect(page).toHaveURL(/sort=title/)
  await button(page, 'Trang sau').click()
  await expect(page.getByRole('rowheader')).toHaveCount(4)
  await expect(page.getByText('Hiển thị 21–24 trên 24')).toBeVisible()
  const last = await page.getByRole('rowheader').allTextContents()
  await page.reload()
  await expect(page.getByRole('rowheader')).toHaveText(last)

  await choose(page, 'Trạng thái', 'Đang làm')
  await expect(page.getByRole('rowheader')).toHaveText(['Việc đang làm'])
  await tab(page, 'Bảng').click()
  await expect(page.locator('[data-card]')).toHaveCount(1)
  await expect(cardOf(page, doing)).toBeVisible()
  await page.reload()
  await expect(page.locator('[data-card]')).toHaveCount(1)
  await button(page, 'Đặt lại').click()
  await expect(page.locator('[data-card]')).toHaveCount(24)
})

test('a mouse moves a card within its column and to another; the database has the same order, and the list the new status', async ({ page }) => {
  test.skip(isPhone(page), 'a finger does it on a phone')
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  const place = await makeProject(api, PREFIX, 'Kéo bằng chuột')
  const [a, b, c] = [await makeTask(api, place, 'Thẻ A'), await makeTask(api, place, 'Thẻ B'), await makeTask(api, place, 'Thẻ C')]
  const d = await makeTask(api, place, 'Thẻ D', {}, 'IN_PROGRESS')
  await openBoard(page, place)
  const hand = mouse(page)

  await hand.lift(await grabPoint(page, a))
  await hand.move(await grabPoint(page, c))
  await hand.drop()
  let saved = await expectSaved(page, api, place)
  expect(saved[place.columns.TODO!]).toEqual([b, c, a])

  await hand.lift(await grabPoint(page, b))
  let over = await grabPoint(page, d)
  await hand.move({ x: over.x, y: over.y - 30 })
  await hand.drop()
  saved = await expectSaved(page, api, place)
  expect(saved[place.columns.IN_PROGRESS!]).toEqual([b, d])

  // Behind the last card: it makes room first, so the hand follows it down.
  await hand.lift(await grabPoint(page, c))
  await hand.move(await grabPoint(page, d))
  over = await grabPoint(page, d)
  await hand.move({ x: over.x, y: over.y + 30 })
  await hand.drop()
  saved = await expectSaved(page, api, place)
  expect(saved[place.columns.IN_PROGRESS!]).toEqual([b, d, c])

  // Given up in the air: nothing is sent.
  const moves: string[] = []
  page.on('request', (request) => void (request.url().endsWith('/move') && moves.push(request.url())))
  await hand.lift(await grabPoint(page, a))
  await hand.move(await endOfColumn(page, place.columns.IN_PROGRESS!))
  await page.keyboard.press('Escape')
  await hand.drop()
  expect(await expectSaved(page, api, place)).toEqual(saved)
  expect(moves).toEqual([])

  await tab(page, 'Danh sách').click()
  await expect(row(page, 'Thẻ B')).toContainText('Đang làm')
})

test('a finger that rests on a card moves it, one that swipes only scrolls', async ({ page }) => {
  test.skip(!isPhone(page), 'the phone width only')
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  const place = await makeProject(api, PREFIX, 'Kéo bằng ngón tay')
  const [a, b, c] = [await makeTask(api, place, 'Thẻ A'), await makeTask(api, place, 'Thẻ B'), await makeTask(api, place, 'Thẻ C')]
  await openBoard(page, place)
  await columnOf(page, place.columns.TODO!).scrollIntoViewIfNeeded()
  const hand = await finger(page)
  const board = page.getByRole('region', { name: 'Bảng công việc' })

  await cardOf(page, a).evaluate((card) => card.scrollIntoView({ block: 'start' }))
  await page.evaluate(() => window.scrollBy(0, -90))
  const from = await grabPoint(page, a)
  await hand.swipe({ x: from.x + 150, y: from.y }, { x: from.x - 40, y: from.y })
  await expect.poll(() => board.evaluate((element) => element.scrollLeft)).toBeGreaterThan(20)
  expect((await savedOrder(api, place))[place.columns.TODO!]).toEqual([a, b, c])
  await board.evaluate((element) => element.scrollTo({ left: 0, behavior: 'instant' }))

  await hand.lift(await grabPoint(page, a))
  await hand.move(await grabPoint(page, b))
  await hand.drop()
  expect((await expectSaved(page, api, place))[place.columns.TODO!]).toEqual([b, a, c])

  // To the side: the board scrolls along to the columns that were out of sight.
  const start = await grabPoint(page, b)
  await hand.lift(start)
  await hand.move({ x: 350, y: start.y })
  await expect(columnOf(page, place.columns.IN_PROGRESS!).locator(`[data-card="${b}"]`)).not.toHaveCount(0)
  await hand.drop()
  const saved = await expectSaved(page, api, place)
  expect(saved[place.columns.TODO!]).toEqual([a, c])
})

test('the keyboard lifts, moves and puts down a card, and Escape gives it up', async ({ page }) => {
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  const place = await makeProject(api, PREFIX, 'Bàn phím')
  const [a, b] = [await makeTask(api, place, 'Thẻ A'), await makeTask(api, place, 'Thẻ B')]
  await openBoard(page, place)
  const grip = page.locator(`[data-grip="${a}"]`)
  await grip.focus()
  await page.keyboard.press('Enter')
  await expect(grip).toHaveAttribute('aria-pressed', 'true')
  await page.keyboard.press('ArrowRight')
  await expect(columnOf(page, place.columns.IN_PROGRESS!).locator(`[data-card="${a}"]`)).toBeVisible()
  await page.keyboard.press('Escape')
  expect((await expectSaved(page, api, place))[place.columns.TODO!]).toEqual([a, b])
  await expect(grip).toBeFocused()

  for (const key of ['Enter', 'ArrowDown', 'ArrowRight', 'ArrowRight', 'Enter']) await page.keyboard.press(key)
  const saved = await expectSaved(page, api, place)
  expect([saved[place.columns.TODO!], saved[place.columns.IN_REVIEW!]]).toEqual([[b], [a]])
  await expect(grip).toBeFocused()
  await expect(page.getByRole('status').filter({ hasText: 'Đã thả' })).toHaveCount(1)
})

test('the network goes while a card is moved: it goes back where it was, and the person is told', async ({ page }) => {
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  const place = await makeProject(api, PREFIX, 'Mất mạng')
  const [a, b] = [await makeTask(api, place, 'Thẻ A'), await makeTask(api, place, 'Thẻ B')]
  await openBoard(page, place)
  await page.route('**/api/v1/tasks/*/move', (route) => route.abort('internetdisconnected'))
  await page.locator(`[data-grip="${a}"]`).focus()
  for (const key of ['Enter', 'ArrowRight', 'Enter']) await page.keyboard.press(key)
  await said(page, 'Không kết nối được tới máy chủ')
  expect((await expectSaved(page, api, place))[place.columns.TODO!]).toEqual([a, b])

  // And works again once it is back.
  await page.unroute('**/api/v1/tasks/*/move')
  await page.locator(`[data-grip="${a}"]`).focus()
  for (const key of ['Enter', 'ArrowRight', 'Enter']) await page.keyboard.press(key)
  expect((await expectSaved(page, api, place))[place.columns.IN_PROGRESS!]).toEqual([a])
})

test('two browsers: a card someone else has moved is refused and shown where it is; moves at the same time keep one order', async ({ page, browser }) => {
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  const place = await makeProject(api, PREFIX, 'Hai người')
  await addPerson(api, place, TEAM.member.email, 'MEMBER')
  const cards: string[] = []
  for (const name of ['A', 'B', 'C', 'D']) cards.push(await makeTask(api, place, `Thẻ ${name}`))
  const [a, b, c, d] = cards as [string, string, string, string]
  const theirs = await (await browser.newContext({ locale: 'vi-VN', viewport: page.viewportSize() })).newPage()
  await signInTo(theirs, TEAM.member.email)
  await Promise.all([openBoard(page, place), openBoard(theirs, place)])
  await Promise.all([page, theirs].map((each) => expect(each.locator('[data-card]')).toHaveCount(4)))

  const press = async (who: Page, card: string, ...keys: string[]) => {
    await who.locator(`[data-grip="${card}"]`).focus()
    for (const key of ['Enter', ...keys, 'Enter']) await who.keyboard.press(key)
  }
  await press(theirs, a, 'ArrowRight')
  await expectSaved(theirs, api, place)
  await press(page, a, 'ArrowRight', 'ArrowRight')
  await said(page, 'vừa được người khác chuyển')
  const saved = await expectSaved(page, api, place)
  expect([saved[place.columns.IN_PROGRESS!], saved[place.columns.IN_REVIEW!]]).toEqual([[a], []])

  await Promise.all([press(page, b, 'ArrowRight'), press(theirs, d, 'ArrowRight')])
  await expect.poll(async () => (await savedOrder(api, place))[place.columns.TODO!]).toEqual([c])
  const both = await savedOrder(api, place)
  expect([...both[place.columns.IN_PROGRESS!]!].sort()).toEqual([a, b, d].sort())
  await Promise.all([page.reload(), theirs.reload()])
  await expectSaved(page, api, place)
  await expectSaved(theirs, apiOf(theirs), place)
  await theirs.context().close()
})

test('columns are added, renamed, ordered and deleted; the tasks of a deleted one go to its heir', async ({ page }) => {
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  const place = await makeProject(api, PREFIX, 'Cột')
  const task = await makeTask(api, place, 'Thẻ A')
  await openBoard(page, place)
  await button(page, 'Quản lý cột').click()
  await dialog(page).getByRole('textbox', { name: 'Tên cột' }).fill('Chờ kiểm thử')
  await choose(page, 'Trạng thái', 'Đang duyệt')
  await dialog(page).getByRole('button', { name: 'Thêm cột' }).click()
  await expect(dialog(page).getByRole('listitem').filter({ hasText: 'Chờ kiểm thử' })).toBeVisible()
  await dialog(page).getByRole('button', { name: 'Đổi tên cột Chờ kiểm thử' }).click()
  await dialog(page).getByRole('textbox', { name: 'Tên cột' }).first().fill('Kiểm thử')
  await dialog(page).getByRole('button', { name: 'Lưu thay đổi' }).click()
  await dialog(page).getByRole('button', { name: 'Đưa cột Kiểm thử lên trước' }).click()
  await expect(dialog(page).getByRole('status').filter({ hasText: 'Cột Kiểm thử giờ ở vị trí 5 trên 6.' })).toHaveCount(1)
  await dialog(page).getByRole('button', { name: 'Xong' }).click()

  const columns = (await api.get(`/projects/${place.id}/columns?per_page=100&sort=position`)).body.data as { id: string; name: string; status: string }[]
  const added = columns.find(({ name }) => name === 'Kiểm thử')!
  expect(columns.indexOf(added)).toBe(4)
  await page.getByRole('button', { name: /^Thao tác với / }).click()
  await page.getByRole('menuitem', { name: 'Chuyển tới cột' }).click()
  await dialog(page).getByRole('button', { name: /^Kiểm thử/ }).click()
  await expect(columnOf(page, added.id).locator(`[data-card="${task}"]`)).toHaveCount(1)

  await button(page, 'Quản lý cột').click()
  await dialog(page).getByRole('button', { name: 'Xoá cột Kiểm thử' }).click()
  await dialog(page).getByRole('button', { name: 'Xoá cột', exact: true }).click()
  await expect(columnOf(page, added.id)).toHaveCount(0)
  expect((await savedOrder(api, place))[place.columns.IN_REVIEW!]).toEqual([task])
})

test('who only looks, and everybody in an archived project, has nothing to drag or change', async ({ page, browser }) => {
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  const place = await makeProject(api, PREFIX, 'Chỉ xem')
  await addPerson(api, place, TEAM.member.email, 'VIEWER')
  const task = await makeTask(api, place, 'Thẻ A')
  await made(api, `/projects/${place.id}/sprints`, { name: 'Sprint 1', goal: null, start_date: day(0), end_date: day(6) })

  const nothing = async (who: Page) => {
    await openBoard(who, place)
    await expect(cardOf(who, task)).toBeVisible()
    await expect(who.locator('[data-grip]')).toHaveCount(0)
    for (const name of ['Quản lý cột', 'Tạo công việc']) await expect(button(who, name)).toHaveCount(0)
    const from = await grabPoint(who, task)
    await mouse(who).lift(from)
    await mouse(who).move({ x: from.x + 300, y: from.y })
    await mouse(who).drop()
    expect((await savedOrder(api, place))[place.columns.TODO!]).toEqual([task])
    await tab(who, 'Sprint').click()
    await expect(who.getByRole('heading', { name: 'Sprint 1' })).toBeVisible()
    for (const name of ['Tạo sprint', 'Bắt đầu Sprint 1', 'Thao tác khác với Sprint 1']) await expect(button(who, name)).toHaveCount(0)
  }
  const theirs = await (await browser.newContext({ locale: 'vi-VN', viewport: page.viewportSize() })).newPage()
  await signInTo(theirs, TEAM.member.email)
  await nothing(theirs)
  await theirs.context().close()
  await made(api, `/projects/${place.id}/archive`, undefined, 200)
  await nothing(page)
})

test('a sprint is planned, refused on days that are taken, started and completed; its burndown is the one of the API', async ({ page }) => {
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  const place = await makeProject(api, PREFIX, 'Sprint')
  await page.goto(`/projects/${place.id}?tab=sprints`)
  const create = async (name: string, start?: string, end?: string) => {
    await button(page, 'Tạo sprint').first().click()
    await dialog(page).getByRole('textbox', { name: 'Tên sprint' }).fill(name)
    if (start !== undefined) await dialog(page).getByLabel('Ngày bắt đầu').fill(start)
    if (end !== undefined) await dialog(page).getByLabel('Ngày kết thúc').fill(end)
    await dialog(page).getByRole('button', { name: 'Tạo sprint' }).click()
  }
  await create('Sprint một')
  await said(page, 'Đã tạo Sprint một')
  await create('Sprint hai', day(3), day(20))
  await expect(dialog(page).getByRole('alert')).toContainText('Ngày bị trùng với Sprint một')
  await dialog(page).getByLabel('Ngày bắt đầu').fill(day(14))
  await dialog(page).getByRole('button', { name: 'Tạo sprint' }).click()
  await said(page, 'Đã tạo Sprint hai')
  const sprints = (await api.get(`/projects/${place.id}/sprints?sort=start_date`)).body.data as { id: string; name: string; start_date: string; end_date: string }[]
  expect(sprints.map(({ name, start_date, end_date }) => [name, start_date, end_date])).toEqual([['Sprint một', day(0), day(13)], ['Sprint hai', day(14), day(20)]])
  const one = sprints[0]!
  const two = sprints[1]!

  const tasks = [await makeTask(api, place, 'Xong rồi', { sprint_id: one.id }), await makeTask(api, place, 'Còn dở 1', { sprint_id: one.id }), await makeTask(api, place, 'Còn dở 2', { sprint_id: one.id })]
  await button(page, 'Bắt đầu Sprint một').click()
  await page.getByRole('alertdialog').getByRole('button', { name: 'Bắt đầu sprint' }).click()
  await said(page, 'Còn 3 trên 3 công việc')
  await expect(button(page, 'Bắt đầu Sprint hai')).toBeDisabled()

  await made(api, `/tasks/${tasks[0]}/status`, { status: 'DONE' }, 200)
  await page.reload()
  await said(page, 'Còn 2 trên 3 công việc')
  await page.getByText('Bảng số').click()
  const zone = await page.evaluate(() => Intl.DateTimeFormat().resolvedOptions().timeZone)
  const burndown = (await api.get(`/projects/${place.id}/sprints/${one.id}/burndown?timezone=${encodeURIComponent(zone)}`)).body.data as { days: { total: number | null; remaining: number | null; ideal: number | null }[] }
  const number = (value: number | null) => (value === null ? '—Chưa có số liệu' : new Intl.NumberFormat('vi-VN', { maximumFractionDigits: 1 }).format(value))
  const cells = await page.locator('[data-sprint] tbody tr').evaluateAll((rows) => rows.map((line) => [...line.querySelectorAll('td')].map((cell) => cell.textContent!.trim())))
  expect(cells).toEqual(burndown.days.map((item) => [number(item.remaining), number(item.total), number(item.ideal)]))

  await page.getByRole('link', { name: 'Xem công việc của Sprint một' }).click()
  await expect(page.getByRole('rowheader')).toHaveCount(3)
  await tab(page, 'Sprint').click()
  await button(page, 'Đóng sprint').click()
  await expect(dialog(page)).toContainText('Còn 2 công việc chưa xong.')
  await dialog(page).getByRole('button', { name: 'Đóng sprint' }).click()
  await expect(dialog(page).getByRole('alert')).toContainText('Vui lòng chọn nơi chuyển')
  await choose(page, 'Chuyển công việc chưa xong đến', 'Sprint hai')
  await dialog(page).getByRole('button', { name: 'Đóng sprint' }).click()
  await said(page, 'Đã đóng Sprint một')
  const where = await Promise.all(tasks.map(async (id) => (await api.get(`/tasks/${id}`)).body.data.sprint_id as string))
  expect(where).toEqual([one.id, two.id, two.id])
  await button(page, 'Xem burndown của Sprint một').click()
  await said(page, 'Còn 2 trên 3 công việc lúc đóng')

  await button(page, 'Thao tác khác với Sprint hai').click()
  await page.getByRole('menuitem', { name: 'Xoá' }).click()
  await page.getByRole('alertdialog').getByRole('button', { name: 'Xoá sprint' }).click()
  await said(page, 'Đã xoá Sprint hai')
  expect((await api.get(`/tasks/${tasks[1]}`)).body.data.sprint_id).toBeNull()
})

// 240 cards, 200 of them in one column: read 50 at a time, scrolled to the last, and dragged while the frames are counted.
// The limits are loose on purpose (a shared machine); the numbers are printed for the evidence.
test('a board of 240 cards opens, scrolls to its last card and drags without freezing', async ({ page }) => {
  test.skip(isPhone(page), 'measured once, on the desktop')
  test.setTimeout(180_000)
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  const place: Place = await makeProject(api, PREFIX, 'Bảng lớn')
  for (let index = 1; index <= 200; index++) await makeTask(api, place, `Công việc số ${index} của bảng lớn`)
  for (let index = 1; index <= 40; index++) await makeTask(api, place, `Đang làm số ${index}`, {}, 'IN_PROGRESS')

  const from = Date.now()
  await openBoard(page, place)
  await expect(page.locator('[data-card]')).toHaveCount(90)
  const opened = Date.now() - from
  const todo = columnOf(page, place.columns.TODO!)
  const scrolling = Date.now()
  await expect
    .poll(async () => {
      await todo.getByRole('group').evaluate((area) => area.scrollTo(0, area.scrollHeight))
      return todo.locator('[data-card]').count()
    }, { timeout: 30_000, intervals: [50] })
    .toBe(200)
  const scrolled = Date.now() - scrolling
  await todo.getByRole('group').evaluate((area) => area.scrollTo(0, 0))

  const first = (await savedOrder(api, place))[place.columns.TODO!]![0]!
  const at = await grabPoint(page, first)
  await page.mouse.move(at.x, at.y)
  await page.evaluate(() => {
    const state = window as unknown as { frames: number[]; counting: boolean }
    state.frames = []
    state.counting = true
    let last = performance.now()
    const tick = (now: number) => {
      state.frames.push(now - last)
      last = now
      if (state.counting) requestAnimationFrame(tick)
    }
    requestAnimationFrame(tick)
  })
  const hand = mouse(page)
  await hand.lift(at)
  const target = await endOfColumn(page, place.columns.IN_PROGRESS!)
  for (let round = 0; round < 3; round++) {
    await hand.move({ x: target.x, y: at.y + 60 }, 40)
    await hand.move({ x: at.x, y: at.y + 200 }, 40)
  }
  await hand.move({ x: target.x, y: at.y + 60 }, 40)
  const frames = await page.evaluate(() => {
    const state = window as unknown as { frames: number[]; counting: boolean }
    state.counting = false
    return state.frames.slice(1).sort((a, b) => a - b)
  })
  await hand.drop()
  await expect.poll(async () => (await savedOrder(api, place))[place.columns.IN_PROGRESS!]!.includes(first)).toBe(true)
  await expect(columnOf(page, place.columns.IN_PROGRESS!).locator(`[data-card="${first}"]`)).toHaveCount(1)

  const share = (part: number) => Math.round(frames[Math.min(frames.length - 1, Math.floor(frames.length * part))]!)
  const measured = { openedMs: opened, scrolledMs: scrolled, frames: frames.length, medianMs: share(0.5), p95Ms: share(0.95), longestMs: share(1) }
  console.log(`P3-12 board of 240 cards: ${JSON.stringify(measured)}`)
  expect(measured.p95Ms).toBeLessThan(100)
  expect(measured.longestMs).toBeLessThan(1000)
})
