import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import ForgotPasswordPage from '@/app/pages/ForgotPasswordPage.vue'
import ResetPasswordPage from '@/app/pages/ResetPasswordPage.vue'
import { useToast } from '@/composables/useToast'
import { i18n } from '@/i18n'
import { authApi } from '@/services/api/auth'
import { ApiError } from '@/services/http'

vi.mock('@/services/api/auth', () => ({ authApi: { forgotPassword: vi.fn(), resetPassword: vi.fn() } }))

const api = vi.mocked(authApi)
const mounted: VueWrapper[] = []
const LONG = 'mot-mat-khau-dai-hon-12'

async function open(component: typeof ForgotPasswordPage | typeof ResetPasswordPage, path: string) {
  const blank = { render: () => null }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/login', name: 'login', component: blank },
      { path: '/forgot-password', name: 'forgot-password', component },
      { path: '/reset-password', name: 'reset-password', component },
    ],
  })
  await router.push(path)
  setActivePinia(createPinia())
  const wrapper = mount(component, { global: { plugins: [i18n, router] }, attachTo: document.body })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, router }
}

const submit = async (wrapper: VueWrapper) => {
  await wrapper.get('form').trigger('submit')
  await flushPromises()
}

beforeEach(() => {
  vi.resetAllMocks()
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
  useToast().clear()
})

afterEach(() => {
  vi.useRealTimers()
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
})

describe('ForgotPasswordPage', () => {
  const fillEmail = (wrapper: VueWrapper, value: string) => wrapper.get('input[type="email"]').setValue(value)

  it('asks for the e-mail before it calls the server', async () => {
    const { wrapper } = await open(ForgotPasswordPage, '/forgot-password')
    await submit(wrapper)
    expect(api.forgotPassword).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Vui lòng nhập email')
  })

  it('says the same thing whatever the server knows, without repeating the address', async () => {
    api.forgotPassword.mockResolvedValue(undefined)
    const { wrapper } = await open(ForgotPasswordPage, '/forgot-password')
    await fillEmail(wrapper, ' nobody@example.com ')
    await submit(wrapper)
    expect(api.forgotPassword).toHaveBeenCalledWith('nobody@example.com')
    expect(wrapper.get('[role="status"]').text()).toContain('Nếu email này thuộc về một tài khoản')
    expect(wrapper.text()).not.toContain('nobody@example.com')
  })

  it('lets the mail be asked for again only after a pause', async () => {
    api.forgotPassword.mockResolvedValue(undefined)
    const { wrapper } = await open(ForgotPasswordPage, '/forgot-password')
    await fillEmail(wrapper, 'a@b.c')
    await submit(wrapper)
    const resend = () => wrapper.findAll('button').find((button) => button.text().startsWith('Gửi lại'))!
    expect(resend().text()).toBe('Gửi lại sau 30 giây')
    expect(resend().attributes('disabled')).toBeDefined()
    vi.advanceTimersByTime(30_000)
    await flushPromises()
    expect(resend().text()).toBe('Gửi lại')
    expect(resend().attributes('disabled')).toBeUndefined()
    await resend().trigger('click')
    await flushPromises()
    expect(api.forgotPassword).toHaveBeenCalledTimes(2)
  })

  it('goes back to an empty form for another address', async () => {
    api.forgotPassword.mockResolvedValue(undefined)
    const { wrapper } = await open(ForgotPasswordPage, '/forgot-password')
    await fillEmail(wrapper, 'a@b.c')
    await submit(wrapper)
    await wrapper.findAll('button').find((button) => button.text() === 'Dùng email khác')!.trigger('click')
    expect((wrapper.get('input[type="email"]').element as HTMLInputElement).value).toBe('')
  })

  it('shuts the form for the time a 429 asked, and shows it in the form only', async () => {
    api.forgotPassword.mockRejectedValue(new ApiError({ status: 429, code: 'too_many_requests', message: 'x', retryAfter: 5 }))
    const { wrapper } = await open(ForgotPasswordPage, '/forgot-password')
    await fillEmail(wrapper, 'a@b.c')
    await submit(wrapper)
    expect(wrapper.get('[role="status"]').text()).toContain('5 giây')
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined()
    await submit(wrapper)
    expect(api.forgotPassword).toHaveBeenCalledTimes(1)
    vi.advanceTimersByTime(5000)
    await flushPromises()
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
  })

  it('shows the validation message of the server under the field', async () => {
    api.forgotPassword.mockRejectedValue(new ApiError({ status: 422, code: 'validation_failed', message: 'x', fields: { email: ['Email không hợp lệ'] } }))
    const { wrapper } = await open(ForgotPasswordPage, '/forgot-password')
    await fillEmail(wrapper, 'a')
    await submit(wrapper)
    expect(wrapper.text()).toContain('Email không hợp lệ')
  })

  it('does not send the form twice while it is being sent', async () => {
    api.forgotPassword.mockReturnValue(new Promise(() => {}))
    const { wrapper } = await open(ForgotPasswordPage, '/forgot-password')
    await fillEmail(wrapper, 'a@b.c')
    await submit(wrapper)
    await submit(wrapper)
    expect(api.forgotPassword).toHaveBeenCalledTimes(1)
  })

  it('links back to the sign-in page', async () => {
    const { wrapper } = await open(ForgotPasswordPage, '/forgot-password')
    expect(wrapper.get('a').attributes('href')).toBe('/login')
  })
})

