import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { Task } from '@/modules/projects/types'

// The sprint left out is the backlog.
export interface TaskInput {
  project_id: string
  title: string
  sprint_id?: string
}

export interface TaskChanges {
  sprint_id?: string | null
}

// Where a task goes on the board: after another task of the column, or on top (null).
export interface TaskMove {
  column_id: string
  after_task_id: string | null
  board_version: number
}

type Params = Record<string, string | number>

// The task endpoints. Which tasks come back depends on the data scope of `task.view`.
export const tasksApi = {
  list(params: Params): Promise<Paginated<Task>> {
    return http.get<Paginated<Task>>('/tasks', { query: params })
  },

  async create(input: TaskInput): Promise<Task> {
    return (await http.post<{ data: Task }>('/tasks', input)).data
  },

  // Only the fields sent change.
  async update(id: string, changes: TaskChanges): Promise<Task> {
    return (await http.patch<{ data: Task }>(`/tasks/${id}`, changes)).data
  },

  async move(id: string, move: TaskMove): Promise<Task> {
    return (await http.post<{ data: Task }>(`/tasks/${id}/move`, move)).data
  },
}
