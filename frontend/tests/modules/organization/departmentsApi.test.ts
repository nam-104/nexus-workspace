import { afterEach, describe, expect, it, vi } from 'vitest'
import { departmentsApi } from '@/modules/organization/services/departmentsApi'
import { http } from '@/services/http'
import { department, hr, TREE } from '../../support/organization'

afterEach(() => vi.restoreAllMocks())

// What goes over the wire is the contract with the backend (Departments in the Scribe docs): these are the shapes P2-01 validates.
describe('departmentsApi', () => {
  it('reads the tree and returns the nodes', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue({ data: TREE })
    expect(await departmentsApi.tree()).toEqual(TREE)
    expect(get.mock.calls[0]?.[0]).toBe('/departments/tree')
  })

  it('creates with a parent_id that is null for a department at the top', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: department(hr) })
    await departmentsApi.create('Nhân sự', 'HR', null)
    await departmentsApi.create('Tuyển dụng', 'REC', 'd-hr')
    expect(post.mock.calls[0]).toEqual(['/departments', { name: 'Nhân sự', code: 'HR', parent_id: null }])
    expect(post.mock.calls[1]).toEqual(['/departments', { name: 'Tuyển dụng', code: 'REC', parent_id: 'd-hr' }])
  })

  it('always sends parent_id when moving, null included (leaving it out is a 422, not a move to the top)', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: department(hr) })
    await departmentsApi.move('d-hr', null)
    await departmentsApi.move('d-hr', 'd-hn')
    expect(post.mock.calls[0]).toEqual(['/departments/d-hr/move', { parent_id: null }])
    expect(Object.hasOwn(post.mock.calls[0]?.[1] as object, 'parent_id')).toBe(true)
    expect(post.mock.calls[1]).toEqual(['/departments/d-hr/move', { parent_id: 'd-hn' }])
  })

  it('patches only the fields it is given', async () => {
    const patch = vi.spyOn(http, 'patch').mockResolvedValue({ data: department(hr) })
    await departmentsApi.update('d-hr', { name: 'Nhân lực' })
    expect(patch.mock.calls[0]).toEqual(['/departments/d-hr', { name: 'Nhân lực' }])
  })

  it('deletes by id', async () => {
    const remove = vi.spyOn(http, 'delete').mockResolvedValue(undefined)
    await departmentsApi.remove('d-hr')
    expect(remove.mock.calls[0]?.[0]).toBe('/departments/d-hr')
  })
})
