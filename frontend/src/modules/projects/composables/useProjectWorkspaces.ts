import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { usePermission } from '@/composables/usePermission'
import { forgetPlace, PLACE_KEYS, refreshPlaces } from '@/modules/projects/composables/usePlaceMembers'
import { projectWorkspacesApi, type WorkspaceInput } from '@/modules/projects/services/projectWorkspacesApi'
import { readAll } from '@/modules/projects/services/readAll'

// What the screens read and change of project workspaces, kept by Vue Query under ['project-workspaces', ...]. Their people
// are in usePlaceMembers.
const WORKSPACES = PLACE_KEYS.workspace

export function useWorkspaceList(params: MaybeRefOrGetter<Record<string, string | number>>) {
  return useQuery({
    queryKey: computed(() => [WORKSPACES, 'list', toValue(params)]),
    queryFn: () => projectWorkspacesApi.list(toValue(params)),
    placeholderData: keepPreviousData,
  })
}

// Every workspace the person sees, by name, to choose one from and to name the workspace of a project (which carries only
// its id). Past the first thousand the rest is left out. Not asked for without project_workspace.view: the list is then empty.
export function useWorkspaceOptions() {
  const permission = usePermission()
  const query = useQuery({
    queryKey: [WORKSPACES, 'options'],
    enabled: computed(() => permission.can('project_workspace.view')),
    queryFn: () => readAll((params) => projectWorkspacesApi.list(params), 'name'),
  })
  const workspaces = computed(() => query.data.value ?? [])
  const names = computed(() => new Map(workspaces.value.map((workspace) => [workspace.id, workspace.name])))
  return { workspaces, names, loaded: computed(() => query.data.value !== undefined), loading: query.isLoading }
}

export function useWorkspace(id: MaybeRefOrGetter<string>) {
  return useQuery({
    queryKey: computed(() => [WORKSPACES, 'one', toValue(id)]),
    queryFn: () => projectWorkspacesApi.get(toValue(id)),
  })
}

export function useWorkspaceMutations() {
  const client = useQueryClient()
  const refresh = () => refreshPlaces(client)

  return {
    refresh,
    forget: (id: string) => forgetPlace(client, 'workspace', id),
    create: useMutation({ mutationFn: (input: WorkspaceInput) => projectWorkspacesApi.create(input), onSuccess: refresh }),
    update: useMutation({ mutationFn: (input: { id: string; changes: Partial<WorkspaceInput> }) => projectWorkspacesApi.update(input.id, input.changes), onSuccess: refresh }),
    // The caller refreshes after this one, once it has left the page of the workspace if it must.
    remove: useMutation({ mutationFn: (id: string) => projectWorkspacesApi.remove(id) }),
  }
}
