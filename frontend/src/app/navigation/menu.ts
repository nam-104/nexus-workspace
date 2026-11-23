import type { Component } from 'vue'
import { KeyRound, LayoutDashboard, Settings, ShieldCheck, Users } from 'lucide-vue-next'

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
  { key: 'members', labelKey: 'menu.members', icon: Users, to: '/members', permission: 'member.view' },
  { key: 'integration-tokens', labelKey: 'menu.integrationTokens', icon: KeyRound, to: '/integration-tokens', permission: 'integration_token.manage' },
  { key: 'roles', labelKey: 'menu.roles', icon: ShieldCheck, to: '/roles', permission: 'role.view' },
  { key: 'settings', labelKey: 'menu.settings', icon: Settings, to: '/settings', permission: 'workspace.view' },
]

// The platform administration menu: nothing to administer yet.
export const PLATFORM_MENU: MenuItem[] = []
