import { PROJECT_ROLES, WORKSPACE_ROLES, type MemberRole } from '@/modules/projects/types'

// People are put in a project workspace and in a project in the same way, with the same components. This is what differs:
// the roles, the permissions and the block of texts (src/locales/vi.json), which has the same keys for both.
export interface MemberPlace {
  kind: 'workspace' | 'project'
  id: string
  name: string
  canManage: boolean
}

interface PlaceKind {
  words: 'projectWorkspaces' | 'projects'
  roles: readonly MemberRole[]
  // The role that manages the place and its people.
  lead: MemberRole
  view: string
  manage: string
}

export const PLACE_KINDS: Record<MemberPlace['kind'], PlaceKind> = {
  workspace: { words: 'projectWorkspaces', roles: WORKSPACE_ROLES, lead: 'OWNER', view: 'project_workspace.view', manage: 'project_workspace.manage_members' },
  project: { words: 'projects', roles: PROJECT_ROLES, lead: 'MANAGER', view: 'project.view', manage: 'project.manage_members' },
}