describe('ResetPasswordPage', () => {
  const link = '/reset-password?token=abc123&email=an%40example.com'
  const fill = async (wrapper: VueWrapper, password: string, confirmation: string) => {
    const [first, second] = wrapper.findAll('input[autocomplete="new-password"]')
    await first!.setValue(password)
    await second!.setValue(confirmation)
  }

  it.each([
    ['no token', '/reset-password?email=an%40example.com'],
    ['no e-mail', '/reset-password?token=abc123'],
    ['nothing', '/reset-password'],
  ])('says the link is no good when it has %s, and offers a new one', async (_name, path) => {
    const { wrapper } = await open(ResetPasswordPage, path)
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.get('[role="alert"]').text()).toContain('không hợp lệ hoặc đã hết hạn')
    expect(wrapper.get('a').attributes('href')).toBe('/forgot-password')
  })

  it('names the account in the form', async () => {
    const { wrapper } = await open(ResetPasswordPage, link)
    expect(wrapper.text()).toContain('an@example.com')
  })

  it('checks length and confirmation before it calls the server', async () => {
    const { wrapper } = await open(ResetPasswordPage, link)
    await submit(wrapper)
    expect(wrapper.text()).toContain('Vui lòng nhập mật khẩu mới')
    await fill(wrapper, 'ngan', 'khac')
    await submit(wrapper)
    expect(wrapper.text()).toContain('tối thiểu 12 ký tự')
    expect(wrapper.text()).toContain('chưa khớp')
    await fill(wrapper, LONG, 'khong-giong-nhau-dau')
    await submit(wrapper)
    expect(wrapper.text()).toContain('chưa khớp')
    expect(api.resetPassword).not.toHaveBeenCalled()
  })

  it('sends what the API asks for, then goes to sign-in with a message', async () => {
    api.resetPassword.mockResolvedValue(undefined)
    const { wrapper, router } = await open(ResetPasswordPage, link)
    await fill(wrapper, LONG, LONG)
    await submit(wrapper)
    expect(api.resetPassword).toHaveBeenCalledWith({ email: 'an@example.com', token: 'abc123', password: LONG, passwordConfirmation: LONG })
    expect(router.currentRoute.value.name).toBe('login')
    expect(useToast().toasts.value.map((toast) => toast.message)).toEqual(['Đã đặt lại mật khẩu. Hãy đăng nhập bằng mật khẩu mới.'])
  })

  it('turns to the "new link" screen when the server refuses the token', async () => {
    api.resetPassword.mockRejectedValue(new ApiError({ status: 422, code: 'invalid_reset_token', message: 'x' }))
    const { wrapper, router } = await open(ResetPasswordPage, link)
    await fill(wrapper, LONG, LONG)
    await submit(wrapper)
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.get('[role="alert"]').text()).toContain('không hợp lệ hoặc đã hết hạn')
    expect(router.currentRoute.value.name).toBe('reset-password')
  })

  it('shows the field messages of a validation answer', async () => {
    api.resetPassword.mockRejectedValue(
      new ApiError({ status: 422, code: 'validation_failed', message: 'x', fields: { password: ['Mật khẩu quá phổ biến'], password_confirmation: ['Không khớp'] } }),
    )
    const { wrapper } = await open(ResetPasswordPage, link)
    await fill(wrapper, LONG, LONG)
    await submit(wrapper)
    expect(wrapper.text()).toContain('Mật khẩu quá phổ biến')
    expect(wrapper.text()).toContain('Không khớp')
  })

  it('shuts the form for the time a 429 asked', async () => {
    api.resetPassword.mockRejectedValue(new ApiError({ status: 429, code: 'too_many_requests', message: 'x', retryAfter: 4 }))
    const { wrapper } = await open(ResetPasswordPage, link)
    await fill(wrapper, LONG, LONG)
    await submit(wrapper)
    expect(wrapper.get('[role="status"]').text()).toContain('4 giây')
    await submit(wrapper)
    expect(api.resetPassword).toHaveBeenCalledTimes(1)
    vi.advanceTimersByTime(4000)
    await flushPromises()
    expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined()
  })

  it('does not send the form twice while it is being sent', async () => {
    api.resetPassword.mockReturnValue(new Promise(() => {}))
    const { wrapper } = await open(ResetPasswordPage, link)
    await fill(wrapper, LONG, LONG)
    await submit(wrapper)
    await submit(wrapper)
    expect(api.resetPassword).toHaveBeenCalledTimes(1)
  })

  it('shows both password fields in plain text together', async () => {
    const { wrapper } = await open(ResetPasswordPage, link)
    await wrapper.get('button[aria-label="Hiện mật khẩu"]').trigger('click')
    const fields = wrapper.findAll('input[autocomplete="new-password"]')
    expect(fields.map((field) => field.attributes('type'))).toEqual(['text', 'text'])
    expect(wrapper.get('button[aria-label="Ẩn mật khẩu"]').attributes('aria-pressed')).toBe('true')
  })
})
