import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { cancelPendingConfirm } from '@/composables/useConfirm'

const routes: RouteRecordRaw[] = [{ path: '/', name: 'home', component: () => import('@/app/pages/HomePage.vue') }]

// Developer preview of the shared components. The condition is a build-time constant, so the page and its chunk are
// left out of a production build.
if (import.meta.env.VITE_PLAYGROUND === 'true') {
  routes.push({ path: '/playground', name: 'playground', component: () => import('@/app/pages/PlaygroundPage.vue') })
}

export const router = createRouter({ history: createWebHistory(), routes })

// A question left open when the user navigates away is answered "no", so its caller's promise settles.
router.afterEach(cancelPendingConfirm)
