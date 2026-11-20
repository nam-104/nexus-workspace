// One person of the workspace as the member list shows them (GET /members): who they are, their status and their roles.
export interface MemberRole {
  id: string
  name: string
  code: string
}

export interface Member {
  id: string
  full_name: string
  email: string
  // ACTIVE, INVITED or SUSPENDED.
  membership_status: string
  is_owner: boolean
  roles: MemberRole[]
  joined_at: string
}
