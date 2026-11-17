import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { createMemoryHistory, createRouter, type RouteRecordRaw } from 'vue-router'
import App from '@/App.vue'
import { i18n } from '@/i18n'
import { fakeViewport } from '../support/viewport'

// App.vue puts the page into the frame its route names (meta.layout).
const page = { render: () => h('p', { id: 'page' }, 'Trang') }
const routes: RouteRecordRaw[] = [
  { path: '/', component: page, meta: { layout: 'app' } },
  { path: '/admin', component: page, meta: { layout: 'platform' } },
  { path: '/login', component: page, meta: { layout: 'auth' } },
  { path: '/bare', component: page },
]

const mounted: VueWrapper[] = []

async function visit(path: string) {
  const router = createRouter({ history: createMemoryHistory(), routes })
  await router.push(path)
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = mount(App, { global: { plugins: [i18n, router, pinia] }, attachTo: document.body })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, router }
}

beforeEach(() => {
  localStorage.clear()
  fakeViewport(1400)
})

afterEach(() => {
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
  vi.unstubAllGlobals()
})

describe('App', () => {
  it('puts a page of a workspace in the app frame: topbar, sidebar and main', async () => {
    const { wrapper } = await visit('/')
    expect(wrapper.find('header').exists()).toBe(true)
    expect(wrapper.find('aside').exists()).toBe(true)
    expect(wrapper.get('main #page').text()).toBe('Trang')
    expect(wrapper.text()).not.toContain('Quản trị hệ thống')
  })

  it('puts a platform page in the platform frame', async () => {
    const { wrapper } = await visit('/admin')
    expect(wrapper.get('header').text()).toContain('Quản trị hệ thống')
    expect(wrapper.get('main #page').text()).toBe('Trang')
  })

  it('puts a sign-in page in the centered frame, with no sidebar', async () => {
    const { wrapper } = await visit('/login')
    expect(wrapper.find('aside').exists()).toBe(false)
    expect(wrapper.find('header').exists()).toBe(false)
    expect(wrapper.get('main #page').text()).toBe('Trang')
  })

  it('shows a page that names no layout bare, with no landmark added', async () => {
    const { wrapper } = await visit('/bare')
    expect(wrapper.find('main').exists()).toBe(false)
    expect(wrapper.find('header').exists()).toBe(false)
    expect(wrapper.get('#page').text()).toBe('Trang')
  })

  it('changes the frame with the page', async () => {
    const { wrapper, router } = await visit('/login')
    await router.push('/')
    await flushPromises()
    expect(wrapper.find('aside').exists()).toBe(true)
    await router.push('/login')
    await flushPromises()
    expect(wrapper.find('aside').exists()).toBe(false)
  })

  it('keeps the same frame between two pages that ask for it, so the sidebar choice is not lost', async () => {
    const { wrapper, router } = await visit('/')
    const sidebar = wrapper.get('aside').element
    await router.push({ path: '/', query: { x: '1' } })
    await flushPromises()
    expect(wrapper.get('aside').element).toBe(sidebar)
  })
})
