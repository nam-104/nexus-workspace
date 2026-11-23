import { afterEach, describe, expect, it } from 'vitest'
import WorkspaceSettingsPage from '@/modules/workspace/pages/WorkspaceSettingsPage.vue'
import { useTenant } from '@/composables/useTenant'
import type { Workspace } from '@/types/auth'
import { workspace } from '../../support/auth'
import { mountPage, unmountAll } from '../../support/mountPage'

const routes = [{ path: '/settings', name: 'settings', component: WorkspaceSettingsPage, meta: { titleKey: 'workspaceSettings.title' } }]

async function open(current: Workspace | null) {
  const mounted = await mountPage(routes, '/settings', ['workspace.view'])
  const tenant = useTenant()
  if (current !== null) {
    tenant.workspaces = [current]
    tenant.currentId = current.id
  }
  await mounted.wrapper.vm.$nextTick()
  return mounted
}

afterEach(unmountAll)

describe('WorkspaceSettingsPage', () => {
  it('shows the profile of the current workspace, read only', async () => {
    const { wrapper } = await open(workspace('w1', { name: 'Công ty An Phát', slug: 'an-phat', is_owner: true }))
    expect(wrapper.get('h1').text()).toBe('Cài đặt không gian làm việc')
    const text = wrapper.get('dl').text()
    expect(text).toContain('Công ty An Phát')
    expect(text).toContain('an-phat')
    expect(text).toContain('w1')
    expect(text).toContain('Đang hoạt động')
    expect(text).toContain('Chủ sở hữu')
    expect(wrapper.find('input, textarea, select').exists()).toBe(false)
    expect(wrapper.text()).toContain('chỉ xem được')
  })

  it('says member for a person who is not the owner', async () => {
    const { wrapper } = await open(workspace('w1', { is_owner: false }))
    expect(wrapper.get('dl').text()).toContain('Thành viên')
  })

  it('draws no profile for a workspace that cannot be entered (it is never the current one)', async () => {
    const { wrapper } = await open(workspace('w1', { status: 'SUSPENDED' }))
    expect(wrapper.find('dl').exists()).toBe(false)
  })

  it('draws no profile while no workspace is chosen', async () => {
    const { wrapper } = await open(null)
    expect(wrapper.find('dl').exists()).toBe(false)
  })
})
