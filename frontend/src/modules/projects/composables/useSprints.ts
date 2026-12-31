import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { PLACE_KEYS, refreshPlaces } from '@/modules/projects/composables/usePlaceMembers'
import { TASKS } from '@/modules/projects/composables/useTasks'
import { projectsApi, type SprintInput } from '@/modules/projects/services/projectsApi'
import { timezone } from '@/modules/projects/sprintDays'

type Id = MaybeRefOrGetter<string>

// The burndown is kept with the tasks of the project: a task that changes changes it too.
export function useBurndown(projectId: Id, sprintId: Id) {
  const zone = timezone()
  return useQuery({
    queryKey: computed(() => [...TASKS, toValue(projectId), 'burndown', toValue(sprintId), zone]),
    queryFn: () => projectsApi.burndown(toValue(projectId), toValue(sprintId), zone),
    // Other people work on the sprint too: its numbers are read again each time they are opened.
    refetchOnMount: 'always',
  })
}

// Changes of the sprints, which end once the sprints and the tasks that name them are read again. The list itself is
// useSprintOptions.
export function useSprintMutations(projectId: Id) {
  const client = useQueryClient()
  const id = () => toValue(projectId)
  const refresh = () => Promise.all([client.invalidateQueries({ queryKey: [PLACE_KEYS.project, 'sprint-options', id()] }), client.invalidateQueries({ queryKey: TASKS })])
  return {
    refresh,
    // For a refusal: the project itself may be what has changed.
    refreshAll: () => refreshPlaces(client),
    create: useMutation({ mutationFn: (input: SprintInput) => projectsApi.createSprint(id(), input), onSuccess: refresh }),
    update: useMutation({ mutationFn: (input: { id: string; changes: Partial<SprintInput> }) => projectsApi.updateSprint(id(), input.id, input.changes), onSuccess: refresh }),
    start: useMutation({ mutationFn: (sprintId: string) => projectsApi.startSprint(id(), sprintId), onSuccess: refresh }),
    complete: useMutation({ mutationFn: (input: { id: string; targetId: string | null }) => projectsApi.completeSprint(id(), input.id, input.targetId), onSuccess: refresh }),
    remove: useMutation({ mutationFn: (sprintId: string) => projectsApi.removeSprint(id(), sprintId), onSuccess: refresh }),
  }
}
