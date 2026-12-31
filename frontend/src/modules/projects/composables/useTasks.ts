import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { PLACE_KEYS, refreshPlaces } from '@/modules/projects/composables/usePlaceMembers'
import { tasksApi, type TaskInput } from '@/modules/projects/services/tasksApi'
import type { BoardTask } from '@/modules/projects/types'

// The tasks of a project, kept under ['projects', 'tasks', <project>, ...]: whatever changes a project reads them again too,
// as what may be done with a task depends on it. A change of a task reads only the tasks again.
export const TASKS = [PLACE_KEYS.project, 'tasks'] as const

export function useTaskList(projectId: MaybeRefOrGetter<string>, params: MaybeRefOrGetter<Record<string, string | number>>) {
  return useQuery({
    queryKey: computed(() => [...TASKS, toValue(projectId), 'list', toValue(params)]),
    queryFn: () => tasksApi.list({ ...toValue(params), 'filter[project_id]': toValue(projectId) }),
    placeholderData: keepPreviousData,
  })
}

export function useTaskMutations() {
  const client = useQueryClient()
  const refresh = () => client.invalidateQueries({ queryKey: TASKS })

  return {
    // For a refusal: the project itself may be what has changed.
    refreshAll: () => refreshPlaces(client),
    create: useMutation({ mutationFn: (input: TaskInput) => tasksApi.create(input), onSuccess: refresh }),
    changeSprint: useMutation({ mutationFn: (input: { task: BoardTask; sprintId: string | null }) => tasksApi.update(input.task.id, { sprint_id: input.sprintId }), onSuccess: refresh }),
    // To the end of the column, where a change of status puts a task as well: after the last card the person sees in it.
    moveToColumn: useMutation({
      mutationFn: async ({ task, columnId }: { task: BoardTask; columnId: string }) => {
        const last = await tasksApi.list({ page: 1, per_page: 1, sort: '-position', 'filter[project_id]': task.project_id, 'filter[column_id]': columnId })
        return tasksApi.move(task.id, { column_id: columnId, after_task_id: last.data[0]?.id ?? null, board_version: task.board_version })
      },
      onSuccess: refresh,
    }),
  }
}
