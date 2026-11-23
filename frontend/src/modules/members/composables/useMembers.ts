import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { membersApi } from '@/modules/members/services/membersApi'

// What the member screens read and change, kept by Vue Query under ['members', ...] (forgotten with the workspace, see setupHttp).
const MEMBERS = 'members'

// `enabled` false does not ask at all (for a person who may not list members, so no 403 is provoked).
export function useMemberList(params: MaybeRefOrGetter<Record<string, string | number>>, enabled: MaybeRefOrGetter<boolean> = true) {
  return useQuery({
    queryKey: computed(() => [MEMBERS, 'list', toValue(params)]),
    queryFn: () => membersApi.list(toValue(params)),
    placeholderData: keepPreviousData,
    enabled: () => toValue(enabled),
  })
}

export function useReplaceMemberRoles() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: (input: { userId: string; roleIds: string[] }) => membersApi.replaceRoles(input.userId, input.roleIds),
    // The list shows the roles, and a role's page may show who holds it.
    onSettled: () => client.invalidateQueries({ queryKey: [MEMBERS] }),
  })
}
