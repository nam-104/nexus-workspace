import { describe, expect, it } from 'vitest'
import { missingPermissions, proposeCode, ROLE_CODE_PATTERN, roleErrorMessage } from '@/modules/authorization/roleErrors'
import { ApiError } from '@/services/http'

const t = (key: string) => `T:${key}`
const error = (status: number, code: string, details: Record<string, unknown> = {}) => new ApiError({ status, code, message: 'm', details })

describe('roleErrorMessage', () => {
  it.each([
    ['role_code_taken', 409, 'roles.errorCodeTaken'],
    ['role_limit_reached', 409, 'roles.errorLimit'],
    ['role_in_use', 409, 'roles.errorInUse'],
    ['system_role_protected', 409, 'roles.errorSystemProtected'],
    ['role_owner_only', 403, 'roles.errorOwnerOnly'],
    ['role_held_by_you', 403, 'roles.errorHeldByYou'],
    ['role_exceeds_your_permissions', 403, 'roles.errorExceeds'],
  ])('puts %s into words', (code, status, key) => {
    expect(roleErrorMessage(error(status, code), t)).toBe(`T:${key}`)
  })

  it('leaves what it does not know to the caller', () => {
    expect(roleErrorMessage(error(422, 'validation_failed'), t)).toBeNull()
    expect(roleErrorMessage(error(500, 'server_error'), t)).toBeNull()
    expect(roleErrorMessage(new Error('x'), t)).toBeNull()
  })
})

describe('missingPermissions', () => {
  it('lists the permissions the server said were missing', () => {
    expect(missingPermissions(error(403, 'role_exceeds_your_permissions', { permissions: ['employee.salary.view', 'role.view'] }))).toEqual(['employee.salary.view', 'role.view'])
  })

  it('is empty for any other error, and for a list that is not a list of texts', () => {
    expect(missingPermissions(error(403, 'role_held_by_you', { permissions: ['x'] }))).toEqual([])
    expect(missingPermissions(error(403, 'role_exceeds_your_permissions', { permissions: 'x' }))).toEqual([])
    expect(missingPermissions(error(403, 'role_exceeds_your_permissions', { permissions: [1, 'a'] }))).toEqual(['a'])
    expect(missingPermissions(null)).toEqual([])
  })
})

describe('proposeCode', () => {
  it.each([
    ['HR manager', 'hr_manager'],
    ['Quản lý nhân sự', 'quan_ly_nhan_su'],
    ['Đội kinh doanh', 'doi_kinh_doanh'],
    ['  --Team 2--  ', 'team_2'],
    ['', ''],
    ['!!!', ''],
  ])('proposes %j as %j', (name, code) => {
    expect(proposeCode(name)).toBe(code)
  })

  it('cuts a long name to the 50 characters a code may have, without a dangling underscore', () => {
    const code = proposeCode(`${'a'.repeat(49)} b`)
    expect(code.length).toBeLessThanOrEqual(50)
    expect(code.endsWith('_')).toBe(false)
  })

  it('agrees with the backend rule on what a code looks like', () => {
    expect(ROLE_CODE_PATTERN.test('hr_manager')).toBe(true)
    expect(ROLE_CODE_PATTERN.test('a')).toBe(false)
    expect(ROLE_CODE_PATTERN.test('1abc')).toBe(false)
    expect(ROLE_CODE_PATTERN.test('Abc')).toBe(false)
    expect(ROLE_CODE_PATTERN.test('a'.repeat(51))).toBe(false)
  })
})
