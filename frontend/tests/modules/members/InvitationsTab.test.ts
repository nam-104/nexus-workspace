import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuth } from '@/composables/useAuth'
import { useToast } from '@/composables/useToast'
import { rolesApi } from '@/modules/authorization/services/rolesApi'
import { employeesApi } from '@/modules/employees/services/employeesApi'
import MembersPage from '@/modules/members/pages/MembersPage.vue'
import { invitationsApi } from '@/modules/members/services/invitationsApi'
import { membersApi } from '@/modules/members/services/membersApi'
import { ApiError } from '@/services/http'
import { bodyButton, mountPage, settle, unmountAll } from '../../support/mountPage'
import { invitation, member } from '../../support/members'
import { ADMIN_ROLE, OWNER_ROLE, page, role } from '../../support/roles'

vi.mock('@/modules/members/services/membersApi', () => ({ membersApi: { list: vi.fn(), replaceRoles: vi.fn(), suspend: vi.fn(), reactivate: vi.fn(), linkEmployee: vi.fn(), unlinkEmployee: vi.fn() } }))
vi.mock('@/modules/members/services/invitationsApi', () => ({ invitationsApi: { list: vi.fn(), invite: vi.fn(), resend: vi.fn(), revoke: vi.fn(), inspect: vi.fn(), accept: vi.fn() } }))
vi.mock('@/modules/authorization/services/rolesApi', () => ({
  rolesApi: { list: vi.fn(), get: vi.fn(), create: vi.fn(), rename: vi.fn(), replacePermissions: vi.fn(), remove: vi.fn(), catalog: vi.fn() },
}))
vi.mock('@/modules/employees/services/employeesApi', () => ({ employeesApi: { list: vi.fn() } }))

const api = vi.mocked(invitationsApi)
const members = vi.mocked(membersApi)
const roles = vi.mocked(rolesApi)
const toast = useToast()
const toasts = () => toast.toasts.value.map((item) => item.message)
const routes = [{ path: '/members', name: 'members', component: MembersPage, meta: { titleKey: 'members.title' } }]

const INVITE = ['member.invite']
const BOTH = ['member.view', 'member.invite']

async function open(permissions: string[] = INVITE, path = '/members?tab=invitations') {
  const mounted = await mountPage(routes, path, permissions)
  useAuth().user = { id: 'u-me', email: 'toi@acme.test', full_name: 'Nguyễn Văn Tôi', avatar_url: null, status: 'ACTIVE' }
  await settle()
  return mounted
}

beforeEach(() => {
  vi.resetAllMocks()
  toast.clear()
  api.list.mockResolvedValue(page([invitation(), invitation({ id: 'inv-2', email: 'cu@acme.test', status: 'expired', role_ids: ['r1'] }), invitation({ id: 'inv-3', email: 'xong@acme.test', status: 'accepted' })]))
  members.list.mockResolvedValue(page([member()]))
  roles.list.mockResolvedValue(page([OWNER_ROLE, ADMIN_ROLE, role()]))
  vi.mocked(employeesApi.list).mockResolvedValue({ data: [], meta: { current_page: 1, per_page: 20, total: 0 } })
})

afterEach(() => unmountAll())

describe('the tabs of the members screen', () => {
  it('shows both tabs to a person who may view members and invite, on the members tab by default', async () => {
    const { wrapper } = await open(BOTH, '/members')
    const triggers = wrapper.findAll('[role="tab"]').map((tab) => tab.text())
    expect(triggers).toEqual(['Thành viên', 'Lời mời'])
    expect(members.list).toHaveBeenCalled()
    expect(api.list).not.toHaveBeenCalled()
  })

  it('opens the invitations tab from the address and asks only for invitations', async () => {
    await open(BOTH)
    expect(api.list).toHaveBeenCalled()
    expect(members.list).not.toHaveBeenCalled()
  })

  it('has no tab bar for a person who may only invite, and never asks for members', async () => {
    const { wrapper } = await open(INVITE, '/members')
    expect(wrapper.find('[role="tab"]').exists()).toBe(false)
    expect(api.list).toHaveBeenCalled()
    expect(members.list).not.toHaveBeenCalled()
  })

  it('has no tab bar for a person who may only view, and never asks for invitations', async () => {
    const { wrapper } = await open(['member.view'], '/members?tab=invitations')
    expect(wrapper.find('[role="tab"]').exists()).toBe(false)
    expect(members.list).toHaveBeenCalled()
    expect(api.list).not.toHaveBeenCalled()
  })

  it('changing the tab keeps only the tab in the address', async () => {
    const { wrapper, router } = await open(BOTH, '/members?page=2&search=hoa')
    await wrapper.findAll('[role="tab"]')[1]!.trigger('mousedown')
    await settle()
    expect(router.currentRoute.value.query).toEqual({ tab: 'invitations' })
  })
})

