import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { Position } from '@/modules/organization/types'

// The position endpoints of the Organization module (docs/architecture/api-conventions.md). A position belongs to no
// department, so every person who may view positions sees all of them.
export const positionsApi = {
  list(params: Record<string, string | number>): Promise<Paginated<Position>> {
    return http.get<Paginated<Position>>('/positions', { query: params })
  },

  // `level` is a whole number from 1 to 99 and must be sent as a number: the endpoint refuses the string "5" (integer:strict).
  async create(name: string, code: string, level: number): Promise<Position> {
    return (await http.post<{ data: Position }>('/positions', { name, code, level })).data
  },

  // Only what changed is sent: the endpoint wants at least one of name, code and level.
  async update(id: string, changes: { name?: string; code?: string; level?: number }): Promise<Position> {
    return (await http.patch<{ data: Position }>(`/positions/${id}`, changes)).data
  },

  async remove(id: string): Promise<void> {
    await http.delete<void>(`/positions/${id}`)
  },
}
