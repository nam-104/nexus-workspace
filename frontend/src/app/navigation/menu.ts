import type { Component } from 'vue'
import { BadgeCheck, Building2, Contact, FolderKanban, Folders, IdCard, KeyRound, LayoutDashboard, Network, Settings, ShieldCheck, SquareKanban, Users, UsersRound } from 'lucide-vue-next'

// One entry of the sidebar. A group has children and no `to`; a leaf has `to`. `permission` is any-of when a list: the
// entry is hidden without it (it only decides what is shown, the endpoints check again). `plan` is the subscription
// plan that unlocks the entry: declared now so entries need not change later, but nothing reads it yet.
export interface MenuItem {
  key: string
  labelKey: string
  icon: Component
  to?: string
  permission?: string | string[]
  plan?: string
  children?: MenuItem[]
}

// The workspace menu. Business modules add their entries as they arrive (P1-15 onwards).
export const APP_MENU: MenuItem[] = [
  { key: 'dashboard', labelKey: 'menu.dashboard', icon: LayoutDashboard, to: '/' },
  {
    key: 'project-group',
    labelKey: 'menu.projectGroup',
    icon: FolderKanban,
    children: [
      { key: 'projects', labelKey: 'menu.projects', icon: SquareKanban, to: '/projects', permission: 'project.view' },
      { key: 'project-workspaces', labelKey: 'menu.projectWorkspaces', icon: Folders, to: '/project-workspaces', permission: 'project_workspace.view' },
    ],
  },
  { key: 'members', labelKey: 'menu.members', icon: Users, to: '/members', permission: ['member.view', 'member.invite'] },
  {
    key: 'hr',
    labelKey: 'menu.hr',
    icon: Contact,
    children: [
      { key: 'employees', labelKey: 'menu.employees', icon: IdCard, to: '/employees', permission: 'employee.view' },
      { key: 'teams', labelKey: 'menu.teams', icon: UsersRound, to: '/teams', permission: 'team.view' },
    ],
  },
  {
    key: 'organization',
    labelKey: 'menu.organization',
    icon: Building2,
    children: [
      { key: 'departments', labelKey: 'menu.departments', icon: Network, to: '/organization/departments', permission: 'department.view' },
      { key: 'positions', labelKey: 'menu.positions', icon: BadgeCheck, to: '/organization/positions', permission: 'position.view' },
    ],
  },
  { key: 'integration-tokens', labelKey: 'menu.integrationTokens', icon: KeyRound, to: '/integration-tokens', permission: 'integration_token.manage' },
  { key: 'roles', labelKey: 'menu.roles', icon: ShieldCheck, to: '/roles', permission: 'role.view' },
  { key: 'settings', labelKey: 'menu.settings', icon: Settings, to: '/settings', permission: 'workspace.view' },
]

// The platform administration menu: nothing to administer yet.
export const PLATFORM_MENU: MenuItem[] = []
