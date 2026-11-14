import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'

const routes: RouteRecordRaw[] = [{ path: '/', name: 'home', component: () => import('@/app/pages/HomePage.vue') }]

// Developer preview of the shared components. The condition is a build-time constant, so the page and its chunk are
// left out of a production build.
if (import.meta.env.VITE_PLAYGROUND === 'true') {
  routes.push({ path: '/playground', name: 'playground', component: () => import('@/app/pages/PlaygroundPage.vue') })
}

export const router = createRouter({ history: createWebHistory(), routes })
