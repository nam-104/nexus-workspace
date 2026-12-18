import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuth } from '@/composables/useAuth'
import { useToast } from '@/composables/useToast'
import AcceptInvitationPage from '@/modules/members/pages/AcceptInvitationPage.vue'
import { invitationsApi } from '@/modules/members/services/invitationsApi'
import { authApi } from '@/services/api/auth'
import { ApiError } from '@/services/http'
import { mountPage, settle, unmountAll } from '../../support/mountPage'

vi.mock('@/modules/members/services/invitationsApi', () => ({ invitationsApi: { list: vi.fn(), invite: vi.fn(), resend: vi.fn(), revoke: vi.fn(), inspect: vi.fn(), accept: vi.fn() } }))
vi.mock('@/services/api/auth', () => ({ authApi: { logout: vi.fn() } }))

const api = vi.mocked(invitationsApi)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const routes = [
  { path: '/accept-invitation', name: 'accept-invitation', component: AcceptInvitationPage, meta: { titleKey: 'accept.title' } },
  { path: '/login', name: 'login', component: { template: '<p>login</p>' } },
]

const refuse = (status: number, code: string, fields: Record<string, string[]> = {}) => new ApiError({ status, code, message: 'm', fields })

async function open(path = '/accept-invitation?token=tok123') {
  const mounted = await mountPage(routes, path)
  await settle()
  return mounted
}
const press = async (wrapper: Awaited<ReturnType<typeof open>>['wrapper'], text: string) => {
  await wrapper.findAll('button').find((button) => button.text() === text)!.trigger('click')
  await settle()
}
const typeInto = async (wrapper: Awaited<ReturnType<typeof open>>['wrapper'], label: string, value: string) => {
  const input = wrapper.findAll('input').find((candidate) => wrapper.find(`label[for="${candidate.element.id}"]`).text().startsWith(label))!
  await input.setValue(value)
}

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.inspect.mockResolvedValue({ needs_password: false, expires_at: '2026-12-31T01:00:00+00:00' })
  api.accept.mockResolvedValue({ tenant_id: 't1', name: 'Acme', slug: 'acme' })
})

afterEach(() => unmountAll())

describe('AcceptInvitationPage', () => {
  it('looks at the invitation with the token of the address', async () => {
    await open()
    expect(api.inspect).toHaveBeenCalledWith('tok123')
  })

  it('says the link is no good, and asks nothing, when there is no token', async () => {
    const { wrapper } = await open('/accept-invitation')
    expect(api.inspect).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Lời mời không dùng được')
  })

  it('says the link is no good when the server does not know the token', async () => {
    api.inspect.mockRejectedValue(refuse(404, 'not_found'))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Lời mời không dùng được')
    expect(wrapper.text()).toContain('hết hạn, đã được dùng hoặc đã bị thu hồi')
  })

  it('asks for no password for an account that has one, accepts with the token alone, and goes to sign in', async () => {
    const { wrapper, router } = await open()
    expect(wrapper.find('input[type="password"]').exists()).toBe(false)
    await press(wrapper, 'Tham gia')
    expect(api.accept).toHaveBeenCalledWith({ token: 'tok123' })
    expect(toasts()).toContain('Bạn đã tham gia Acme. Hãy đăng nhập để bắt đầu.')
    expect(router.currentRoute.value.name).toBe('login')
  })

  it('asks for a password twice when the account was made for the invitation, and checks it before sending', async () => {
    api.inspect.mockResolvedValue({ needs_password: true, expires_at: '2026-12-31T01:00:00+00:00' })
    const { wrapper } = await open()
    await press(wrapper, 'Tham gia')
    expect(api.accept).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Vui lòng nhập mật khẩu mới')
    await typeInto(wrapper, 'Mật khẩu mới', 'ngan')
    await typeInto(wrapper, 'Nhập lại', 'ngan')
    await press(wrapper, 'Tham gia')
    expect(api.accept).not.toHaveBeenCalled()
    await typeInto(wrapper, 'Mật khẩu mới', 'mat-khau-du-dai-1')
    await typeInto(wrapper, 'Nhập lại', 'mat-khau-khac-nhau')
    await press(wrapper, 'Tham gia')
    expect(api.accept).not.toHaveBeenCalled()
  })

  it('sends the password with its confirmation', async () => {
    api.inspect.mockResolvedValue({ needs_password: true, expires_at: '2026-12-31T01:00:00+00:00' })
    const { wrapper } = await open()
    await typeInto(wrapper, 'Mật khẩu mới', 'mat-khau-du-dai-1')
    await typeInto(wrapper, 'Nhập lại', 'mat-khau-du-dai-1')
    await press(wrapper, 'Tham gia')
    expect(api.accept).toHaveBeenCalledWith({ token: 'tok123', password: 'mat-khau-du-dai-1', passwordConfirmation: 'mat-khau-du-dai-1' })
  })

  it('does not sign the person in: it only goes to the sign-in page', async () => {
    const before = useAuth().status
    const { wrapper } = await open()
    await press(wrapper, 'Tham gia')
    expect(useAuth().status).toBe(before)
  })

  it('says the invitation is for somebody else when the person is signed in as another, and offers to sign out', async () => {
    api.accept.mockRejectedValue(refuse(422, 'invitation_wrong_account'))
    vi.mocked(authApi.logout).mockResolvedValue()
    const { wrapper } = await open()
    await press(wrapper, 'Tham gia')
    expect(wrapper.get('[role="alert"]').text()).toContain('đăng nhập bằng tài khoản khác')
    await press(wrapper, 'Đăng xuất')
    expect(authApi.logout).toHaveBeenCalled()
    expect(wrapper.text()).not.toContain('đăng nhập bằng tài khoản khác')
  })

  it('stops asking for a password when the account turns out to have one', async () => {
    api.inspect.mockResolvedValue({ needs_password: true, expires_at: '2026-12-31T01:00:00+00:00' })
    api.accept.mockRejectedValue(refuse(422, 'invitation_password_not_needed'))
    const { wrapper } = await open()
    await typeInto(wrapper, 'Mật khẩu mới', 'mat-khau-du-dai-1')
    await typeInto(wrapper, 'Nhập lại', 'mat-khau-du-dai-1')
    await press(wrapper, 'Tham gia')
    expect(wrapper.text()).toContain('đã có mật khẩu')
    expect(wrapper.find('input[type="password"]').exists()).toBe(false)
  })

  it('puts the field errors of the server on the password boxes', async () => {
    api.inspect.mockResolvedValue({ needs_password: true, expires_at: '2026-12-31T01:00:00+00:00' })
    api.accept.mockRejectedValue(refuse(422, 'validation_failed', { password: ['Mật khẩu này quá phổ biến.'] }))
    const { wrapper } = await open()
    await typeInto(wrapper, 'Mật khẩu mới', 'mat-khau-du-dai-1')
    await typeInto(wrapper, 'Nhập lại', 'mat-khau-du-dai-1')
    await press(wrapper, 'Tham gia')
    expect(wrapper.text()).toContain('Mật khẩu này quá phổ biến.')
  })

  it('turns into "no longer valid" when the token is refused at the end (used or withdrawn meanwhile)', async () => {
    api.accept.mockRejectedValue(refuse(404, 'not_found'))
    const { wrapper } = await open()
    await press(wrapper, 'Tham gia')
    expect(wrapper.text()).toContain('Lời mời không dùng được')
  })
})
