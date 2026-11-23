// One integration token of the workspace as the list shows it (GET /integration-tokens). The secret is never here.
export interface IntegrationToken {
  id: string
  name: string
  abilities: string[]
  last_used_at: string | null
  expires_at: string | null
  created_at: string
  created_by_user_id: string | null
}

// What creating a token answers (POST /integration-tokens): the secret, once. It is not kept anywhere but in the dialog.
export interface IssuedToken {
  id: string
  name: string
  token: string
  token_type: string
  abilities: string[]
  expires_at: string | null
}

export interface IssueTokenInput {
  name: string
  abilities: string[]
  expires_in_days: number
}
