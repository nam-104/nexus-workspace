import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import ServerErrorPage from '@/app/pages/ServerErrorPage.vue'
import ErrorBoundary from '@/components/feedback/ErrorBoundary.vue'
import OfflineBanner from '@/components/feedback/OfflineBanner.vue'
import { useToast } from '@/composables/useToast'
import { i18n } from '@/i18n'

const mounted: VueWrapper[] = []

afterEach(() => {
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
  vi.restoreAllMocks()
  useToast().clear()
})

const setOnline = (value: boolean) => {
  vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(value)
  window.dispatchEvent(new Event(value ? 'online' : 'offline'))
}

describe('ServerErrorPage', () => {
  it('names the problem and offers to reload or go home', () => {
    const wrapper = mount(ServerErrorPage, { global: { plugins: [i18n] } })
    expect(wrapper.get('h1').text()).toBe('Đã có sự cố')
    expect(wrapper.get('a').attributes('href')).toBe('/')
    expect(wrapper.get('a').text()).toBe('Về trang chủ')
  })

  it('reloads the page on retry', async () => {
    const reload = vi.fn()
    const original = window.location
    Object.defineProperty(window, 'location', { configurable: true, value: { ...original, reload } })
    try {
      const wrapper = mount(ServerErrorPage, { global: { plugins: [i18n] } })
      await wrapper.get('button').trigger('click')
      expect(reload).toHaveBeenCalledOnce()
    } finally {
      Object.defineProperty(window, 'location', { configurable: true, value: original })
    }
  })
})

describe('OfflineBanner', () => {
  beforeEach(() => setOnline(true))

  it('shows a strip while offline and removes it, with a message, when the network is back', async () => {
    const wrapper = mount(OfflineBanner, { global: { plugins: [i18n] } })
    mounted.push(wrapper)
    expect(wrapper.find('[role="status"]').exists()).toBe(false)

    setOnline(false)
    await flushPromises()
    expect(wrapper.get('[role="status"]').text()).toContain('ngoại tuyến')
    expect(useToast().toasts.value).toHaveLength(0)

    setOnline(true)
    await flushPromises()
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    expect(useToast().toasts.value.map((toast) => toast.message)).toEqual(['Đã kết nối lại.'])
  })

  it('says nothing about being back when it was never offline', async () => {
    const wrapper = mount(OfflineBanner, { global: { plugins: [i18n] } })
    mounted.push(wrapper)
    await flushPromises()
    expect(useToast().toasts.value).toHaveLength(0)
  })
})

describe('ErrorBoundary', () => {
  // Plain objects, not defineComponent: the lint rule wants one component per file. A throw in setup is a drawing error.
  const Broken = {
    setup() {
      throw new Error('boom')
    },
    render: () => null,
  }
  const Fine = { render: () => h('p', { id: 'fine' }, 'Ổn') }
  const Clicker = {
    render: () =>
      h(
        'button',
        {
          onClick: () => {
            throw new Error('handler boom')
          },
        },
        'Bấm',
      ),
  }

  async function visit(path: string, onError?: () => void) {
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', component: Fine },
        { path: '/broken', component: Broken },
        { path: '/click', component: Clicker },
      ],
    })
    await router.push(path)
    const pinia = createPinia()
    setActivePinia(pinia)
    const wrapper = mount(
      { render: () => h(ErrorBoundary, null, { default: () => h(RouterView) }) },
      { global: { plugins: [i18n, router, pinia], config: { errorHandler: onError } }, attachTo: document.body },
    )
    mounted.push(wrapper)
    await flushPromises()
    return { wrapper, router }
  }

  it('lets a healthy page through', async () => {
    const { wrapper } = await visit('/')
    expect(wrapper.find('#fine').exists()).toBe(true)
    expect(wrapper.find('h1').exists()).toBe(false)
  })

  it('replaces a page that breaks while it is drawn by the error page', async () => {
    const log = vi.spyOn(console, 'error').mockImplementation(() => {})
    const { wrapper } = await visit('/broken')
    expect(wrapper.get('h1').text()).toBe('Đã có sự cố')
    expect(log).toHaveBeenCalled()
  })

  it('puts the application back on the next navigation', async () => {
    vi.spyOn(console, 'error').mockImplementation(() => {})
    const { wrapper, router } = await visit('/broken')
    await router.push('/')
    await flushPromises()
    expect(wrapper.find('#fine').exists()).toBe(true)
    expect(wrapper.find('h1').exists()).toBe(false)
  })

  it('leaves an error thrown in an event handler alone: the page is still there', async () => {
    const handler = vi.fn()
    const { wrapper } = await visit('/click', handler)
    await wrapper.get('button').trigger('click')
    await flushPromises()
    expect(wrapper.find('h1').exists()).toBe(false)
    expect(wrapper.find('button').exists()).toBe(true)
    expect(handler).toHaveBeenCalled()
  })
})
