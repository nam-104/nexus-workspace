import { expect, type Page } from '@playwright/test'
import { TEAM_SLUG, basePassword, greeting, signIn, unique, type Api } from './support'

// What the flows and the screens of task P3-12 share: making a project with tasks through the API, and moving a card with a
// mouse, a finger or the keyboard. Every project and workspace of a run carries the prefix of its spec and is deleted after it.

export async function signInTo(page: Page, email: string): Promise<void> {
  await signIn(page, email, basePassword())
  await expect(page.getByText(greeting(TEAM_SLUG))).toBeVisible()
}

export async function made(api: Api, path: string, data: unknown, status = 201): Promise<any> { // eslint-disable-line @typescript-eslint/no-explicit-any -- the shape depends on the path
  const answer = await api.post(path, data)
  expect(answer.status, `${path}: ${JSON.stringify(answer.body)}`).toBe(status)
  return answer.body?.data
}

// Projects first: a workspace that still has one is not deleted.
export async function clean(api: Api, prefix: string): Promise<void> {
  for (const kind of ['projects', 'project-workspaces']) {
    const found = await api.get(`/${kind}?per_page=100&filter[q]=${prefix}`)
    expect(found.status).toBe(200)
    for (const item of found.body.data as { id: string; code: string }[]) {
      if (item.code.startsWith(prefix)) expect((await api.delete(`/${kind}/${item.id}`)).status).toBe(204)
    }
  }
}

export interface Place {
  id: string
  workspace: string
  // The columns by status: a new project has one for each.
  columns: Record<string, string>
}

// `short` is for the pictures, where a code as long as the generated ones would push everything else aside.
export async function makeProject(api: Api, prefix: string, name: string, short?: string): Promise<Place> {
  const code = `${prefix}${short ?? unique().toUpperCase()}`
  const workspace = (await made(api, '/project-workspaces', { name: `Không gian ${name}`, code, description: null })).id as string
  const id = (await made(api, '/projects', { workspace_id: workspace, name, code, description: null })).id as string
  const columns = (await api.get(`/projects/${id}/columns?per_page=100`)).body.data as { id: string; status: string }[]
  return { id, workspace, columns: Object.fromEntries(columns.map((column) => [column.status, column.id])) }
}

export async function addPerson(api: Api, place: Place, email: string, role: 'MEMBER' | 'VIEWER' | 'MANAGER'): Promise<string> {
  const people = (await api.get(`/members?search=${encodeURIComponent(email)}`)).body.data as { id: string; email: string }[]
  const user_id = people.find((item) => item.email === email)!.id
  await made(api, `/project-workspaces/${place.workspace}/members`, { user_id, role: 'MEMBER' })
  await made(api, `/projects/${place.id}/members`, { user_id, role })
  return user_id
}

export async function makeTask(api: Api, place: Place, title: string, more: Record<string, unknown> = {}, status = 'TODO'): Promise<string> {
  const id = (await made(api, '/tasks', { project_id: place.id, title, ...more })).id as string
  if (status !== 'TODO') await made(api, `/tasks/${id}/status`, { status }, 200)
  return id
}

// A day as the API has it, counted from today where the browser is.
export function day(offset: number): string {
  const date = new Date()
  date.setDate(date.getDate() + offset)
  return [date.getFullYear(), date.getMonth() + 1, date.getDate()].map((part) => String(part).padStart(2, '0')).join('-')
}

export const cardOf = (page: Page, id: string) => page.locator(`[data-card="${id}"]:not([data-dnd-placeholder])`)
export const columnOf = (page: Page, id: string) => page.locator(`[data-column="${id}"]`)

export async function openBoard(page: Page, place: Place, query = ''): Promise<void> {
  await page.goto(`/projects/${place.id}?tab=board${query}`)
  await expect(page.locator('[data-column]').first()).toBeVisible()
}

type Order = Record<string, string[]>

const shownOrder = (page: Page): Promise<Order> =>
  page.evaluate(() => Object.fromEntries([...document.querySelectorAll<HTMLElement>('[data-column]')].map((column) => [column.dataset.column!, [...column.querySelectorAll<HTMLElement>('[data-card]')].map((card) => card.dataset.card!)])))

export async function savedOrder(api: Api, place: Place): Promise<Order> {
  const { body } = await api.get(`/projects/${place.id}/board`)
  return Object.fromEntries((body.data.columns as { id: string; tasks: { id: string }[] }[]).map((column) => [column.id, column.tasks.map((task) => task.id)]))
}

// The board on the screen and the one in the database are the same, card by card.
export async function expectSaved(page: Page, api: Api, place: Place): Promise<Order> {
  await expect.poll(async () => JSON.stringify(await shownOrder(page)) === JSON.stringify(await savedOrder(api, place)), { message: 'the screen has the order of the API' }).toBe(true)
  return savedOrder(api, place)
}

export interface Point {
  x: number
  y: number
}

// The middle of a card, on its title, where no button is.
export async function grabPoint(page: Page, id: string): Promise<Point> {
  const box = (await cardOf(page, id).locator('p').first().boundingBox())!
  return { x: box.x + Math.min(box.width / 2, 60), y: box.y + box.height / 2 }
}

export async function endOfColumn(page: Page, id: string): Promise<Point> {
  const box = (await columnOf(page, id).boundingBox())!
  return { x: box.x + box.width / 2, y: box.y + box.height - 40 }
}

export interface Hand {
  lift(at: Point): Promise<void>
  move(to: Point, steps?: number): Promise<void>
  drop(): Promise<void>
}

export function mouse(page: Page): Hand {
  return {
    async lift(at) {
      await page.mouse.move(at.x, at.y)
      await page.mouse.down()
      await page.mouse.move(at.x + 8, at.y + 4, { steps: 3 })
    },
    move: (to, steps = 15) => page.mouse.move(to.x, to.y, { steps }),
    drop: () => page.mouse.up(),
  }
}

// A finger, through the browser's own input: it rests on the card before it moves, as the board asks.
export async function finger(page: Page): Promise<Hand & { swipe(from: Point, to: Point): Promise<void> }> {
  const client = await page.context().newCDPSession(page)
  await client.send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 1 })
  let at: Point = { x: 0, y: 0 }
  const send = (type: 'touchStart' | 'touchMove' | 'touchEnd', points: Point[]) => client.send('Input.dispatchTouchEvent', { type, touchPoints: points })
  async function move(to: Point, steps = 15): Promise<void> {
    const from = at
    for (let step = 1; step <= steps; step++) {
      at = { x: from.x + ((to.x - from.x) * step) / steps, y: from.y + ((to.y - from.y) * step) / steps }
      await send('touchMove', [at])
      await page.waitForTimeout(16)
    }
  }
  return {
    async lift(point) {
      at = point
      await send('touchStart', [at])
      await page.waitForTimeout(400)
      await move({ x: at.x + 4, y: at.y + 4 }, 2)
    },
    move,
    drop: () => send('touchEnd', []).then(() => undefined),
    // No rest first: this scrolls.
    async swipe(from, to) {
      at = from
      await send('touchStart', [at])
      await move(to, 10)
      await send('touchEnd', [])
    },
  }
}
