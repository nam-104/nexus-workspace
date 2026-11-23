import { http } from '@/services/http'
import type { IntegrationToken, IssuedToken, IssueTokenInput } from '@/modules/integrations/types'

// The integration token endpoints of the Tenant module: the tokens other systems use to call the API of this workspace.
export const tokensApi = {
  // At most 50 per workspace, so the list is not paged.
  async list(): Promise<IntegrationToken[]> {
    return (await http.get<{ data: IntegrationToken[] }>('/integration-tokens')).data
  },

  // The answer holds the secret, which the server shows this once.
  async create(input: IssueTokenInput): Promise<IssuedToken> {
    return (await http.post<{ data: IssuedToken }>('/integration-tokens', input)).data
  },

  async revoke(id: string): Promise<void> {
    await http.delete<void>(`/integration-tokens/${id}`)
  },
}
