import { http } from '@/services/http'
import type { Department, DepartmentNode } from '@/modules/organization/types'

// The department endpoints of the Organization module (docs/architecture/api-conventions.md). Which departments come
// back depends on the scope of the person's department.view.
export const departmentsApi = {
  async tree(): Promise<DepartmentNode[]> {
    return (await http.get<{ data: DepartmentNode[] }>('/departments/tree')).data
  },

  async create(name: string, code: string, parentId: string | null): Promise<Department> {
    return (await http.post<{ data: Department }>('/departments', { name, code, parent_id: parentId })).data
  },

  // Only what changed is sent: the endpoint wants at least one of name and code.
  async update(id: string, changes: { name?: string; code?: string }): Promise<Department> {
    return (await http.patch<{ data: Department }>(`/departments/${id}`, changes)).data
  },

  // parent_id must be in the body even for the root (null): leaving it out is a 422, not a move to the root.
  async move(id: string, parentId: string | null): Promise<Department> {
    return (await http.post<{ data: Department }>(`/departments/${id}/move`, { parent_id: parentId })).data
  },

  async remove(id: string): Promise<void> {
    await http.delete<void>(`/departments/${id}`)
  },
}
