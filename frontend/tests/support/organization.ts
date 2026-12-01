import { settle } from './mountPage'
import type { DepartmentNode, Position } from '@/modules/organization/types'

export const node = (id: string, name: string, code: string, parentId: string | null, children: DepartmentNode[] = []): DepartmentNode => ({ id, parent_id: parentId, name, code, children })

// Trụ sở (open at first, it has children) with Kinh doanh (and Miền Nam below it) and Nhân sự, then Chi nhánh Hà Nội on its own.
export const south = node('d-south', 'Miền Nam', 'SOUTH', 'd-sales')
export const sales = node('d-sales', 'Kinh doanh', 'SALES', 'd-hq', [south])
export const hr = node('d-hr', 'Nhân sự', 'HR', 'd-hq')
export const hq = node('d-hq', 'Trụ sở', 'HQ', null, [sales, hr])
export const hanoi = node('d-hn', 'Chi nhánh Hà Nội', 'HN', null)
export const TREE: DepartmentNode[] = [hq, hanoi]

export const department = (n: DepartmentNode) => ({ id: n.id, parent_id: n.parent_id, name: n.name, code: n.code, created_at: '2026-11-04T01:00:00+00:00' })

export const position = (overrides: Partial<Position> = {}): Position => ({ id: 'p-dev', name: 'Lập trình viên', code: 'DEV', level: 2, created_at: '2026-11-04T01:00:00+00:00', ...overrides })

export const pagedPositions = (data: Position[], meta: Partial<{ current_page: number; per_page: number; total: number }> = {}) => ({
  data,
  meta: { current_page: 1, per_page: 20, total: data.length, ...meta },
})

// Dialogs and the select lists are teleported to the body, so they are found there.
export const dialog = (): HTMLElement | null => document.querySelector('[role="dialog"]')

export function dialogButton(text: string): HTMLButtonElement | undefined {
  return [...(dialog()?.querySelectorAll('button') ?? [])].find((button) => button.textContent?.trim() === text) as HTMLButtonElement | undefined
}

export function field(label: string): HTMLInputElement {
  const found = [...(dialog() ?? document).querySelectorAll('label')].find((item) => item.textContent?.replace('*', '').trim() === label)
  if (found === undefined) throw new Error(`No field labelled "${label}"`)
  return document.getElementById(found.getAttribute('for') ?? '') as HTMLInputElement
}

export async function typeInto(input: HTMLInputElement, value: string): Promise<void> {
  input.value = value
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await settle()
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))

// Opens the select of a dialog by its label and picks the option with that text.
export async function pick(label: string, optionText: string): Promise<void> {
  const trigger = field(label)
  trigger.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }))
  await flush()
  const option = [...document.querySelectorAll<HTMLElement>('[role="option"]')].find((item) => item.textContent?.includes(optionText))
  if (option === undefined) throw new Error(`No option "${optionText}"`)
  option.dispatchEvent(new PointerEvent('pointerup', { bubbles: true, pointerType: 'mouse', button: 0 }))
  await flush()
  await settle()
}

export const menuTexts = (): string[] => [...document.querySelectorAll('[role="menuitem"]')].map((item) => item.textContent?.trim() ?? '')

// Opens the menu of a department's row and chooses an action (the menu is teleported to the body).
export async function act(wrapper: { get: (selector: string) => { trigger: (event: string, init?: object) => Promise<void> } }, departmentName: string, action: string): Promise<void> {
  await wrapper.get(`button[aria-label="Thao tác với phòng ban ${departmentName}"]`).trigger('keydown', { key: 'Enter' })
  await flush()
  const item = [...document.querySelectorAll<HTMLElement>('[role="menuitem"]')].find((entry) => entry.textContent?.trim() === action)
  if (item === undefined) throw new Error(`No action "${action}" for ${departmentName}`)
  item.click()
  await flush()
  await settle()
}

export const optionTexts = (): string[] => [...document.querySelectorAll('[role="option"]')].map((item) => item.textContent?.trim() ?? '')
