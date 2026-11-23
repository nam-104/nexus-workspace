import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { cancelPendingConfirm } from '@/composables/useConfirm'

const placeholder = () => import('@/app/pages/PlaceholderPage.vue')

// Every route declares who may open it in meta.access and which frame it sits in in meta.layout (see types/router.d.ts):
// the guard in guards.ts enforces the first, App.vue applies the second.
const routes: RouteRecordRaw[] = [
  { path: '/', name: 'home', component: () => import('@/app/pages/HomePage.vue'), meta: { layout: 'app', titleKey: 'menu.dashboard' } },
  {
    path: '/members',
    name: 'members',
    component: () => import('@/modules/members/pages/MembersPage.vue'),
    meta: { layout: 'app', permission: 'member.view', titleKey: 'members.title' },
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
  { path: '/forgot-password', name: 'forgot-password', component: () => import('@/app/pages/ForgotPasswordPage.vue'), meta: { layout: 'auth', access: 'public', titleKey: 'shell.forgotPassword' } },
  { path: '/reset-password', name: 'reset-password', component: () => import('@/app/pages/ResetPasswordPage.vue'), meta: { layout: 'auth', access: 'public', titleKey: 'shell.resetPassword' } },
  { path: '/workspaces', name: 'workspaces', component: () => import('@/app/pages/WorkspacesPage.vue'), meta: { layout: 'auth', access: 'user', titleKey: 'shell.workspaces' } },
  { path: '/403', name: 'forbidden', component: () => import('@/app/pages/ForbiddenPage.vue'), meta: { layout: 'auth', access: 'user', titleKey: 'shell.forbidden' } },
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
