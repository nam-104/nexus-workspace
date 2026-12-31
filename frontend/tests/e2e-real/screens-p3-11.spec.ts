import { mkdirSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import AxeBuilder from '@axe-core/playwright'
import { expect, test, type Page } from '@playwright/test'
import { TEAM, TEAM_OWNER_EMAIL, TEAM_SLUG, apiOf, basePassword, greeting, signIn, unique, type Api } from './support'

// Task P3-11, step 11.5: the screens of project workspaces and projects, looked at with the real backend behind them (axe in
// light and dark, and pictures at the four widths of the project). The data is made for the run through the API as the owner
// of the workspace and taken away after it. The only answers that are not the server's are the failure of a list and one that
// never comes, which a test cannot ask the server for.

type Scheme = 'light' | 'dark'

const SHOT_DIR = fileURLToPath(new URL('../../../docs/evidence/P3-11/screenshots/', import.meta.url))
const DARK_WIDTHS = [375, 1280]
const PREFIX = 'P311S-'
const NOWHERE = '00000000-0000-4000-8000-000000000000'
const ids = { workspace: '', project: '', archived: '' }

interface Screen {
  name: string
  // The whole page is taken, not the first screen: for the lists, whose table is under the filters on a phone.
  full?: boolean
  open: (page: Page) => Promise<void>
  ready: (page: Page) => Promise<void>
}

const heading = (name: string) => async (page: Page) => {
  await expect(page.getByRole('heading', { level: 1, name, exact: true })).toBeVisible()
}
const sees = (text: string) => async (page: Page) => {
  await expect(page.getByText(text).first()).toBeVisible({ timeout: 20_000 })
}
const button = (page: Page, name: string) => page.getByRole('button', { name, exact: true })
const rowOf = (page: Page, text: string) => page.getByRole('row').filter({ hasText: text })

async function signInTo(page: Page, email: string): Promise<void> {
  await signIn(page, email, basePassword())
  await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
}

const as = (email: string, path: () => string) => async (page: Page) => {
  await signInTo(page, email)
  await page.goto(path())
}
const asOwner = (path: () => string) => as(TEAM_OWNER_EMAIL, path)

async function clean(api: Api): Promise<void> {
  for (const kind of ['projects', 'project-workspaces']) {
    const found = await api.get(`/${kind}?per_page=100&filter[q]=${PREFIX}`)
    expect(found.status).toBe(200)
    for (const item of found.body.data as { id: string; code: string }[]) {
      if (item.code.startsWith(PREFIX)) expect((await api.delete(`/${kind}/${item.id}`)).status).toBe(204)
    }
  }
}

async function made(api: Api, path: string, data: unknown, status = 201): Promise<string> {
  const answer = await api.post(path, data)
  expect(answer.status, JSON.stringify(answer.body)).toBe(status)
  return answer.body?.data?.id ?? ''
}

const WORKSPACES = [
  ['KHACH-HANG', 'Sản phẩm cho khách hàng', 'Ứng dụng, cổng thông tin và mọi thứ khách hàng chạm vào.'],
  ['VAN-HANH', 'Vận hành nội bộ', null],
  ['HA-TANG-DU-LIEU-DUNG-CHUNG', 'Hạ tầng và nền tảng dữ liệu dùng chung cho toàn bộ các phòng ban', 'Máy chủ, kho dữ liệu, sao lưu.'],
] as const
const PROJECTS = [
  ['APP', 'Ứng dụng khách hàng', ['ACTIVE']],
  ['CONG-THONG-TIN', 'Cổng thông tin đối tác và hệ thống hỗ trợ sau bán hàng', []],
  ['THANH-TOAN', 'Thanh toán trực tuyến', ['ACTIVE', 'ON_HOLD']],
  ['GIOI-THIEU', 'Trang giới thiệu', ['ACTIVE', 'COMPLETED']],
] as const

test.beforeAll(async ({ browser }) => {
  const page = await (await browser.newContext({ locale: 'vi-VN' })).newPage()
  await signInTo(page, TEAM_OWNER_EMAIL)
  const api = apiOf(page)
  await clean(api)
  const u = unique().toUpperCase()
  const workspaces: string[] = []
  for (const [code, name, description] of WORKSPACES) workspaces.push(await made(api, '/project-workspaces', { code: `${PREFIX}${code}-${u}`, name, description }))
  ids.workspace = workspaces[0]!
  const people = (await api.get('/members?per_page=100')).body.data as { id: string; email: string }[]
  const idOf = (email: string) => people.find((person) => person.email === email)!.id
  await made(api, `/project-workspaces/${ids.workspace}/members`, { user_id: idOf(TEAM.admin.email), role: 'MEMBER' })
  await made(api, `/project-workspaces/${ids.workspace}/members`, { user_id: idOf(TEAM.hr.email), role: 'VIEWER' })
  const projects: string[] = []
  for (const [code, name, moves] of PROJECTS) {
    const id = await made(api, '/projects', { workspace_id: ids.workspace, code: `${PREFIX}${code}-${u}`, name, description: code === 'APP' ? 'Ứng dụng di động cho khách hàng: đặt hàng, theo dõi đơn và chăm sóc sau bán.' : null })
    for (const status of moves) await made(api, `/projects/${id}/status`, { status }, 200)
    projects.push(id)
  }
  ids.project = projects[0]!
  await made(api, `/projects/${ids.project}/members`, { user_id: idOf(TEAM.admin.email), role: 'MEMBER' })
  ids.archived = await made(api, '/projects', { workspace_id: ids.workspace, code: `${PREFIX}CU-${u}`, name: 'Ứng dụng bản cũ', description: null })
  await made(api, `/projects/${ids.archived}/archive`, undefined, 200)
  await page.context().close()
})

test.afterAll(async ({ browser }) => {
  const page = await (await browser.newContext({ locale: 'vi-VN' })).newPage()
  await signInTo(page, TEAM_OWNER_EMAIL)
  await clean(apiOf(page))
  await page.context().close()
})

const failing = (path: () => string, pattern: RegExp) => async (page: Page) => {
  await signInTo(page, TEAM_OWNER_EMAIL)
  await page.route(pattern, (route) => route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: { code: 'server_error', message: 'x' } }) }))
  await page.goto(path())
}

