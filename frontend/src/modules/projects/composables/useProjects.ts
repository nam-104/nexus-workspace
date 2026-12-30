import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { forgetPlace, PLACE_KEYS, refreshPlaces } from '@/modules/projects/composables/usePlaceMembers'
import { projectsApi, type ProjectChanges, type ProjectInput } from '@/modules/projects/services/projectsApi'
import type { ProjectStatus } from '@/modules/projects/types'

// What the screens read and change of projects, kept by Vue Query under ['projects', ...]. Their people are in usePlaceMembers.
const PROJECTS = PLACE_KEYS.project

export function useProjectList(params: MaybeRefOrGetter<Record<string, string | number>>) {
  return useQuery({
    queryKey: computed(() => [PROJECTS, 'list', toValue(params)]),
    queryFn: () => projectsApi.list(toValue(params)),
    placeholderData: keepPreviousData,
  })
}

export function useProject(id: MaybeRefOrGetter<string>) {
  return useQuery({
    queryKey: computed(() => [PROJECTS, 'one', toValue(id)]),
    queryFn: () => projectsApi.get(toValue(id)),
  })
}

export function useProjectMutations() {
  const client = useQueryClient()
  const refresh = () => refreshPlaces(client)

  return {
    refresh,
    forget: (id: string) => forgetPlace(client, 'project', id),
    create: useMutation({ mutationFn: (input: ProjectInput) => projectsApi.create(input), onSuccess: refresh }),
    update: useMutation({ mutationFn: (input: { id: string; changes: ProjectChanges }) => projectsApi.update(input.id, input.changes), onSuccess: refresh }),
    changeStatus: useMutation({ mutationFn: (input: { id: string; status: ProjectStatus }) => projectsApi.changeStatus(input.id, input.status), onSuccess: refresh }),
    archive: useMutation({ mutationFn: (id: string) => projectsApi.archive(id), onSuccess: refresh }),
    restore: useMutation({ mutationFn: (id: string) => projectsApi.restore(id), onSuccess: refresh }),
    // The caller refreshes after this one, once it has left the page of the project if it must.
    remove: useMutation({ mutationFn: (id: string) => projectsApi.remove(id) }),
  }
}
