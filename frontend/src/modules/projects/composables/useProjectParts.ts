import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { PLACE_KEYS } from '@/modules/projects/composables/usePlaceMembers'
import { TASKS } from '@/modules/projects/composables/useTasks'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { readAll } from '@/modules/projects/services/readAll'
import type { TaskStatus } from '@/modules/projects/types'

// The parts of a project that its tasks are filtered by, named by and moved to. Kept under ['projects', ...], so they are
// read again with the project.
type Id = MaybeRefOrGetter<string>

export function useSprintOptions(projectId: Id) {
  const query = useQuery({
    queryKey: computed(() => [PLACE_KEYS.project, 'sprint-options', toValue(projectId)]),
    queryFn: () => readAll((params) => projectsApi.sprints(toValue(projectId), params), '-start_date'),
  })
  const sprints = computed(() => query.data.value ?? [])
  return { sprints, names: computed(() => new Map(sprints.value.map((sprint) => [sprint.id, sprint.name]))), query }
}

export function usePeopleOptions(projectId: Id) {
  return useQuery({
    queryKey: computed(() => [PLACE_KEYS.project, 'people-options', toValue(projectId)]),
    queryFn: () => readAll((params) => projectsApi.members(toValue(projectId), params), 'created_at'),
  })
}

export function useColumnOptions(projectId: Id, enabled: MaybeRefOrGetter<boolean> = true) {
  const query = useQuery({
    queryKey: computed(() => [PLACE_KEYS.project, 'column-options', toValue(projectId)]),
    enabled: computed(() => toValue(enabled)),
    queryFn: () => readAll((params) => projectsApi.columns(toValue(projectId), params), 'position'),
  })
  return { columns: computed(() => query.data.value ?? []), query }
}

// Changes of the columns, which end once the columns and the board that shows them are read again.
export function useColumnMutations(projectId: Id) {
  const client = useQueryClient()
  const refresh = () => Promise.all([client.invalidateQueries({ queryKey: [PLACE_KEYS.project, 'column-options', toValue(projectId)] }), client.invalidateQueries({ queryKey: TASKS })])
  return {
    refresh,
    create: useMutation({ mutationFn: (input: { name: string; status: TaskStatus }) => projectsApi.createColumn(toValue(projectId), input), onSuccess: refresh }),
    rename: useMutation({ mutationFn: (input: { id: string; name: string }) => projectsApi.renameColumn(toValue(projectId), input.id, input.name), onSuccess: refresh }),
    order: useMutation({ mutationFn: (columnIds: readonly string[]) => projectsApi.orderColumns(toValue(projectId), columnIds), onSuccess: refresh }),
    remove: useMutation({ mutationFn: (input: { id: string; targetId: string }) => projectsApi.removeColumn(toValue(projectId), input.id, input.targetId), onSuccess: refresh }),
  }
}
