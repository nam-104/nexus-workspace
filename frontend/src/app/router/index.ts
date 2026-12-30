import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { cancelPendingConfirm } from '@/composables/useConfirm'
import { useToast } from '@/composables/useToast'
import { i18n } from '@/i18n'

const placeholder = () => import('@/app/pages/PlaceholderPage.vue')

// Every route declares who may open it in meta.access and which frame it sits in in meta.layout (see types/router.d.ts):
// the guard in guards.ts enforces the first, App.vue applies the second.
const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: () => import('@/app/pages/HomePage.vue'), meta: { layout: 'app', titleKey: 'menu.dashboard' } },
  {
    path: '/members',
    name: 'members',
    component: () => import('@/modules/members/pages/MembersPage.vue'),
    meta: { layout: 'app', permission: ['member.view', 'member.invite'], titleKey: 'members.title' },
  },
  {
    path: '/employees',
    name: 'employees',
    component: () => import('@/modules/employees/pages/EmployeesPage.vue'),
    meta: { layout: 'app', permission: 'employee.view', titleKey: 'employees.title', breadcrumb: [{ labelKey: 'menu.hr' }] },
  },
  {
    path: '/employees/new',
    name: 'employee-new',
    component: () => import('@/modules/employees/pages/EmployeeFormPage.vue'),
    meta: { layout: 'app', permission: 'employee.create', titleKey: 'employees.createTitle' },
  },
  {
    path: '/employees/:id/edit',
    name: 'employee-edit',
    component: () => import('@/modules/employees/pages/EmployeeFormPage.vue'),
    meta: { layout: 'app', permission: 'employee.update', titleKey: 'employees.editCrumb' },
  },
  {
    path: '/teams',
    name: 'teams',
    component: () => import('@/modules/teams/pages/TeamsPage.vue'),
    meta: { layout: 'app', permission: 'team.view', titleKey: 'teams.title', breadcrumb: [{ labelKey: 'menu.hr' }] },
  },
  {
    path: '/project-workspaces',
    name: 'project-workspaces',
    component: () => import('@/modules/projects/pages/ProjectWorkspacesPage.vue'),
    meta: { layout: 'app', permission: 'project_workspace.view', titleKey: 'menu.projectWorkspaces', breadcrumb: [{ labelKey: 'menu.projectGroup' }] },
  },
  {
    path: '/project-workspaces/:id',
    name: 'project-workspace',
    component: () => import('@/modules/projects/pages/ProjectWorkspacePage.vue'),
    meta: { layout: 'app', permission: 'project_workspace.view', titleKey: 'menu.projectWorkspaces' },
  },
  {
    path: '/projects',
    name: 'projects',
    component: () => import('@/modules/projects/pages/ProjectsPage.vue'),
    meta: { layout: 'app', permission: 'project.view', titleKey: 'menu.projects', breadcrumb: [{ labelKey: 'menu.projectGroup' }] },
  },
  {
    path: '/projects/:id',
    name: 'project',
    component: () => import('@/modules/projects/pages/ProjectPage.vue'),
    meta: { layout: 'app', permission: 'project.view', titleKey: 'menu.projects' },
  },
  // Where the e-mails about a task lead. The page of a task comes with P3-13; until then its project answers. The query
  // (?tenant=) goes along.
  { path: '/projects/:id/tasks/:taskId', name: 'project-task', redirect: (to) => ({ name: 'project', params: { id: to.params.id } }) },
  {
    path: '/organization/departments',
    name: 'departments',
    component: () => import('@/modules/organization/pages/DepartmentsPage.vue'),
    meta: { layout: 'app', permission: 'department.view', titleKey: 'organization.departmentsTitle', breadcrumb: [{ labelKey: 'menu.organization' }] },
  },
  {
    path: '/organization/positions',
    name: 'positions',
    component: () => import('@/modules/organization/pages/PositionsPage.vue'),
    meta: { layout: 'app', permission: 'position.view', titleKey: 'organization.positionsTitle', breadcrumb: [{ labelKey: 'menu.organization' }] },
  },
  {
    path: '/integration-tokens',
    name: 'integration-tokens',
    component: () => import('@/modules/integrations/pages/IntegrationTokensPage.vue'),
    meta: { layout: 'app', permission: 'integration_token.manage', titleKey: 'integrationTokens.title' },
  },
  {
    path: '/roles',
    name: 'roles',
    component: () => import('@/modules/authorization/pages/RolesPage.vue'),
    meta: { layout: 'app', permission: 'role.view', titleKey: 'roles.title' },
  },
  {
    path: '/roles/:id',
    name: 'role',
    component: () => import('@/modules/authorization/pages/RoleDetailPage.vue'),
    meta: { layout: 'app', permission: 'role.view', titleKey: 'roles.title' },
  },
  { path: '/login', name: 'login', component: () => import('@/app/pages/LoginPage.vue'), meta: { layout: 'auth', access: 'guest', titleKey: 'shell.login' } },
  { path: '/accept-invitation', name: 'accept-invitation', component: () => import('@/modules/members/pages/AcceptInvitationPage.vue'), meta: { layout: 'auth', access: 'public', titleKey: 'accept.title' } },
  { path: '/forgot-password', name: 'forgot-password', component: () => import('@/app/pages/ForgotPasswordPage.vue'), meta: { layout: 'auth', access: 'public', titleKey: 'shell.forgotPassword' } },
  { path: '/reset-password', name: 'reset-password', component: () => import('@/app/pages/ResetPasswordPage.vue'), meta: { layout: 'auth', access: 'public', titleKey: 'shell.resetPassword' } },
  { path: '/workspaces', name: 'workspaces', component: () => import('@/app/pages/WorkspacesPage.vue'), meta: { layout: 'auth', access: 'user', titleKey: 'shell.workspaces' } },
  {
    path: '/settings',
    name: 'settings',
    component: () => import('@/modules/workspace/pages/WorkspaceSettingsPage.vue'),
    meta: { layout: 'app', permission: 'workspace.view', titleKey: 'workspaceSettings.title' },
  },
  { path: '/403', name: 'forbidden', component: () => import('@/app/pages/ForbiddenPage.vue'), meta: { layout: 'auth', access: 'user', titleKey: 'shell.forbidden' } },
  { path: '/500', name: 'server-error', component: () => import('@/app/pages/ServerErrorPage.vue'), meta: { layout: 'auth', access: 'public', titleKey: 'shell.serverError' } },
]