describe('the invitations tab', () => {
  it('lists the invitations with address, status, roles by name and dates', async () => {
    const { wrapper } = await open([...INVITE, 'role.view'])
    const rows = wrapper.findAll('tbody tr')
    expect(rows).toHaveLength(3)
    expect(rows[0]?.text()).toContain('binh@acme.test')
    expect(rows[0]?.text()).toContain('Đang chờ')
    expect(rows[1]?.text()).toContain('Hết hạn')
    expect(rows[1]?.text()).toContain('Quản lý nhân sự')
    expect(rows[2]?.text()).toContain('Đã chấp nhận')
  })

  it('only counts the roles for a person who may not read them, and does not ask for them', async () => {
    const { wrapper } = await open()
    expect(wrapper.findAll('tbody tr')[1]?.text()).toContain('1 vai trò')
    expect(roles.list).not.toHaveBeenCalled()
  })

  it('asks the API for the page, sort and status of the address', async () => {
    await open(INVITE, '/members?tab=invitations&page=2&filter[status]=open&sort=email')
    expect(api.list).toHaveBeenCalledWith({ page: 2, per_page: 20, sort: 'email', 'filter[status]': 'open' })
  })

  it('offers resend and withdraw only on an invitation that has not ended', async () => {
    const { wrapper } = await open()
    expect(wrapper.find('button[aria-label="Gửi lại lời mời cho binh@acme.test"]').exists()).toBe(true)
    expect(wrapper.find('button[aria-label="Gửi lại lời mời cho cu@acme.test"]').exists()).toBe(true)
    expect(wrapper.find('button[aria-label="Gửi lại lời mời cho xong@acme.test"]').exists()).toBe(false)
    expect(wrapper.find('button[aria-label="Thu hồi lời mời của xong@acme.test"]').exists()).toBe(false)
  })

  it('sends an invitation again and says so', async () => {
    api.resend.mockResolvedValue(invitation())
    const { wrapper } = await open()
    await wrapper.get('button[aria-label="Gửi lại lời mời cho binh@acme.test"]').trigger('click')
    await settle()
    expect(api.resend).toHaveBeenCalledWith('inv-1')
    expect(toasts()).toContain('Đã gửi lại lời mời cho binh@acme.test')
  })

  it('asks before withdrawing, naming the address, and sends nothing on no', async () => {
    const { wrapper } = await open()
    await wrapper.get('button[aria-label="Thu hồi lời mời của binh@acme.test"]').trigger('click')
    await settle()
    expect(document.body.textContent).toContain('Thu hồi lời mời của binh@acme.test?')
    bodyButton('Huỷ')!.click()
    await settle()
    expect(api.revoke).not.toHaveBeenCalled()
  })

  it('withdraws once confirmed and reads the list again', async () => {
    api.revoke.mockResolvedValue()
    const { wrapper } = await open()
    await wrapper.get('button[aria-label="Thu hồi lời mời của binh@acme.test"]').trigger('click')
    await settle()
    api.list.mockClear()
    bodyButton('Thu hồi')!.click()
    await settle()
    expect(api.revoke).toHaveBeenCalledWith('inv-1')
    expect(api.list).toHaveBeenCalled()
    expect(toasts()).toContain('Đã thu hồi lời mời của binh@acme.test')
  })

  it.each([
    ['invitation_not_open', 409, 'đã được chấp nhận hoặc thu hồi'],
    ['not_found', 404, 'không còn nữa'],
  ])('puts %s into words and still reads the list again', async (code, status, text) => {
    api.resend.mockRejectedValue(new ApiError({ status, code, message: 'm' }))
    const { wrapper } = await open()
    api.list.mockClear()
    await wrapper.get('button[aria-label="Gửi lại lời mời cho binh@acme.test"]').trigger('click')
    await settle()
    expect(toasts().some((message) => message.includes(text))).toBe(true)
    // Somebody else got there first: news, not an error.
    if (status === 404) expect(toast.toasts.value.at(-1)?.variant).toBe('info')
    expect(api.list).toHaveBeenCalled()
  })

  it('says nobody matched when a filter finds nothing, and that there are none otherwise', async () => {
    api.list.mockResolvedValue(page([]))
    const filtered = await open(INVITE, '/members?tab=invitations&filter[status]=revoked')
    expect(filtered.wrapper.text()).toContain('Không có lời mời phù hợp')
    unmountAll()
    const plain = await open()
    expect(plain.wrapper.text()).toContain('Chưa có lời mời nào')
  })
})

