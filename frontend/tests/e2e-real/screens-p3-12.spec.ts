import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'
import { addPerson, cardOf, clean, columnOf, day, expectSaved, finger, grabPoint, made, makeProject, makeTask, mouse, openBoard, signInTo, type Place } from './p3-12.support'
import { TEAM, TEAM_OWNER_EMAIL, apiOf, unique } from './support'

// Task P3-12: the list, the board and the sprints, looked at with the real backend behind them (axe in light and dark, and
// pictures at the four widths), and a drag step by step. The answers that are not the server's: a failure, one that never
// comes, and the burndown of a sprint that has been running for days, which nothing can make on the day of the test.

type Scheme = 'light' | 'dark'

const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P3-12/screenshots/', import.meta.url))
const DARK_WIDTHS = [375, 1280]
// Of this run alone, so that widths looked at next to each other do not clean up one another's projects.
const PREFIX = `S${unique().slice(-4).toUpperCase()}-`

let full: Place
let empty: Place
let archived: Place
let running = ''

interface Screen {
  name: string
  full?: boolean
  open: (page: Page) => Promise<void>
  ready: (page: Page) => Promise<void>
}

const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true })
const dialog = (page: Page) => page.getByRole('dialog')
const sees = (text: string) => async (page: Page) => {
  await expect(page.getByText(text).first()).toBeVisible({ timeout: 20_000 })
}

const TASKS = [
  ['Đăng nhập bằng số điện thoại', 'TODO', 'HIGH', 3, true],
  ['Màn chi tiết sản phẩm với ảnh phóng to, đánh giá và các sản phẩm thường được mua cùng', 'TODO', 'MEDIUM', 6, false],
  ['Gợi ý từ khoá khi tìm kiếm', 'TODO', 'LOW', null, false],
  ['Thanh toán khi nhận hàng', 'IN_PROGRESS', 'URGENT', 1, true],
  ['Lưu nhiều địa chỉ giao hàng', 'IN_PROGRESS', 'MEDIUM', 5, true],
  ['Thông báo trạng thái đơn', 'IN_REVIEW', 'HIGH', 2, false],
  ['Trang chủ', 'DONE', 'MEDIUM', -1, true],
  ['Đổi mật khẩu', 'CANCELLED', 'LOW', null, false],
] as const

test.beforeAll(async ({ browser }) => {
  test.setTimeout(120_000)
  const page = await (await browser.newContext({ locale: 'vi-VN' })).newPage()
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  full = await makeProject(api, PREFIX, 'Ứng dụng khách hàng', 'APP')
  const person = await addPerson(api, full, TEAM.member.email, 'VIEWER')
  const worker = await addPerson(api, full, TEAM.admin.email, 'MEMBER')
  expect(person).not.toBe(worker)
  const sprint = async (name: string, from: number, to: number, goal: string | null) => (await made(api, `/projects/${full.id}/sprints`, { name, goal, start_date: day(from), end_date: day(to) })).id as string
  const past = await sprint('Sprint 1', -14, -1, 'Khung ứng dụng và trang chủ.')
  await makeTask(api, full, 'Khung ứng dụng', { sprint_id: past }, 'DONE')
  await made(api, `/projects/${full.id}/sprints/${past}/start`, undefined, 200)
  await made(api, `/projects/${full.id}/sprints/${past}/complete`, { target_sprint_id: null }, 200)
  running = await sprint('Sprint 2', 0, 13, 'Khách hàng đặt hàng và thanh toán được trên điện thoại.')
  await sprint('Sprint 3 · Tích hợp vận chuyển và đối soát với đơn vị giao hàng bên ngoài', 14, 27, null)
  for (const [title, status, priority, due, given] of TASKS) {
    await makeTask(api, full, title, { priority, due_date: due === null ? null : day(due), sprint_id: running, ...(given ? { assignee_id: worker } : {}) }, status)
  }
  await makeTask(api, full, 'Chấm điểm khách hàng thân thiết', { priority: 'LOW' })
  await made(api, `/projects/${full.id}/sprints/${running}/start`, undefined, 200)
  empty = await makeProject(api, PREFIX, 'Dự án mới', 'MOI')
  archived = await makeProject(api, PREFIX, 'Ứng dụng bản cũ', 'CU')
  await makeTask(api, archived, 'Việc cũ', {}, 'DONE')
  await made(api, `/projects/${archived.id}/archive`, undefined, 200)
  await page.context().close()
})

test.afterAll(async ({ browser }) => {
  const page = await (await browser.newContext({ locale: 'vi-VN' })).newPage()
  await signInTo(page, TEAM_OWNER_EMAIL)
  await clean(apiOf(page), PREFIX)
  await page.context().close()
})

