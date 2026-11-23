import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuth } from '@/composables/useAuth'
import { useToast } from '@/composables/useToast'
import IntegrationTokensPage from '@/modules/integrations/pages/IntegrationTokensPage.vue'
import { tokensApi } from '@/modules/integrations/services/tokensApi'
import { membersApi } from '@/modules/members/services/membersApi'
import { ApiError } from '@/services/http'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { member } from '../../support/members'
import { page } from '../../support/roles'
import { EXPIRED_TOKEN, ISSUED, SECRET, SOON_TOKEN, token } from '../../support/tokens'

vi.mock('@/modules/integrations/services/tokensApi', () => ({ tokensApi: { list: vi.fn(), create: vi.fn(), revoke: vi.fn() } }))
vi.mock('@/modules/members/services/membersApi', () => ({ membersApi: { list: vi.fn(), replaceRoles: vi.fn() } }))

const api = vi.mocked(tokensApi)
const members = vi.mocked(membersApi)
const routes = [{ path: '/integration-tokens', name: 'integration-tokens', component: IntegrationTokensPage, meta: { titleKey: 'integrationTokens.title' } }]
const MANAGE = ['integration_token.manage', 'member.view']

async function open(permissions: string[] = MANAGE) {
  const mounted = await mountPage(routes, '/integration-tokens', permissions)
  useAuth().user = { id: 'u-me', email: 'toi@acme.test', full_name: 'Nguyễn Văn Tôi', avatar_url: null, status: 'ACTIVE' }
  await settle()
  return mounted
}

const dialog = () => document.body.querySelector('[role="dialog"]') as HTMLElement | null
const toasts = () => useToast().toasts.value.map((item) => `${item.variant}:${item.message}`)

beforeEach(() => {
  vi.resetAllMocks()
  useToast().clear()
  api.list.mockResolvedValue([token(), SOON_TOKEN, EXPIRED_TOKEN])
  members.list.mockResolvedValue(page([member({ id: 'u-hoa', full_name: 'Lê Thị Hoa' })]))
})

afterEach(() => {
  vi.restoreAllMocks()
  unmountAll()
})

describe('IntegrationTokensPage: the list', () => {
  it('lists the tokens with their name, abilities, last use and dates', async () => {
    const { wrapper } = await open()
    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(3)
    expect(rows[0]?.text()).toContain('Đồng bộ ERP')
    expect(rows[0]?.text()).toContain('Đọc nhân viên')
    expect(rows[0]?.text()).toContain('Đọc phòng ban')
    expect(rows[0]?.text()).toMatch(/2026/)
    expect(rows[1]?.text()).toContain('Chưa dùng')
    expect(rows[2]?.text()).toContain('Toàn quyền')
  })

  it('flags a token that is about to expire and one that has expired, and nothing else', async () => {
    const { wrapper } = await open()
    const rows = wrapper.findAll('tbody tr')
    expect(rows[0]?.text()).not.toMatch(/Sắp hết hạn|Đã hết hạn/)
    expect(rows[1]?.text()).toContain('Sắp hết hạn')
    expect(rows[2]?.text()).toContain('Đã hết hạn')
  })

  it('names the creator: "you" for the person themselves, the member by name, "unknown" for someone who left', async () => {
    const { wrapper } = await open()
    const rows = wrapper.findAll('tbody tr')
    expect(rows[0]?.text()).toContain('Nguyễn Văn Tôi (Bạn)')
    expect(rows[1]?.text()).toContain('Lê Thị Hoa')
    expect(rows[2]?.text()).toContain('Không rõ')
  })

  it('does not ask for the members of a person who may not list them, and says "unknown" for others', async () => {
    const { wrapper } = await open(['integration_token.manage'])
    expect(members.list).not.toHaveBeenCalled()
    const rows = wrapper.findAll('tbody tr')
    expect(rows[0]?.text()).toContain('(Bạn)')
    expect(rows[1]?.text()).toContain('Không rõ')
  })

  it('says there are no tokens', async () => {
    api.list.mockResolvedValue([])
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Chưa có token nào')
  })

  it('says it could not load, and tries again on request', async () => {
    api.list.mockRejectedValueOnce(new ApiError({ status: 500, code: 'server_error', message: 'x' }))
    const { wrapper } = await open()
    expect(wrapper.text()).toContain('Không tải được danh sách token')
    api.list.mockResolvedValue([token()])
    await wrapper.findAll('button').find((button) => button.text() === 'Thử lại')!.trigger('click')
    await settle()
    expect(wrapper.findAll('tbody tr')).toHaveLength(1)
  })

  it('never shows a secret: the list has none to show', async () => {
    const { wrapper } = await open()
    expect(wrapper.text()).not.toContain('|')
  })
})

