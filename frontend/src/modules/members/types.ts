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
