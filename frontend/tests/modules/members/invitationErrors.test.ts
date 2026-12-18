import { describe, expect, it } from 'vitest'
import { acceptErrorMessage, invitationErrorMessage } from '@/modules/members/invitationErrors'
import { ApiError } from '@/services/http'

const t = (key: string) => `T:${key}`
const error = (status: number, code: string) => new ApiError({ status, code, message: 'm' })

describe('invitationErrorMessage', () => {
  it.each([
    ['already_member', 409, 'invitations.errorAlreadyMember'],
    ['invitation_exists', 409, 'invitations.errorExists'],
    ['invitation_limit_reached', 409, 'invitations.errorLimit'],
    ['invitation_not_possible', 422, 'invitations.errorNotPossible'],
    ['role_owner_only', 403, 'members.errorOwnerOnly'],
    ['owner_role_not_assignable', 422, 'members.errorOwnerRole'],
    ['invitation_not_open', 409, 'invitations.errorNotOpen'],
    ['not_found', 404, 'invitations.errorGone'],
  ])('puts %s into words', (code, status, key) => {
    expect(invitationErrorMessage(error(status, code), t)).toBe(`T:${key}`)
  })

  it('leaves what it does not know to the caller', () => {
    expect(invitationErrorMessage(error(422, 'validation_failed'), t)).toBeNull()
    expect(invitationErrorMessage(new Error('x'), t)).toBeNull()
  })
})

describe('acceptErrorMessage', () => {
  it.each([
    ['not_found', 404, 'accept.invalid'],
    ['invitation_wrong_account', 422, 'accept.wrongAccount'],
    ['invitation_password_not_needed', 422, 'accept.passwordNotNeeded'],
    ['invitation_not_possible', 422, 'accept.notPossible'],
  ])('puts %s into words', (code, status, key) => {
    expect(acceptErrorMessage(error(status, code), t)).toBe(`T:${key}`)
  })

  it('leaves what it does not know to the caller', () => {
    expect(acceptErrorMessage(error(500, 'server_error'), t)).toBeNull()
  })
})
