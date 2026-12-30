import { keepPreviousData, useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import type { MemberPlace } from '@/modules/projects/memberPlaces'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { projectWorkspacesApi } from '@/modules/projects/services/projectWorkspacesApi'
import type { MemberCandidate, MemberRole, PlaceMember } from '@/modules/projects/types'
import type { Paginated } from '@/types/api'

type Params = Record<string, string | number>
type Place = MaybeRefOrGetter<Pick<MemberPlace, 'kind' | 'id'>>

interface PlaceMembersApi {
  members(id: string, params: Params): Promise<Paginated<PlaceMember>>
  candidates(id: string, params: Params): Promise<Paginated<MemberCandidate>>
  addMember(id: string, userId: string, role: MemberRole): Promise<PlaceMember>
  changeRole(id: string, userId: string, role: MemberRole): Promise<PlaceMember>
  removeMember(id: string, userId: string): Promise<void>
}

const API: Record<MemberPlace['kind'], PlaceMembersApi> = { workspace: projectWorkspacesApi, project: projectsApi }

// The first part of every key: ['project-workspaces', ...] and ['projects', ...] (forgotten with the tenant, see setupHttp).
export const PLACE_KEYS = { workspace: 'project-workspaces', project: 'projects' } as const

// Workspaces and projects are read again together: who is in a workspace, and as what, decides what they may do in its projects.
export async function refreshPlaces(client: QueryClient): Promise<void> {
  await Promise.all(Object.values(PLACE_KEYS).map((key) => client.invalidateQueries({ queryKey: [key] })))
}

// A place that is gone, or that the person has just left, is not asked for again: the answer would only be a 404 or 403.
export function forgetPlace(client: QueryClient, kind: MemberPlace['kind'], id: string): void {
  client.removeQueries({ queryKey: [PLACE_KEYS[kind], 'one', id] })
  client.removeQueries({ queryKey: [PLACE_KEYS[kind], 'members', id] })
}

export function usePlaceMembers(place: Place, params: MaybeRefOrGetter<Params>) {
  return useQuery({
    queryKey: computed(() => [PLACE_KEYS[toValue(place).kind], 'members', toValue(place).id, toValue(params)]),
    queryFn: () => API[toValue(place).kind].members(toValue(place).id, toValue(params)),
    placeholderData: keepPreviousData,
  })
}

// Under a key of its own: adding someone refreshes the members, while the list a person is picking from stays still under
// their pointer (whoever was added is marked). It is not kept: opened again, it is asked again.
export function usePlaceCandidates(place: Place, params: MaybeRefOrGetter<Params>) {
  return useQuery({
    queryKey: computed(() => ['project-place-candidates', toValue(place).kind, toValue(place).id, toValue(params)]),
    queryFn: () => API[toValue(place).kind].candidates(toValue(place).id, toValue(params)),
    placeholderData: keepPreviousData,
    gcTime: 0,
  })
}

export function usePlaceMemberMutations(place: Place) {
  const client = useQueryClient()
  const refresh = () => refreshPlaces(client)
  const api = () => API[toValue(place).kind]

  return {
    refresh,
    addMember: useMutation({ mutationFn: (input: { userId: string; role: MemberRole }) => api().addMember(toValue(place).id, input.userId, input.role), onSuccess: refresh }),
    changeRole: useMutation({ mutationFn: (input: { userId: string; role: MemberRole }) => api().changeRole(toValue(place).id, input.userId, input.role), onSuccess: refresh }),
    // The caller refreshes after this one, once it has left the page if it must.
    removeMember: useMutation({ mutationFn: (userId: string) => api().removeMember(toValue(place).id, userId) }),
  }
}
