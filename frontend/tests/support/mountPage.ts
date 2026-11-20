import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { h, type Component } from 'vue'
import { createMemoryHistory, createRouter, RouterView, type RouteRecordRaw } from 'vue-router'
import ConfirmHost from '@/components/feedback/ConfirmHost.vue'
import { cancelPendingConfirm } from '@/composables/useConfirm'
import { usePermission } from '@/composables/usePermission'
import { i18n } from '@/i18n'
import type { DataScope } from '@/types/auth'

// A page of a module as the application mounts it: real router (memory history), Pinia, i18n and Vue Query (no retries),
// the question dialog on the side, and the person's permissions already known. Only what the page fetches is faked, by
// the test, at the service it calls.
export interface PageRoute {
  path: string
  name: string
  component: Component
  meta?: RouteRecordRaw['meta']
}

const mounted: VueWrapper[] = []

// Takes every page of the test away, with its listeners and timers, and drops a question that was left open.
export function unmountAll(): void {
  cancelPendingConfirm()
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
}

export async function mountPage(routes: PageRoute[], path: string, permissions: readonly string[] | Record<string, DataScope> = []) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', name: 'home', component: { render: () => null } }, ...routes],
  })
  await router.push(path)

  const pinia = createPinia()
  setActivePinia(pinia)
  const grants = Array.isArray(permissions) ? Object.fromEntries((permissions as string[]).map((code) => [code, 'TENANT' as DataScope])) : permissions
  usePermission(pinia).permissions = grants as Record<string, DataScope>

  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 }, mutations: { retry: false } } })
  const host = { render: () => [h(RouterView), h(ConfirmHost)] }
  const wrapper = mount(host, { global: { plugins: [i18n, router, pinia, [VueQueryPlugin, { queryClient }]] }, attachTo: document.body })
  mounted.push(wrapper)
  await flushPromises()

  return { wrapper, router, queryClient }
}

export const settle = async (times = 3): Promise<void> => {
  for (let i = 0; i < times; i++) await flushPromises()
}

// The button of a dialog or page by its visible text (the question dialogs are teleported to the body).
export const buttonByText = (root: VueWrapper | Document, text: string): HTMLButtonElement | undefined => {
  const scope: ParentNode = root instanceof Document ? root : root.element
  return [...scope.querySelectorAll('button')].find((button) => button.textContent?.trim() === text) as HTMLButtonElement | undefined
}

export const bodyButton = (text: string): HTMLButtonElement | undefined => buttonByText(document, text)