// Developer preview of the shared components and of the layout. The condition is a build-time constant, so the pages
// and their chunks are left out of a production build.
if (import.meta.env.VITE_PLAYGROUND === 'true') {
  routes.push(
    { path: '/playground', name: 'playground', component: () => import('@/app/pages/PlaygroundPage.vue'), meta: { access: 'public' } },
    { path: '/playground/layout/:section?', name: 'playground-layout', component: () => import('@/app/pages/PlaygroundLayoutPage.vue'), meta: { access: 'public' } },
  )
}

routes.push({ path: '/:pathMatch(.*)*', name: 'not-found', component: placeholder, meta: { layout: 'auth', access: 'public', titleKey: 'shell.notFound' } })

export const router = createRouter({ history: createWebHistory(), routes })

// A question left open when the user navigates away is answered "no", so its caller's promise settles.
router.afterEach(cancelPendingConfirm)

// A page whose code could not be loaded (a deploy replaced the files, the network dropped). With no network the person
// stays where they are and is told so; otherwise the error page answers instead of leaving them on the old page with
// nothing happening.
router.onError(() => {
  if (!navigator.onLine) useToast().error(i18n.global.t('errors.network'))
  else if (router.currentRoute.value.name !== 'server-error') void router.replace({ name: 'server-error' })
})