const SCREENS: Screen[] = [
  {
    name: 'workspaces-list',
    full: true,
    open: asOwner(() => `/project-workspaces?filter[q]=${PREFIX}`),
    ready: async (page) => {
      for (const [, name] of WORKSPACES) await expect(rowOf(page, name)).toBeVisible()
    },
  },
  { name: 'workspaces-no-match', open: asOwner(() => '/project-workspaces?filter[q]=khong-co-ma-nay'), ready: sees('Không có không gian khớp') },
  { name: 'workspaces-not-added', open: as(TEAM.member.email, () => '/project-workspaces'), ready: sees('Bạn chưa được thêm vào không gian nào.') },
  { name: 'workspaces-error', open: failing(() => '/project-workspaces', /\/api\/v1\/project-workspaces\?/), ready: sees('Không tải được danh sách không gian dự án') },
  {
    name: 'workspace-form-errors',
    open: async (page) => {
      await asOwner(() => '/project-workspaces')(page)
      await button(page, 'Tạo không gian').first().click()
      await page.getByRole('dialog').getByRole('textbox', { name: 'Mã', exact: true }).fill('MÃ CÓ DẤU')
      await page.getByRole('dialog').getByRole('button', { name: 'Tạo không gian' }).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog')).toContainText('Vui lòng nhập tên không gian.')
      await expect(page.getByRole('dialog')).toContainText('Mã bắt đầu bằng chữ hoặc số')
    },
  },
  {
    name: 'workspace-projects',
    full: true,
    open: asOwner(() => `/project-workspaces/${ids.workspace}`),
    ready: async (page) => {
      for (const [, name] of PROJECTS) await expect(rowOf(page, name)).toBeVisible()
    },
  },
  {
    name: 'workspace-members',
    full: true,
    open: asOwner(() => `/project-workspaces/${ids.workspace}?tab=members`),
    ready: async (page) => {
      await expect(rowOf(page, '(bạn)')).toContainText('Chủ không gian')
      await expect(rowOf(page, TEAM.hr.name)).toContainText('Người xem')
    },
  },
  {
    name: 'workspace-add-people',
    open: async (page) => {
      await asOwner(() => `/project-workspaces/${ids.workspace}?tab=members`)(page)
      await button(page, 'Thêm người').click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByRole('button', { name: `Thêm ${TEAM.member.name}`, exact: true })).toBeVisible()
    },
  },
  {
    name: 'workspace-delete-confirm',
    open: async (page) => {
      await asOwner(() => `/project-workspaces/${ids.workspace}`)(page)
      await button(page, 'Xoá').click()
    },
    ready: async (page) => {
      await expect(page.getByRole('alertdialog')).toContainText('Chỉ xoá được không gian không còn dự án nào')
    },
  },
  { name: 'workspace-forbidden', open: as(TEAM.member.email, () => `/project-workspaces/${ids.workspace}`), ready: sees('Bạn không xem được không gian này') },
  {
    name: 'projects-list',
    full: true,
    open: asOwner(() => `/projects?filter[q]=${PREFIX}`),
    ready: async (page) => {
      for (const [, name] of PROJECTS) await expect(rowOf(page, name)).toBeVisible()
      await expect(rowOf(page, 'Ứng dụng bản cũ')).toHaveCount(0)
      // The names of the workspaces come in a second answer.
      await expect(rowOf(page, PROJECTS[0][1])).toContainText(WORKSPACES[0][1])
    },
  },
  {
    name: 'projects-loading',
    open: async (page) => {
      await signInTo(page, TEAM_OWNER_EMAIL)
      // Never answered: the page is looked at while it waits.
      await page.route(/\/api\/v1\/projects\?/, () => {})
      await page.goto('/projects')
    },
    ready: async (page) => {
      await heading('Danh sách dự án')(page)
      await expect(page.locator('[aria-busy="true"]').first()).toBeVisible()
    },
  },
  { name: 'projects-not-added', open: as(TEAM.member.email, () => '/projects'), ready: sees('Bạn chưa được thêm vào dự án nào.') },
  { name: 'projects-error', open: failing(() => '/projects', /\/api\/v1\/projects\?/), ready: sees('Không tải được danh sách dự án') },
  { name: 'projects-no-permission', open: as(TEAM.accountant.email, () => '/projects'), ready: heading('Bạn không có quyền xem trang này') },
  {
    name: 'project-form',
    open: async (page) => {
      await asOwner(() => '/projects')(page)
      await button(page, 'Tạo dự án').first().click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByRole('combobox', { name: 'Không gian dự án' })).toBeVisible()
    },
  },
  {
    name: 'project-detail',
    full: true,
    open: asOwner(() => `/projects/${ids.project}?tab=members`),
    ready: async (page) => {
      await heading('Ứng dụng khách hàng')(page)
      await expect(rowOf(page, TEAM.admin.name)).toContainText('Thành viên')
    },
  },
  {
    name: 'project-status-menu',
    open: async (page) => {
      await asOwner(() => `/projects/${ids.project}`)(page)
      await button(page, 'Đổi trạng thái').click()
    },
    ready: async (page) => {
      await expect(page.getByRole('menuitem')).toHaveText(['Tạm dừng', 'Đánh dấu hoàn thành'])
    },
  },
  {
    name: 'project-role-dialog',
    open: async (page) => {
      await asOwner(() => `/projects/${ids.project}?tab=members`)(page)
      await button(page, `Đổi vai trò của ${TEAM.admin.name}`).click()
    },
    ready: async (page) => {
      await expect(page.getByRole('dialog').getByRole('combobox', { name: 'Vai trò' })).toBeVisible()
    },
  },
  {
    name: 'project-archived',
    full: true,
    open: asOwner(() => `/projects/${ids.archived}?tab=members`),
    ready: async (page) => {
      await expect(button(page, 'Khôi phục')).toBeVisible()
      await expect(rowOf(page, '(bạn)')).toBeVisible()
    },
  },
  { name: 'project-forbidden', open: as(TEAM.member.email, () => `/projects/${ids.project}`), ready: sees('Bạn không xem được dự án này') },
  { name: 'project-not-found', open: asOwner(() => `/projects/${NOWHERE}`), ready: sees('Không tìm thấy dự án') },
  { name: 'link-refused', open: asOwner(() => `/projects/${ids.project}?tenant=${NOWHERE}`), ready: heading('Bạn không mở được liên kết này') },
]

