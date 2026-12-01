// The shapes the Organization endpoints answer with (docs/architecture/api-conventions.md; Scribe groups Departments and Positions).
export interface Department {
  id: string
  parent_id: string | null
  name: string
  code: string
  created_at: string
}

// A node of GET /departments/tree. With a narrow scope a root may still carry the id of a parent the person cannot see.
export interface DepartmentNode {
  id: string
  parent_id: string | null
  name: string
  code: string
  children: DepartmentNode[]
}

export interface Position {
  id: string
  name: string
  code: string
  level: number
  created_at: string
}
