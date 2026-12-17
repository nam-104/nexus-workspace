import { afterEach, describe, expect, it, vi } from 'vitest'
import { teamsApi } from '@/modules/teams/services/teamsApi'
import { http } from '@/services/http'
import { member, pagedMembers, pagedTeams, team } from '../../support/teams'

afterEach(() => vi.restoreAllMocks())

// What goes over the wire is the contract with the backend (Teams in the Scribe docs): these are the shapes P2-04 validates.
describe('teamsApi', () => {
  it('lists with the parameters of the address, as they are', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue(pagedTeams([team()]))
    await teamsApi.list({ page: 2, per_page: 50, sort: '-created_at', 'filter[name]': 'Backend' })
    expect(get.mock.calls[0]).toEqual(['/teams', { query: { page: 2, per_page: 50, sort: '-created_at', 'filter[name]': 'Backend' } }])
  })

  it('creates with the name and the department id, and hands back the data, not the envelope', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: team() })
    expect(await teamsApi.create('Backend', 'd-sales')).toEqual(team())
    expect(post.mock.calls[0]).toEqual(['/teams', { name: 'Backend', department_id: 'd-sales' }])
  })

  it('renames with the name alone: a team never changes department', async () => {
    const patch = vi.spyOn(http, 'patch').mockResolvedValue({ data: team({ name: 'Platform' }) })
    await teamsApi.rename('t-be', 'Platform')
    expect(patch.mock.calls[0]).toEqual(['/teams/t-be', { name: 'Platform' }])
  })

  it('deletes by id', async () => {
    const remove = vi.spyOn(http, 'delete').mockResolvedValue(undefined)
    await teamsApi.remove('t-be')
    expect(remove.mock.calls[0]?.[0]).toBe('/teams/t-be')
  })

  it('lists the members of a team with the page parameters', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue(pagedMembers([member()]))
    await teamsApi.members('t-be', { page: 1, per_page: 20, sort: 'created_at' })
    expect(get.mock.calls[0]).toEqual(['/teams/t-be/members', { query: { page: 1, per_page: 20, sort: 'created_at' } }])
  })

  it('puts an employee in a team by id, and takes one out by the id in the address', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: member() })
    const remove = vi.spyOn(http, 'delete').mockResolvedValue(undefined)
    await teamsApi.addMember('t-be', 'e-an')
    await teamsApi.removeMember('t-be', 'e-an')
    expect(post.mock.calls[0]).toEqual(['/teams/t-be/members', { employee_id: 'e-an' }])
    expect(remove.mock.calls[0]?.[0]).toBe('/teams/t-be/members/e-an')
  })
})
