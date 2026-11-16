// The shapes the API answers with for the signed-in person (docs/architecture/api-conventions.md).
export interface User {
  id: string
  email: string
  full_name: string
  avatar_url: string | null
  status: string
}

export interface Workspace {
  id: string
  name: string
  slug: string
  status: string
  membership_status: string
  is_owner: boolean
}

// How much data a permission reaches, from the narrowest to the widest (App\Shared\Contracts\DataScope).
export const DATA_SCOPES = ['OWN', 'PARTICIPANT', 'TEAM', 'DEPARTMENT', 'TENANT'] as const
export type DataScope = (typeof DATA_SCOPES)[number]

export interface MyPermissions {
  permissions: Record<string, DataScope>
  is_owner: boolean
}
