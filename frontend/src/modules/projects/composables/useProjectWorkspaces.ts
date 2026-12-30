import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { projectWorkspacesApi, type WorkspaceInput } from '@/modules/projects/services/projectWorkspacesApi'
import type { WorkspaceRole } from '@/modules/projects/types'

// What the project workspace screens read and change, kept by Vue Query under ['project-workspaces', ...] (forgotten with the
// tenant, see setupHttp).
const WORKSPACES = 'project-workspaces'
type Params = Record<string, string | number>

export function useWorkspaceList(params: MaybeRefOrGetter<Params>) {
  return useQuery({
    queryKey: computed(() => [WORKSPACES, 'list', toValue(params)]),
    queryFn: () => projectWorkspacesApi.list(toValue(params)),
    placeholderData: keepPreviousData,
  })
}

export function useWorkspace(id: MaybeRefOrGetter<string>) {
  return useQuery({
    queryKey: computed(() => [WORKSPACES, 'one', toValue(id)]),
    queryFn: () => projectWorkspacesApi.get(toValue(id)),
  })
}

export function useWorkspaceMembers(id: MaybeRefOrGetter<string>, params: MaybeRefOrGetter<Params>) {
  return useQuery({
    queryKey: computed(() => [WORKSPACES, 'members', toValue(id), toValue(params)]),
    queryFn: () => projectWorkspacesApi.members(toValue(id), toValue(params)),
    placeholderData: keepPreviousData,
  })
}

// Under a key of its own: adding someone refreshes the members, while the list a person is picking from stays still under
// their pointer (whoever was added is marked). It is not kept: opened again, it is asked again.
export function useMemberCandidates(id: MaybeRefOrGetter<string>, params: MaybeRefOrGetter<Params>) {
  return useQuery({
    queryKey: computed(() => ['project-workspace-candidates', toValue(id), toValue(params)]),
    queryFn: () => projectWorkspacesApi.candidates(toValue(id), toValue(params)),
    placeholderData: keepPreviousData,
    gcTime: 0,
  })
}

export function useWorkspaceMutations() {
  const client = useQueryClient()
  const refresh = () => client.invalidateQueries({ queryKey: [WORKSPACES] })
  // A workspace that is gone, or that the person has just left, is not asked for again: the answer would only be a 404 or 403.
  const forget = (id: string): void => {
    client.removeQueries({ queryKey: [WORKSPACES, 'one', id] })
    client.removeQueries({ queryKey: [WORKSPACES, 'members', id] })
  }

  return {
    refresh,
    forget,
    create: useMutation({ mutationFn: (input: WorkspaceInput) => projectWorkspacesApi.create(input), onSuccess: refresh }),
    update: useMutation({ mutationFn: (input: { id: string; changes: Partial<WorkspaceInput> }) => projectWorkspacesApi.update(input.id, input.changes), onSuccess: refresh }),
    // The caller refreshes after these two, once it has left the page of the workspace if it must.
    remove: useMutation({ mutationFn: (id: string) => projectWorkspacesApi.remove(id) }),
    removeMember: useMutation({ mutationFn: (input: { id: string; userId: string }) => projectWorkspacesApi.removeMember(input.id, input.userId) }),
    addMember: useMutation({ mutationFn: (input: { id: string; userId: string; role: WorkspaceRole }) => projectWorkspacesApi.addMember(input.id, input.userId, input.role), onSuccess: refresh }),
    changeRole: useMutation({ mutationFn: (input: { id: string; userId: string; role: WorkspaceRole }) => projectWorkspacesApi.changeRole(input.id, input.userId, input.role), onSuccess: refresh }),
  }
}
