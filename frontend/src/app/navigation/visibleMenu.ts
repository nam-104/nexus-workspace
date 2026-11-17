import type { MenuItem } from '@/app/navigation/menu'

const asList = (permission: string | string[]): string[] => (Array.isArray(permission) ? permission : [permission])

// The entries the person may see. An entry without `permission` is always shown; a group is shown only while at least
// one of its children is. While the permissions are unknown `canAny` answers no, so guarded entries stay hidden.
export function visibleMenu(items: readonly MenuItem[], canAny: (codes: string[]) => boolean): MenuItem[] {
  const result: MenuItem[] = []
  for (const item of items) {
    if (item.permission !== undefined && !canAny(asList(item.permission))) continue
    if (item.children === undefined) {
      result.push(item)
      continue
    }
    const children = visibleMenu(item.children, canAny)
    if (children.length > 0) result.push({ ...item, children })
  }
  return result
}

// Whether `path` is the entry's page or below it. The home page matches only itself, or it would be active everywhere.
export function isActivePath(to: string, path: string): boolean {
  if (to === '/') return path === '/'
  return path === to || path.startsWith(`${to}/`)
}