describe('IntegrationTokensPage: revoking', () => {
  const askToRevoke = async (name = 'Đồng bộ ERP') => {
    const mounted = await open()
    await mounted.wrapper.get(`button[aria-label="Thu hồi token ${name}"]`).trigger('click')
    await settle()
    return mounted
  }
  const alert = () => document.body.querySelector('[role="alertdialog"]') as HTMLElement | null

  it('asks first, naming the token and what follows', async () => {
    await askToRevoke()
    expect(alert()?.textContent).toContain('Thu hồi token Đồng bộ ERP?')
    expect(alert()?.textContent).toContain('ngừng hoạt động ngay')
    expect(api.revoke).not.toHaveBeenCalled()
  })

  it('does nothing when the person says no', async () => {
    await askToRevoke()
    bodyButton('Huỷ')!.click()
    await settle()
    expect(api.revoke).not.toHaveBeenCalled()
  })

  it('revokes on yes, reads the list again and says so', async () => {
    api.revoke.mockResolvedValue()
    await askToRevoke()
    api.list.mockClear()
    bodyButton('Thu hồi')!.click()
    await settle()
    expect(api.revoke).toHaveBeenCalledWith('t1')
    expect(api.list).toHaveBeenCalled()
    expect(toasts()).toContain('success:Đã thu hồi token Đồng bộ ERP')
  })

  it('says the token was already revoked when it is gone, and reads the list again', async () => {
    api.revoke.mockRejectedValue(new ApiError({ status: 404, code: 'not_found', message: 'm' }))
    await askToRevoke()
    api.list.mockClear()
    bodyButton('Thu hồi')!.click()
    await settle()
    expect(api.list).toHaveBeenCalled()
    expect(toasts().some((line) => line.startsWith('info:') && line.includes('đã được thu hồi trước đó'))).toBe(true)
  })
})