const at = (place: () => Place, query = '', email: string = TEAM_OWNER_EMAIL) => async (page: Page) => {
  await signInTo(page, email)
  await page.goto(`/projects/${place().id}${query}`)
}
const theFull = () => full
const failing = (query: string, pattern: RegExp) => async (page: Page) => {
  await page.route(pattern, (route) => route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: { code: 'server_error', message: 'x' } }) }))
  await at(theFull, query)(page)
}
const waiting = (query: string, pattern: RegExp) => async (page: Page) => {
  await page.route(pattern, () => {})
  await at(theFull, query)(page)
}
const isWaiting = async (page: Page) => expect(page.locator('[role="tabpanel"] [aria-busy="true"]').first()).toBeVisible()
const boardReady = async (page: Page) => {
  await expect(page.locator('[data-card]')).toHaveCount(TASKS.length)
}

const LEFT = [8, 8, 7, 7, 6, 4, 5, 4]
const burndown = () => ({
  data: { sprint_id: running, timezone: 'Asia/Ho_Chi_Minh', total: 9, remaining: 4, days: Array.from({ length: 14 }, (_, index) => ({ date: day(index - 7), total: index < 8 ? 9 : null, remaining: LEFT[index] ?? null, ideal: Math.round(((8 * (13 - index)) / 14) * 100) / 100 })) },
})

const SCREENS: Screen[] = [
  {
    name: 'list',
    full: true,
    open: at(theFull),
    ready: async (page) => {
      await expect(page.getByRole('rowheader')).toHaveCount(TASKS.length + 2)
      await expect(page.getByRole('row').filter({ hasText: 'Thanh toán khi nhận hàng' })).toContainText('Sprint 2')
    },
  },
  { name: 'list-no-match', full: true, open: at(theFull, '?filter[q]=khong-co-viec-nay'), ready: sees('Không có công việc khớp') },
  { name: 'list-empty', full: true, open: at(() => empty), ready: sees('Tạo công việc đầu tiên để bắt đầu.') },
  { name: 'list-loading', full: true, open: waiting('', /\/api\/v1\/tasks\?/), ready: isWaiting },
  { name: 'list-error', full: true, open: failing('', /\/api\/v1\/tasks\?/), ready: sees('Không tải được danh sách công việc') },
  {
    name: 'task-create',
    open: async (page) => {
      await at(theFull, '?tab=board')(page)
      await button(page, 'Tạo công việc').click()
    },
    ready: sees('Công việc mới vào Sprint 2'),
  },
  { name: 'board', full: true, open: at(theFull, '?tab=board'), ready: boardReady },
  { name: 'board-empty', full: true, open: at(() => empty, '?tab=board'), ready: sees('Chưa có công việc nào trong phần đang xem.') },
  { name: 'board-loading', full: true, open: waiting('?tab=board', /\/api\/v1\/projects\/[^/]+\/board/), ready: isWaiting },
  { name: 'board-error', full: true, open: failing('?tab=board', /\/api\/v1\/projects\/[^/]+\/board/), ready: sees('Không tải được bảng công việc') },
  {
    name: 'board-keyboard',
    open: async (page) => {
      await at(theFull, '?tab=board')(page)
      await boardReady(page)
      await page.locator('[data-grip]').first().focus()
      await page.keyboard.press('Enter')
      await page.keyboard.press('ArrowDown')
    },
    ready: async (page) => {
      await expect(page.locator('[data-grip][aria-pressed="true"]')).toBeVisible()
    },
  },
  {
    name: 'board-move-dialog',
    open: async (page) => {
      await at(theFull, '?tab=board')(page)
      await page.getByRole('button', { name: /^Thao tác với / }).first().click()
      await page.getByRole('menuitem', { name: 'Chuyển tới cột' }).click()
    },
    ready: async (page) => {
      await expect(dialog(page).getByRole('listitem')).toHaveCount(5)
    },
  },
  {
    name: 'board-columns',
    open: async (page) => {
      await at(theFull, '?tab=board')(page)
      await button(page, 'Quản lý cột').click()
    },
    ready: async (page) => {
      await expect(dialog(page).getByRole('listitem')).toHaveCount(5)
    },
  },
  {
    name: 'board-viewer',
    full: true,
    open: at(theFull, '?tab=board', TEAM.member.email),
    ready: async (page) => {
      await boardReady(page)
      await expect(page.locator('[data-grip]')).toHaveCount(0)
    },
  },
  { name: 'board-archived', full: true, open: at(() => archived, '?tab=board'), ready: sees('Việc cũ') },
  { name: 'sprints', full: true, open: at(theFull, '?tab=sprints'), ready: sees('Còn 6 trên 8 công việc') },
  { name: 'sprints-empty', full: true, open: at(() => empty, '?tab=sprints'), ready: sees('Chưa có sprint nào') },
  { name: 'sprints-error', full: true, open: failing('?tab=sprints', /\/api\/v1\/projects\/[^/]+\/sprints\?/), ready: sees('Không tải được danh sách sprint') },
  {
    name: 'sprints-burndown-days',
    full: true,
    open: async (page) => {
      await page.route(/\/burndown\?/, (route) => route.fulfill({ json: burndown() }))
      // The sprint has to be as old as its numbers, and the one before it older still.
      await page.route(/\/sprints\?/, async (route) => {
        const response = await route.fetch()
        const list = (await response.json()) as { data: { status: string; start_date: string; end_date: string }[] }
        const DAYS: Record<string, [number, number]> = { COMPLETED: [-21, -8], ACTIVE: [-7, 6] }
        await route.fulfill({ response, json: { ...list, data: list.data.map((item) => (DAYS[item.status] ? { ...item, start_date: day(DAYS[item.status]![0]), end_date: day(DAYS[item.status]![1]) } : item)) } })
      })
      await at(theFull, '?tab=sprints')(page)
      await page.getByText('Bảng số').first().click()
    },
    ready: sees('Còn 4 trên 9 công việc'),
  },
  {
    name: 'sprint-form-overlap',
    open: async (page) => {
      await at(theFull, '?tab=sprints')(page)
      await button(page, 'Tạo sprint').click()
      await dialog(page).getByRole('textbox', { name: 'Tên sprint' }).fill('Sprint 4')
      await dialog(page).getByLabel('Ngày bắt đầu').fill(day(20))
      await dialog(page).getByRole('button', { name: 'Tạo sprint' }).click()
    },
    ready: async (page) => {
      await expect(dialog(page).getByRole('alert')).toContainText('Ngày bị trùng với Sprint 3')
    },
  },
  {
    name: 'sprint-complete',
    open: async (page) => {
      await at(theFull, '?tab=sprints')(page)
      await button(page, 'Đóng sprint').click()
    },
    ready: sees('Còn 6 công việc chưa xong. Chọn nơi chuyển chúng đến.'),
  },
]