async function visit(page: Page, screen: Screen, scheme: Scheme): Promise<void> {
  await page.emulateMedia({ colorScheme: scheme, reducedMotion: 'reduce' })
  await screen.open(page)
  await screen.ready(page)
  await expect(page.locator('html')).toHaveAttribute('data-theme', scheme)
  await page.evaluate(() => document.fonts.ready)
}

// One visit gives both: axe (desktop and phone) and the picture (dark at 375 and 1280 only).
test.describe('the screens of P3-11 on the real backend', () => {
  for (const screen of SCREENS) {
    for (const scheme of ['light', 'dark'] as const) {
      test(`${screen.name}, ${scheme}: picture, nothing runs sideways, no serious or critical axe violation`, async ({ page }, info) => {
        const width = info.project.use.viewport?.width ?? 0
        test.skip(scheme === 'dark' && !DARK_WIDTHS.includes(width), 'dark at 375 and 1280 only')
        await visit(page, screen, scheme)
        // The page itself never scrolls sideways (a table may, inside its own box).
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
        expect(overflow).toBeLessThanOrEqual(0)
        mkdirSync(SHOT_DIR, { recursive: true })
        await page.screenshot({ path: `${SHOT_DIR}${screen.name}-${scheme}-${width}.png`, fullPage: screen.full === true })
        if (!DARK_WIDTHS.includes(width)) return
        const { violations } = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
        const blocking = violations
          .filter((violation) => violation.impact === 'critical' || violation.impact === 'serious')
          .map((violation) => `${violation.id} (${violation.impact}): ${violation.nodes.map((node) => node.target.join(' ')).join(' | ')}`)
        expect(blocking).toEqual([])
      })
    }
  }
})
