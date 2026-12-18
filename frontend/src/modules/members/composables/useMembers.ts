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

// Status and employee link change what the list shows, and what an employee's screen says about their member.
export function useMemberMutations() {
  const client = useQueryClient()
  const settled = () => Promise.all([client.invalidateQueries({ queryKey: [MEMBERS] }), client.invalidateQueries({ queryKey: ['employees'] })])
  return {
    suspend: useMutation({ mutationFn: (input: { userId: string; reason: string | null }) => membersApi.suspend(input.userId, input.reason), onSettled: settled }),
    reactivate: useMutation({ mutationFn: (userId: string) => membersApi.reactivate(userId), onSettled: settled }),
    linkEmployee: useMutation({ mutationFn: (input: { userId: string; employeeId: string }) => membersApi.linkEmployee(input.userId, input.employeeId), onSettled: settled }),
    unlinkEmployee: useMutation({ mutationFn: (userId: string) => membersApi.unlinkEmployee(userId), onSettled: settled }),
  }
}
