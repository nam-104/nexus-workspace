import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import vi from '@/locales/vi.json'
import { permissionLabelKey, permissionModuleKey } from '@/modules/authorization/permissionText'

// The backend catalog (PermissionCatalog.php) is the source of truth for permission codes. Reading it here means a
// permission added there without a Vietnamese label turns this test red, instead of reaching the screen as a raw code.
// Vitest runs from frontend/, the repository root is one level up.
const CATALOG_FILE = resolve(process.cwd(), '../backend/app/Modules/Authorization/Domain/PermissionCatalog.php')

function catalogCodes(): string[] {
  const source = readFileSync(CATALOG_FILE, 'utf8')
  return [...source.matchAll(/self::(?:onOff|data)\(\s*'([a-z_.]+)'/g)].map((match) => match[1] as string)
}

describe('permission labels', () => {
  const codes = catalogCodes()

  it('finds the catalog of the backend (a parse that finds nothing would pass the other tests for nothing)', () => {
    expect(codes.length).toBeGreaterThanOrEqual(27)
    expect(codes).toContain('role.view')
    expect(codes).toContain('employee.personal_data.view')
  })

  it('has a Vietnamese label for every permission code of the catalog', () => {
    const labels = vi.permissionLabels as Record<string, string>
    const missing = codes.filter((code) => !labels[permissionLabelKey(code)])
    expect(missing).toEqual([])
  })

  it('has no label for a code the catalog does not have', () => {
    const known = new Set(codes.map(permissionLabelKey))
    const extra = Object.keys(vi.permissionLabels).filter((key) => !known.has(key))
    expect(extra).toEqual([])
  })

  it('has a name for every group of permissions', () => {
    const names = vi.permissionModules as Record<string, string>
    const modules = [...new Set(codes.map((code) => code.split('.')[0] as string))]
    expect(modules.filter((module) => !names[permissionModuleKey(module)])).toEqual([])
  })

  it('turns the dots of a code into underscores, which a locale key can carry', () => {
    expect(permissionLabelKey('employee.salary.view')).toBe('employee_salary_view')
    expect(permissionLabelKey('role.view')).toBe('role_view')
  })

  it('names the reaches a permission can have today, including none', () => {
    // All five of DATA_SCOPES: PARTICIPANT is offered by project_workspace.* since P3-01.
    expect(Object.keys(vi.scopes).sort()).toEqual(['DEPARTMENT', 'OWN', 'PARTICIPANT', 'TEAM', 'TENANT', 'none'])
  })
})
