import { afterEach, describe, expect, it, vi } from 'vitest'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import { http } from '@/services/http'
import { detail, employee, pagedEmployees } from '../../support/employees'

afterEach(() => vi.restoreAllMocks())

// What goes over the wire is the contract with the backend (Employees in the Scribe docs): these are the shapes P2-03 validates.
describe('employeesApi', () => {
  it('lists with the parameters of the address, as they are', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue(pagedEmployees([employee()]))
    await employeesApi.list({ page: 2, per_page: 50, sort: '-joined_date', 'filter[q]': 'an' })
    expect(get.mock.calls[0]).toEqual(['/employees', { query: { page: 2, per_page: 50, sort: '-joined_date', 'filter[q]': 'an' } }])
  })

  it('reads one employee and hands back the data, not the envelope', async () => {
    const get = vi.spyOn(http, 'get').mockResolvedValue({ data: detail() })
    expect(await employeesApi.get('e-an')).toEqual(detail())
    expect(get.mock.calls[0]?.[0]).toBe('/employees/e-an')
  })

  it('creates with the body as it is, the salary amount staying a number (integer:strict refuses "5")', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: detail() })
    await employeesApi.create({ employee_code: 'E-9', full_name: 'Lê Hoa', email: 'hoa@example.test', salary: { amount: 5, currency: 'VND' } })
    expect(post.mock.calls[0]?.[0]).toBe('/employees')
    const body = post.mock.calls[0]?.[1] as { salary: { amount: unknown } }
    expect(typeof body.salary.amount).toBe('number')
  })

  it('patches only the fields it is given, null included', async () => {
    const patch = vi.spyOn(http, 'patch').mockResolvedValue({ data: detail() })
    await employeesApi.update('e-an', { phone: null, full_name: 'Nguyễn Văn B' })
    expect(patch.mock.calls[0]).toEqual(['/employees/e-an', { phone: null, full_name: 'Nguyễn Văn B' }])
  })

  it('changes the status with a reason only when there is one', async () => {
    const post = vi.spyOn(http, 'post').mockResolvedValue({ data: detail() })
    await employeesApi.changeStatus('e-an', 'LEAVE', 'Maternity leave')
    await employeesApi.changeStatus('e-an', 'ACTIVE', null)
    expect(post.mock.calls[0]).toEqual(['/employees/e-an/status', { status: 'LEAVE', reason: 'Maternity leave' }])
    expect(post.mock.calls[1]).toEqual(['/employees/e-an/status', { status: 'ACTIVE' }])
  })

  it('deletes by id', async () => {
    const remove = vi.spyOn(http, 'delete').mockResolvedValue(undefined)
    await employeesApi.remove('e-an')
    expect(remove.mock.calls[0]?.[0]).toBe('/employees/e-an')
  })
})