describe('IntegrationTokensPage: making a token', () => {
  const start = async () => {
    const mounted = await open()
    await mounted.wrapper.findAll('button').find((button) => button.text().includes('Tạo token'))!.trigger('click')
    await settle()
    return mounted
  }
  const field = (label: string) => {
    const text = [...dialog()!.querySelectorAll('label')].find((item) => item.textContent?.includes(label))
    return dialog()!.querySelector(`#${CSS.escape(text!.getAttribute('for')!)}`) as HTMLInputElement
  }
  const type = async (label: string, value: string) => {
    const input = field(label)
    input.value = value
    input.dispatchEvent(new Event('input'))
    await settle()
  }
  const flip = async (label: string) => {
    field(label).click()
    await settle()
  }
  const submit = async () => {
    const button = [...dialog()!.querySelectorAll('button[type="submit"]')][0] as HTMLButtonElement
    button.click()
    await settle()
  }

  it('opens a form with a name, the abilities and the lifetime (a year by default)', async () => {
    await start()
    expect(dialog()?.textContent).toContain('Tạo token tích hợp')
    expect(field('Tên token').value).toBe('')
    expect(field('Hiệu lực').value).toBe('365')
    expect(field('Toàn quyền').checked).toBe(false)
    expect(field('Đọc nhân viên').checked).toBe(false)
  })

  it('asks for a name, an ability and a sensible lifetime before it sends anything', async () => {
    await start()
    await type('Hiệu lực', '0')
    await submit()
    expect(dialog()?.textContent).toContain('Vui lòng nhập tên token')
    expect(dialog()?.textContent).toContain('Chọn ít nhất một quyền')
    expect(dialog()?.textContent).toContain('Nhập số ngày từ 1 đến 730')
    await type('Hiệu lực', '731')
    await submit()
    expect(dialog()?.textContent).toContain('Nhập số ngày từ 1 đến 730')
    expect(api.create).not.toHaveBeenCalled()
  })

  it('sends the name trimmed, the chosen abilities and the days', async () => {
    api.create.mockResolvedValue(ISSUED)
    await start()
    await type('Tên token', '  ERP mới  ')
    await flip('Đọc nhân viên')
    await flip('Đọc phòng ban')
    await type('Hiệu lực', '90')
    await submit()
    expect(api.create).toHaveBeenCalledWith({ name: 'ERP mới', abilities: ['departments:read', 'employees:read'], expires_in_days: 90 })
  })

  it('sends only "*" for everything, and the specific abilities are cleared and locked', async () => {
    api.create.mockResolvedValue(ISSUED)
    await start()
    await flip('Đọc nhân viên')
    await flip('Toàn quyền')
    expect(field('Đọc nhân viên').checked).toBe(false)
    expect(field('Đọc nhân viên').disabled).toBe(true)
    await type('Tên token', 'ERP mới')
    await submit()
    expect(api.create).toHaveBeenCalledWith({ name: 'ERP mới', abilities: ['*'], expires_in_days: 365 })
  })

  it('says the workspace is at its limit, and keeps the form', async () => {
    api.create.mockRejectedValue(new ApiError({ status: 409, code: 'integration_token_limit_reached', message: 'm' }))
    await start()
    await type('Tên token', 'ERP mới')
    await flip('Đọc nhân viên')
    await submit()
    expect(dialog()?.textContent).toContain('đã đạt giới hạn 50 token')
    expect(field('Tên token').value).toBe('ERP mới')
  })

  it('puts the answers of a 422 under the fields they belong to', async () => {
    api.create.mockRejectedValue(new ApiError({ status: 422, code: 'validation_failed', message: 'm', fields: { name: ['Tên sai'], 'abilities.0': ['Quyền sai'], expires_in_days: ['Số ngày sai'] } }))
    await start()
    await type('Tên token', 'ERP mới')
    await flip('Đọc nhân viên')
    await submit()
    expect(dialog()?.textContent).toContain('Tên sai')
    expect(dialog()?.textContent).toContain('Quyền sai')
    expect(dialog()?.textContent).toContain('Số ngày sai')
  })

  describe('once it is made', () => {
    const made = async () => {
      api.create.mockResolvedValue(ISSUED)
      const mounted = await start()
      await type('Tên token', 'ERP mới')
      await flip('Đọc nhân viên')
      await submit()
      return mounted
    }
    const secretOnScreen = () => document.body.textContent?.includes(SECRET) ?? false
    const press = async (key: string) => {
      document.body.querySelector('[data-dismissable-layer]')?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', button: 0 }))
      await settle()
      window.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }))
      await settle()
    }

    it('shows the token once, with a warning, and reads the list again', async () => {
      api.list.mockClear()
      await made()
      expect(dialog()?.textContent).toContain('Token đã tạo')
      expect(dialog()?.textContent).toContain('chỉ hiển thị một lần')
      expect(dialog()?.querySelector('[data-testid="issued-token"]')?.textContent).toBe(SECRET)
      expect(api.list).toHaveBeenCalled()
    })

    it('cannot be left by Escape, a click outside or a close button', async () => {
      await made()
      expect(dialog()?.querySelector('button[aria-label="Đóng"]')).toBeNull()
      document.body.querySelector('.bg-overlay')?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', button: 0 }))
      await settle()
      document.body.querySelector('.bg-overlay')?.dispatchEvent(new MouseEvent('click', { bubbles: true }))
      await settle()
      await press('Escape')
      expect(dialog()).not.toBeNull()
      expect(secretOnScreen()).toBe(true)
    })

    it('copies the token to the clipboard and says so', async () => {
      const writeText = vi.fn().mockResolvedValue(undefined)
      Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
      await made()
      bodyButton('Sao chép token')!.click()
      await settle()
      expect(writeText).toHaveBeenCalledWith(SECRET)
      expect(toasts()).toContain('success:Đã sao chép token vào bộ nhớ tạm')
      expect(bodyButton('Đã sao chép')).toBeDefined()
    })

    it('selects the text for a copy by hand when the clipboard refuses, and says so', async () => {
      Object.defineProperty(navigator, 'clipboard', { value: { writeText: vi.fn().mockRejectedValue(new Error('denied')) }, configurable: true })
      await made()
      bodyButton('Sao chép token')!.click()
      await settle()
      expect(toasts().some((line) => line.startsWith('warning:') && line.includes('Không sao chép tự động được'))).toBe(true)
      expect(window.getSelection()?.toString()).toBe(SECRET)
    })

    it('copes with a page that has no clipboard at all', async () => {
      Object.defineProperty(navigator, 'clipboard', { value: undefined, configurable: true })
      await made()
      bodyButton('Sao chép token')!.click()
      await settle()
      expect(toasts().some((line) => line.startsWith('warning:'))).toBe(true)
      expect(dialog()).not.toBeNull()
    })

    it('closes only by "I have saved the token", and then the secret is nowhere', async () => {
      const { queryClient } = await made()
      expect(queryClient.getMutationCache().getAll().every((mutation) => mutation.state.data === undefined)).toBe(true)
      bodyButton('Tôi đã lưu token')!.click()
      await settle()
      await new Promise((resolve) => setTimeout(resolve, 10))
      expect(dialog()).toBeNull()
      expect(secretOnScreen()).toBe(false)
      expect(JSON.stringify(queryClient.getQueryCache().getAll().map((query) => query.state.data))).not.toContain(SECRET)
      expect(queryClient.getMutationCache().getAll()).toHaveLength(0)
    })

    it('does not show the old token when a new one is made', async () => {
      const { wrapper } = await made()
      bodyButton('Tôi đã lưu token')!.click()
      await settle()
      await wrapper.findAll('button').find((button) => button.text().includes('Tạo token'))!.trigger('click')
      await settle()
      expect(dialog()?.textContent).toContain('Tạo token tích hợp')
      expect(secretOnScreen()).toBe(false)
      expect(field('Tên token').value).toBe('')
    })
  })
})
