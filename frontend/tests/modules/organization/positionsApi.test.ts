import { afterEach, describe, expect, it, vi } from 'vitest'
import { positionsApi } from '@/modules/organization/services/positionsApi'
import { http } from '@/services/http'
import { pagedPositions, position } from '../../support/organization'

afterEach(() => vi.restoreAllMocks())

// What goes over the wire is the contract with the backend (Positions in the Scribe docs): these are the shapes P2-02 validates.
describe('positionsApi', () => {
  it('lists with the parameters of the address, as they are', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue(pagedPositions([position()]))
    await positionsApi.list({ page: 2, per_page: 50, sort: '-level', 'filter[code]': 'DEV' })
    expect(get.mock.calls[0]).toEqual(['/positions', { query: { page: 2, per_page: 50, sort: '-level', 'filter[code]': 'DEV' } }])
  })

  it('creates with the level as a number, never as text (integer:strict refuses "5")', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: position() })
    await positionsApi.create('Lập trình viên', 'DEV', 5)
    const body = post.mock.calls[0]?.[1] as { level: unknown }
    expect(post.mock.calls[0]?.[0]).toBe('/positions')
    expect(body).toEqual({ name: 'Lập trình viên', code: 'DEV', level: 5 })
    expect(typeof body.level).toBe('number')
  })

  it('patches only the fields it is given', async () => {
    const patch = vi.spyOn(http, 'patch').mockResolvedValue({ data: position() })
    await positionsApi.update('p-dev', { level: 7 })
    expect(patch.mock.calls[0]).toEqual(['/positions/p-dev', { level: 7 }])
  })

  it('deletes by id', async () => {
    const remove = vi.spyOn(http, 'delete').mockResolvedValue(undefined)
    await positionsApi.remove('p-dev')
    expect(remove.mock.calls[0]?.[0]).toBe('/positions/p-dev')
  })
})
