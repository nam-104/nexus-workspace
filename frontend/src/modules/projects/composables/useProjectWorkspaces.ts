import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { usePermission } from '@/composables/usePermission'
import { forgetPlace, PLACE_KEYS, refreshPlaces } from '@/modules/projects/composables/usePlaceMembers'
import { projectWorkspacesApi, type WorkspaceInput } from '@/modules/projects/services/projectWorkspacesApi'
import type { ProjectWorkspace } from '@/modules/projects/types'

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

const PAGE = 100
const MOST_PAGES = 10

// Every workspace the person sees, by name, to choose one from and to name the workspace of a project (which carries only
// its id). Past the first thousand the rest is left out. Not asked for without project_workspace.view: the list is then empty.
export function useWorkspaceOptions() {
  const permission = usePermission()
  const query = useQuery({
    queryKey: [WORKSPACES, 'options'],
    enabled: computed(() => permission.can('project_workspace.view')),
    queryFn: async () => {
      const all: ProjectWorkspace[] = []
      for (let page = 1; page <= MOST_PAGES; page++) {
        const { data, meta } = await projectWorkspacesApi.list({ page, per_page: PAGE, sort: 'name' })
        all.push(...data)
        if (page * PAGE >= meta.total) break
      }
      return all
    },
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
