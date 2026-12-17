import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { Employee, EmployeeBody, EmployeeDetail, EmployeeStatus } from '@/modules/employees/types'

// The employee endpoints of the HRM module (docs/architecture/api-conventions.md). Which rows come back is decided by the
// data scope of the person's `employee.view`, so the screen never filters by who may see what.
export const employeesApi = {
  list(params: Record<string, string | number>): Promise<Paginated<Employee>> {
    return http.get<Paginated<Employee>>('/employees', { query: params })
  },

  // Each read of a confidential field is written to the audit log by the server, so this is asked once per screen, not on a timer.
  async get(id: string): Promise<EmployeeDetail> {
    return (await http.get<{ data: EmployeeDetail }>(`/employees/${id}`)).data
  },

  async create(body: EmployeeBody): Promise<EmployeeDetail> {
    return (await http.post<{ data: EmployeeDetail }>('/employees', body)).data
  },

  // Only what changed is sent; `null` clears a field that may be empty.
  async update(id: string, changes: EmployeeBody): Promise<EmployeeDetail> {
    return (await http.patch<{ data: EmployeeDetail }>(`/employees/${id}`, changes)).data
  },

  // TERMINATED also suspends the member linked to the employee and revokes the integration tokens that member made.
  async changeStatus(id: string, status: EmployeeStatus, reason: string | null): Promise<EmployeeDetail> {
    const body: { status: EmployeeStatus; reason?: string } = { status }
    if (reason !== null) body.reason = reason
    return (await http.post<{ data: EmployeeDetail }>(`/employees/${id}/status`, body)).data
  },

  async remove(id: string): Promise<void> {
    await http.delete<void>(`/employees/${id}`)
  },
}