describe('inviting people', () => {
  const dialog = () => document.body.querySelector('[role="dialog"]') as HTMLElement
  const inputs = (label: string) => [...dialog().querySelectorAll('input')].filter((input) => dialog().querySelector(`label[for="${input.id}"]`)?.textContent?.includes(label)) as HTMLInputElement[]
  const type = async (input: HTMLInputElement, value: string) => {
    input.value = value
    input.dispatchEvent(new Event('input', { bubbles: true }))
    await settle()
  }
  const fill = async (n: number, email: string, name: string) => {
    await type(inputs(`Email của người ${n}`)[0]!, email)
    await type(inputs(`Họ và tên của người ${n}`)[0]!, name)
  }
  const submit = async () => {
    ;(dialog().querySelector('button[type="submit"]') as HTMLButtonElement).click()
    await settle()
  }
  const start = async (permissions = INVITE) => {
    const mounted = await open(permissions)
    bodyButton('Mời thành viên')!.click()
    await settle()
    return mounted
  }

  it('checks every row before it sends anything', async () => {
    await start()
    await fill(1, 'khong-phai-email', 'Bình')
    await submit()
    expect(dialog().textContent).toContain('Email không hợp lệ')
    expect(api.invite).not.toHaveBeenCalled()
  })

  it('asks for the name, and refuses the same address twice', async () => {
    await start()
    await fill(1, 'a@acme.test', '')
    await submit()
    expect(dialog().textContent).toContain('Nhập họ và tên')
    bodyButton('Thêm người')!.click()
    await settle()
    await fill(1, 'a@acme.test', 'An')
    await fill(2, 'A@acme.test', 'An Hai')
    await submit()
    expect(dialog().textContent).toContain('Email này đã có ở dòng trên')
    expect(api.invite).not.toHaveBeenCalled()
  })

  it('allows at most 20 rows', async () => {
    await start()
    for (let n = 1; n < 20; n++) {
      bodyButton('Thêm người')!.click()
      await settle(1)
    }
    expect(dialog().querySelectorAll('li')).toHaveLength(20)
    expect(bodyButton('Thêm người')!.disabled).toBe(true)
    expect(dialog().textContent).toContain('Đã đủ 20 người')
  })

  it('sends one call per row with the address in lower case, then closes and reads the list again', async () => {
    api.invite.mockResolvedValue(invitation())
    await start()
    bodyButton('Thêm người')!.click()
    await settle()
    await fill(1, 'An@Acme.test', ' An ')
    await fill(2, 'binh@acme.test', 'Bình')
    api.list.mockClear()
    await submit()
    expect(api.invite).toHaveBeenCalledTimes(2)
    expect(api.invite).toHaveBeenNthCalledWith(1, { email: 'an@acme.test', full_name: 'An' })
    expect(api.invite).toHaveBeenNthCalledWith(2, { email: 'binh@acme.test', full_name: 'Bình' })
    expect(document.body.querySelector('[role="dialog"]')).toBeNull()
    expect(toasts()).toContain('Đã gửi 2 lời mời')
    expect(api.list).toHaveBeenCalled()
  })

  it('says how each address went, keeps the failed one open and does not send the sent one again', async () => {
    api.invite.mockResolvedValueOnce(invitation()).mockRejectedValueOnce(new ApiError({ status: 409, code: 'already_member', message: 'm' }))
    await start()
    bodyButton('Thêm người')!.click()
    await settle()
    await fill(1, 'an@acme.test', 'An')
    await fill(2, 'binh@acme.test', 'Bình')
    await submit()
    expect(dialog().textContent).toContain('Đã gửi lời mời cho an@acme.test')
    expect(dialog().textContent).toContain('đã là thành viên')
    expect(dialog().textContent).toContain('Đã gửi 1 lời mời, còn 1 dòng chưa gửi được')
    api.invite.mockResolvedValue(invitation())
    await type(inputs('Email của người 2')[0]!, 'cuong@acme.test')
    await submit()
    expect(api.invite).toHaveBeenCalledTimes(3)
    expect(api.invite).toHaveBeenLastCalledWith({ email: 'cuong@acme.test', full_name: 'Bình' })
  })

  it('puts a field error of the server on its row', async () => {
    api.invite.mockRejectedValue(new ApiError({ status: 422, code: 'validation_failed', message: 'm', fields: { email: ['Email này không hợp lệ theo máy chủ.'] } }))
    await start()
    await fill(1, 'an@acme.test', 'An')
    await submit()
    expect(dialog().textContent).toContain('Email này không hợp lệ theo máy chủ.')
  })

  it('stops at the first row and leaves the rest for later when the sending is limited', async () => {
    api.invite.mockResolvedValueOnce(invitation()).mockRejectedValueOnce(new ApiError({ status: 429, code: 'too_many_requests', message: 'm' }))
    await start()
    bodyButton('Thêm người')!.click()
    bodyButton('Thêm người')!.click()
    await settle()
    await fill(1, 'an@acme.test', 'An')
    await fill(2, 'binh@acme.test', 'Bình')
    await fill(3, 'cuong@acme.test', 'Cường')
    await submit()
    expect(api.invite).toHaveBeenCalledTimes(2)
    expect(dialog().textContent).toContain('Gửi quá nhanh')
    expect(dialog().textContent).toContain('Chưa gửi')
  })

  it('says a refused role once and does not try the next rows', async () => {
    api.invite.mockRejectedValue(new ApiError({ status: 403, code: 'role_owner_only', message: 'm' }))
    await start()
    bodyButton('Thêm người')!.click()
    await settle()
    await fill(1, 'an@acme.test', 'An')
    await fill(2, 'binh@acme.test', 'Bình')
    await submit()
    expect(api.invite).toHaveBeenCalledTimes(1)
    expect(dialog().querySelector('[role="alert"]')?.textContent).toContain('Chỉ chủ sở hữu')
  })

  it('offers no roles and no employee link to a person who may only invite', async () => {
    await start()
    expect(dialog().textContent).not.toContain('Vai trò họ nhận')
    expect(dialog().textContent).not.toContain('nhân viên có cùng email')
    expect(roles.list).not.toHaveBeenCalled()
  })

  it('offers the roles, but not the owner role, to a person who may assign them, and sends the ones chosen', async () => {
    api.invite.mockResolvedValue(invitation())
    await start([...INVITE, 'role.view', 'role.assign'])
    expect(dialog().textContent).toContain('Quản lý nhân sự')
    expect(dialog().textContent).not.toContain('Chủ sở hữu')
    const hr = [...dialog().querySelectorAll('input[role="switch"]')].find((input) => dialog().querySelector(`label[for="${input.id}"]`)?.textContent === 'Quản lý nhân sự') as HTMLInputElement
    hr.click()
    await settle()
    await fill(1, 'an@acme.test', 'An')
    await submit()
    expect(api.invite).toHaveBeenCalledWith({ email: 'an@acme.test', full_name: 'An', role_ids: ['r1'] })
  })

  it('does not offer the roles to someone who may assign them but not read them', async () => {
    await start([...INVITE, 'role.assign'])
    expect(dialog().textContent).not.toContain('Vai trò họ nhận')
  })

  it('offers the link by e-mail only with member.update and employee.view, and sends it when chosen', async () => {
    api.invite.mockResolvedValue(invitation())
    await start([...INVITE, 'member.update'])
    expect(dialog().textContent).not.toContain('nhân viên có cùng email')
    unmountAll()
    await start([...INVITE, 'member.update', 'employee.view'])
    const link = [...dialog().querySelectorAll('input[role="switch"]')][0] as HTMLInputElement
    link.click()
    await settle()
    await fill(1, 'an@acme.test', 'An')
    await submit()
    expect(api.invite).toHaveBeenCalledWith({ email: 'an@acme.test', full_name: 'An', link_employee_by_email: true })
  })
})
