import type { DataScope } from '@/types/auth'

// One permission a role holds, and at which reach (an on/off permission is held at TENANT).
export interface RoleGrant {
  code: string
  data_scope: DataScope
}

export interface Role {
  id: string
  name: string
  code: string
  is_system: boolean
  // false for the owner role only: it always holds everything and cannot be changed.
  editable: boolean
  permissions: RoleGrant[]
  created_at: string
  updated_at: string
}

// One entry of the catalog of permissions a role can be given (GET /permissions).
export interface PermissionInfo {
  code: string
  module: string
  description: string
  // true: reaches business data and is given at one of `allowed_scopes`; false: on or off.
  scoped: boolean
  allowed_scopes: DataScope[]
}

// What PUT /roles/{role}/permissions takes: a scope only for a scoped permission.
export interface RoleGrantInput {
  code: string
  data_scope?: DataScope
}
