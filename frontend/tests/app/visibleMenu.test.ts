import { LayoutDashboard } from 'lucide-vue-next'
import { describe, expect, it } from 'vitest'
import type { MenuItem } from '@/app/navigation/menu'
import { isActivePath, visibleMenu } from '@/app/navigation/visibleMenu'

const item = (key: string, extra: Partial<MenuItem> = {}): MenuItem => ({ key, labelKey: `menu.${key}`, icon: LayoutDashboard, to: `/${key}`, ...extra })
const keys = (items: MenuItem[]) => items.map((entry) => entry.key)
const holding = (...held: string[]) => (codes: string[]) => codes.some((code) => held.includes(code))

describe('visibleMenu', () => {
  it('shows an entry that asks for no permission, even to a person with none', () => {
    expect(keys(visibleMenu([item('home')], holding()))).toEqual(['home'])
  })

  it('shows an entry whose permission is held and hides one whose permission is not', () => {
    const menu = [item('roles', { permission: 'role.view' }), item('people', { permission: 'employee.view' })]
    expect(keys(visibleMenu(menu, holding('role.view')))).toEqual(['roles'])
  })

  it('hides every guarded entry while no permission is known', () => {
    const menu = [item('home'), item('roles', { permission: 'role.view' })]
    expect(keys(visibleMenu(menu, holding()))).toEqual(['home'])
  })

  it('accepts any one of a list of permissions', () => {
    const menu = [item('people', { permission: ['employee.view', 'role.view'] })]
    expect(keys(visibleMenu(menu, holding('role.view')))).toEqual(['people'])
    expect(keys(visibleMenu(menu, holding('audit.view')))).toEqual([])
  })

  it('asks canAny with a list even for a single permission', () => {
    const asked: string[][] = []
    visibleMenu([item('roles', { permission: 'role.view' })], (codes) => (asked.push(codes), true))
    expect(asked).toEqual([['role.view']])
  })

  it('keeps the order of the entries', () => {
    expect(keys(visibleMenu([item('b'), item('a'), item('c')], holding()))).toEqual(['b', 'a', 'c'])
  })

  describe('groups', () => {
    const group = (...children: MenuItem[]) => item('hr', { to: undefined, children })

    it('shows only the children that are allowed', () => {
      const menu = [group(item('staff', { permission: 'employee.view' }), item('units', { permission: 'org.view' }))]
      const [shown] = visibleMenu(menu, holding('org.view'))
      expect(keys(shown?.children ?? [])).toEqual(['units'])
    })

    it('hides a group none of whose children is allowed', () => {
      const menu = [group(item('staff', { permission: 'employee.view' }))]
      expect(visibleMenu(menu, holding())).toEqual([])
    })

    it('hides a group with no children at all', () => {
      expect(visibleMenu([group()], holding())).toEqual([])
    })

    it('hides a group that is itself guarded, whatever its children ask', () => {
      const menu = [{ ...group(item('staff')), permission: 'hr.view' }]
      expect(visibleMenu(menu, holding())).toEqual([])
      expect(keys(visibleMenu(menu, holding('hr.view')))).toEqual(['hr'])
    })

    it('filters a group nested in a group', () => {
      const inner = group(item('staff', { permission: 'employee.view' }))
      const outer = item('org', { to: undefined, children: [inner] })
      expect(visibleMenu([outer], holding())).toEqual([])
      expect(visibleMenu([outer], holding('employee.view'))).toHaveLength(1)
    })

    it('does not change the menu it was given', () => {
      const menu = [group(item('staff', { permission: 'employee.view' }), item('units'))]
      visibleMenu(menu, holding())
      expect(menu[0]?.children).toHaveLength(2)
    })
  })

  it('does not look at the plan: an entry of a plan is shown (the plan filter comes later)', () => {
    expect(keys(visibleMenu([item('payroll', { plan: 'business' })], holding()))).toEqual(['payroll'])
  })
})

describe('isActivePath', () => {
  it.each([
    ['/roles', '/roles', true],
    ['/roles', '/roles/12', true],
    ['/roles', '/roles/12/edit', true],
    ['/roles', '/roles-archive', false],
    ['/roles', '/people', false],
    ['/roles', '/', false],
    ['/', '/', true],
    ['/', '/roles', false],
  ])('%s on %s is %s', (to, path, expected) => {
    expect(isActivePath(to, path)).toBe(expected)
  })
})