async function dress(page: Page, scheme: Scheme): Promise<void> {
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
}

async function shoot(page: Page, name: string, scheme: Scheme, width: number, fullPage = false): Promise<void> {
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
  await page.evaluate(() => document.fonts.ready)
  // Scrolled down, the top bar would be drawn in the middle of a full picture.
  if (fullPage) await page.evaluate(() => window.scrollTo(0, 0))
  mkdirSync(SHOT_DIR, { recursive: true })
  await page.screenshot({ path: `${SHOT_DIR}${name}-${scheme}-${width}.png`, fullPage })
}

test.describe('the screens of P3-12 on the real backend', () => {
  for (const screen of SCREENS) {
    for (const scheme of ['light', 'dark'] as const) {
      test(`${screen.name}, ${scheme}: picture, nothing runs sideways, no serious or critical axe violation`, async ({ page }, info) => {
        const width = info.project.use.viewport?.width ?? 0
        test.skip(scheme === 'dark' && !DARK_WIDTHS.includes(width), 'dark at 375 and 1280 only')
        await dress(page, scheme)
        await screen.open(page)
        await screen.ready(page)
        // The page itself never scrolls sideways (the board and a table do, inside their own box).
        expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0)
        await shoot(page, screen.name, scheme, width, screen.full)
        if (!DARK_WIDTHS.includes(width)) return
        const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
        const blocking = violations
          .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
          .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
        expect(blocking).toEqual([])
      })
    }
  }

  for (const scheme of ['light', 'dark'] as const) {
    test(`a drag step by step, ${scheme}: before, lifted, over the other column, put down`, async ({ page }, info) => {
      const width = info.project.use.viewport?.width ?? 0
      test.skip(scheme === 'dark' && !DARK_WIDTHS.includes(width), 'dark at 375 and 1280 only')
      await dress(page, scheme)
      await signInTo(page, TEAM_OWNER_EMAIL)
      const api = apiOf(page)
      const place = await makeProject(api, PREFIX, 'Kéo từng bước', `KEO-${scheme.toUpperCase()}`)
      const [a] = [await makeTask(api, place, 'Đăng nhập', { priority: 'HIGH' }), await makeTask(api, place, 'Giỏ hàng'), await makeTask(api, place, 'Tìm kiếm')]
      const target = await makeTask(api, place, 'Thanh toán', { priority: 'URGENT' }, 'IN_PROGRESS')
      await openBoard(page, place)
      await cardOf(page, a!).evaluate((card) => card.scrollIntoView({ block: 'center' }))
      const step = (name: string) => shoot(page, `drag-${name}`, scheme, width)
      await step('1-before')
      const hand = width < 600 ? await finger(page) : mouse(page)
      const from = await grabPoint(page, a!)
      await hand.lift(from)
      await hand.move({ x: from.x + 30, y: from.y + 20 }, 5)
      await expect(page.locator('[data-dnd-placeholder]')).toHaveCount(1)
      await step('2-lifted')
      if (width < 600) await hand.move({ x: 350, y: from.y + 20 })
      else {
        const over = await grabPoint(page, target)
        await hand.move({ x: over.x + 20, y: over.y - 20 })
      }
      await expect(columnOf(page, place.columns.TODO!).locator('[data-card]')).toHaveCount(2)
      await step('3-over')
      await hand.drop()
      const saved = await expectSaved(page, api, place)
      expect(saved[place.columns.TODO!]).toHaveLength(2)
      await step('4-dropped')
    })
  }
})
