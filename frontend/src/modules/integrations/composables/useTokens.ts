import { useMutation, useQuery, useQueryClient } from '@tanstack/vue-query'
import { tokensApi } from '@/modules/integrations/services/tokensApi'
import type { IssueTokenInput } from '@/modules/integrations/types'

// Kept by Vue Query under ['integration-tokens', ...] (forgotten with the workspace, see setupHttp).
const TOKENS = 'integration-tokens'

export function useTokenList() {
  return useQuery({ queryKey: [TOKENS, 'list'], queryFn: () => tokensApi.list() })
}

export function useTokenMutations() {
  const client = useQueryClient()
  const refresh = () => client.invalidateQueries({ queryKey: [TOKENS] })

  return {
    // gcTime 0: the answer holds the secret, so the cache must not keep it once the dialog has taken it.
    create: useMutation({ mutationFn: (input: IssueTokenInput) => tokensApi.create(input), onSuccess: refresh, gcTime: 0 }),
    // Settled, not only successful: a token that was already gone (404) should leave the list too.
    revoke: useMutation({ mutationFn: (id: string) => tokensApi.revoke(id), onSettled: refresh }),
  }
}
