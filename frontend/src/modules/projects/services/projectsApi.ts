import { http } from '@/services/http'
import type { Paginated } from '@/types/api'
import type { Project } from '@/modules/projects/types'

// The project endpoints. Which projects come back depends on the data scope of `project.view`.
export const projectsApi = {
  list(params: Record<string, string | number>): Promise<Paginated<Project>> {
    return http.get<Paginated<Project>>('/projects', { query: params })
  },
}
