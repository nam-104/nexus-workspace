import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import LoginPage from '@/app/pages/LoginPage.vue'
import { useAuth } from '@/composables/useAuth'
import { i18n } from '@/i18n'
import { ApiError } from '@/services/http'

const mounted: VueWrapper[] = []

async function open(query = '') {
  const home = { render: () => null }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'home', component: home },
      { path: '/login', name: 'login', component: LoginPage },
      { path: '/forgot-password', name: 'forgot-password', component: home },
      { path: '/employees', component: home },
    ],
  })
  await router.push(`/login${query}`)
  const pinia = createPinia()
  setActivePinia(pinia)
  const auth = useAuth()
  const login = vi.spyOn(auth, 'login')
  const wrapper = mount(LoginPage, { global: { plugins: [i18n, router, pinia] }, attachTo: document.body })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, router, login }
}

async function fill(wrapper: VueWrapper, email: string, password: string) {
  await wrapper.get('input[type="email"]').setValue(email)
  await wrapper.get('input[autocomplete="current-password"]').setValue(password)
}

const submit = async (wrapper: VueWrapper) => {
  await wrapper.get('form').trigger('submit')
  await flushPromises()
}

beforeEach(() => vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] }))

afterEach(() => {
  vi.useRealTimers()
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
})

describe('LoginPage', () => {
  it('asks for both fields before it calls the server', async () => {
    const { wrapper, login } = await open()
    await submit(wrapper)
    expect(login).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Vui lòng nhập email')
    expect(wrapper.text()).toContain('Vui lòng nhập mật khẩu')
  })

  it('signs in and goes to the page named by ?redirect=', async () => {
    const { wrapper, router, login } = await open('?redirect=/employees')
    login.mockResolvedValue({ id: '1', email: 'a@b.c', full_name: 'A', avatar_url: null, status: 'ACTIVE' })
    await fill(wrapper, ' a@b.c ', 'secret')
    await submit(wrapper)
    expect(login).toHaveBeenCalledWith('a@b.c', 'secret')
    expect(router.currentRoute.value.path).toBe('/employees')
  })

  it.each(['https://evil.example', '//evil.example', 'javascript:alert(1)'])('ignores the unsafe redirect %s', async (target) => {
    const { wrapper, router, login } = await open(`?redirect=${encodeURIComponent(target)}`)
    login.mockResolvedValue({ id: '1', email: 'a@b.c', full_name: 'A', avatar_url: null, status: 'ACTIVE' })
    await fill(wrapper, 'a@b.c', 'secret')
    await submit(wrapper)
    expect(router.currentRoute.value.path).toBe('/')
  })

  it('says the same thing for a wrong e-mail and a wrong password', async () => {
    const { wrapper, login } = await open()
    login.mockRejectedValue(new ApiError({ status: 422, code: 'invalid_credentials', message: 'x' }))
    await fill(wrapper, 'nobody@b.c', 'wrong')
    await submit(wrapper)
    expect(wrapper.get('[role="alert"]').text()).toBe('Email hoặc mật khẩu không chính xác.')
  })

  it('shows the field errors of a validation answer under their fields', async () => {
    const { wrapper, login } = await open()
    login.mockRejectedValue(new ApiError({ status: 422, code: 'validation_failed', message: 'x', fields: { email: ['Email không hợp lệ'] } }))
    await fill(wrapper, 'a', 'secret')
    await submit(wrapper)
    expect(wrapper.text()).toContain('Email không hợp lệ')
  })

  it('explains a disabled account', async () => {
    const { wrapper, login } = await open()
    login.mockRejectedValue(new ApiError({ status: 403, code: 'account_disabled', message: 'x' }))
    await fill(wrapper, 'a@b.c', 'secret')
    await submit(wrapper)
    expect(wrapper.text()).toContain('Tài khoản của bạn đang bị khoá')
  })

  it('shuts the form for the time the server asked and opens it again', async () => {
    const { wrapper, login } = await open()
    login.mockRejectedValue(new ApiError({ status: 429, code: 'too_many_requests', message: 'x', retryAfter: 3 }))
    await fill(wrapper, 'a@b.c', 'secret')
    await submit(wrapper)
    expect(wrapper.get('[role="status"]').text()).toContain('3 giây')
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined()

    await submit(wrapper)
    expect(login).toHaveBeenCalledTimes(1)

    vi.advanceTimersByTime(3000)
    await flushPromises()
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined()
  })

  it('does not send the form twice while it is being sent', async () => {
    const { wrapper, login } = await open()
    login.mockReturnValue(new Promise(() => {}))
    await fill(wrapper, 'a@b.c', 'secret')
    await submit(wrapper)
    await submit(wrapper)
    expect(login).toHaveBeenCalledTimes(1)
    expect(wrapper.get('button[type="submit"]').attributes('aria-busy')).toBe('true')
  })

  it('shows and hides the password with a named, pressed-state button', async () => {
    const { wrapper } = await open()
    const field = wrapper.get('input[autocomplete="current-password"]')
    expect(field.attributes('type')).toBe('password')
    await wrapper.get('button[aria-label="Hiện mật khẩu"]').trigger('click')
    expect(field.attributes('type')).toBe('text')
    expect(wrapper.get('button[aria-label="Ẩn mật khẩu"]').attributes('aria-pressed')).toBe('true')
  })

  it('links to the forgotten-password page', async () => {
    const { wrapper } = await open()
    expect(wrapper.get('a').attributes('href')).toBe('/forgot-password')
  })
})
