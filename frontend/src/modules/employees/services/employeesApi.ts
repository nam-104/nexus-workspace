import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { Employee } from '@/modules/employees/types'

// The employee endpoints of the HRM module (docs/architecture/api-conventions.md). Which rows come back is decided by the
// data scope of the person's `employee.view`, so the screen never filters by who may see what.
export const employeesApi = {
  list(params: Record<string, string | number>): Promise<Paginated<Employee>> {
    return http.get<Paginated<Employee>>('/employees', { query: params })
  },
}
