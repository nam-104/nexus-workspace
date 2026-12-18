import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { invitationsApi } from '@/modules/members/services/invitationsApi'
import type { InvitationBody } from '@/modules/members/types'

// What the invitation screen reads and changes, kept by Vue Query under ['invitations', ...] (forgotten with the workspace, see setupHttp).
const INVITATIONS = 'invitations'

export function useInvitationList(params: MaybeRefOrGetter<Record<string, string | number>>, enabled: MaybeRefOrGetter<boolean> = true) {
  return useQuery({
    queryKey: computed(() => [INVITATIONS, 'list', toValue(params)]),
    queryFn: () => invitationsApi.list(toValue(params)),
    placeholderData: keepPreviousData,
    enabled: () => toValue(enabled),
  })
}

export function useInvitationMutations() {
  const client = useQueryClient()
  // An invitation also makes (or takes away) a waiting member, so the member list is read again with it.
  const settled = () => Promise.all([client.invalidateQueries({ queryKey: [INVITATIONS] }), client.invalidateQueries({ queryKey: ['members'] })])
  return {
    invite: useMutation({ mutationFn: (body: InvitationBody) => invitationsApi.invite(body), onSettled: settled }),
    resend: useMutation({ mutationFn: (id: string) => invitationsApi.resend(id), onSettled: settled }),
    revoke: useMutation({ mutationFn: (id: string) => invitationsApi.revoke(id), onSettled: settled }),
  }
}
