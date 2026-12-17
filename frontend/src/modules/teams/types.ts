// The shapes the team endpoints answer with (docs/architecture/api-conventions.md; Scribe group Teams).
// A team belongs to one department for good; people of any department can be in it.
export interface Team {
  id: string
  department_id: string
  name: string
  created_at: string
}

// A person in a team is named by employee id only: the employee list answers for the rest.
export interface TeamMember {
  team_id: string
  employee_id: string
  created_at: string
}
