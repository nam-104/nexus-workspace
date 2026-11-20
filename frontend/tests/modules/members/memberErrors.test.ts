import { describe, expect, it } from 'vitest'
import { memberErrorMessage } from '@/modules/members/memberErrors'
import { ApiError } from '@/services/http'

const t = (key: string) => `T:${key}`
const error = (status: number, code: string) => new ApiError({ status, code, message: 'm' })

describe('memberErrorMessage', () => {
  it.each([
    ['own_roles', 403, 'members.errorOwnRoles'],
    ['role_owner_only', 403, 'members.errorOwnerOnly'],
    ['role_exceeds_your_permissions', 403, 'members.errorExceeds'],
    ['owner_role_not_assignable', 422, 'members.errorOwnerRole'],
    ['not_found', 404, 'members.errorGone'],
  ])('puts %s into words', (code, status, key) => {
    expect(memberErrorMessage(error(status, code), t)).toBe(`T:${key}`)
  })

  it('leaves what it does not know to the caller', () => {
    expect(memberErrorMessage(error(422, 'validation_failed'), t)).toBeNull()
    expect(memberErrorMessage(error(500, 'server_error'), t)).toBeNull()
    expect(memberErrorMessage(new Error('x'), t)).toBeNull()
  })
})
