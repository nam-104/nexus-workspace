// One person of the workspace as the member list shows them (GET /members): who they are, their status, their roles and the employee record they are linked to.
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
  // For a SUSPENDED member: EMPLOYEE_TERMINATED when their employee left, null when somebody suspended them by hand (and for everyone not suspended).
  suspension_reason: 'EMPLOYEE_TERMINATED' | null
  is_owner: boolean
  // The employee record the member is linked to (its id), or null when they are not linked.
  employee_id: string | null
  roles: MemberRole[]
  joined_at: string
}

// open can still be accepted, expired could be but its time is over, accepted and revoked have ended.
export type InvitationStatus = 'open' | 'expired' | 'accepted' | 'revoked'

// An invitation as the people who send them see it (the token is never in it).
export interface Invitation {
  id: string
  email: string
  status: InvitationStatus
  expires_at: string
  invited_by_user_id: string
  role_ids: string[]
  link_employee_by_email: boolean
  created_at: string
}

export interface InvitationBody {
  email: string
  full_name: string
  role_ids?: string[]
  link_employee_by_email?: boolean
}

// What the screen of the invited person is told before they accept: whether they must choose a password.
export interface InspectedInvitation {
  needs_password: boolean
  expires_at: string
}

export interface JoinedWorkspace {
  tenant_id: string
  name: string
  slug: string
}
