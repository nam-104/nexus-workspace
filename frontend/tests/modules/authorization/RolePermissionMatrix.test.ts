import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import { i18n } from '@/i18n'
import RolePermissionMatrix from '@/modules/authorization/components/RolePermissionMatrix.vue'
import type { DataScope } from '@/types/auth'
import { CATALOG } from '../../support/roles'

const make = (props: { modelValue?: Record<string, DataScope>; baseline?: Record<string, DataScope>; editable?: boolean } = {}) =>
  mount(RolePermissionMatrix, { props: { catalog: CATALOG, modelValue: {}, ...props }, global: { plugins: [i18n] } })

const row = (wrapper: ReturnType<typeof make>, code: string) => wrapper.get(`[data-permission="${code}"]`)

describe('RolePermissionMatrix, read only', () => {
  it('groups the permissions by module, each group named', () => {
    const wrapper = make()
    const headings = wrapper.findAll('h3').map((heading) => heading.text())
    expect(headings).toEqual(['Nhân viên', 'Thành viên', 'Vai trò và quyền'])
    expect(wrapper.findAll('section')[0]?.findAll('li')).toHaveLength(2)
  })

  it('names every permission in Vietnamese and keeps its code beside it', () => {
    const wrapper = make()
    expect(row(wrapper, 'employee.salary.view').text()).toContain('Xem lương')
    expect(row(wrapper, 'employee.salary.view').text()).toContain('employee.salary.view')
  })

  it('shows what the role holds and what it does not, as words and not only colour', () => {
    const wrapper = make({ modelValue: { 'employee.view': 'DEPARTMENT', 'member.view': 'TENANT' } })
    expect(row(wrapper, 'employee.view').text()).toContain('Trong phòng ban')
    expect(row(wrapper, 'employee.salary.view').text()).toContain('Không có')
    expect(row(wrapper, 'member.view').text()).toContain('Bật')
    expect(row(wrapper, 'role.view').text()).toContain('Tắt')
  })

  it('has no control to change anything', () => {
    const wrapper = make({ modelValue: { 'member.view': 'TENANT' } })
    expect(wrapper.find('input').exists()).toBe(false)
    expect(wrapper.findComponent(BaseSelect).exists()).toBe(false)
  })

  it('shows a code that has no label as the code itself', () => {
    const wrapper = mount(RolePermissionMatrix, {
      props: { catalog: [{ code: 'novel.thing', module: 'novel', description: 'x', scoped: false, allowed_scopes: ['TENANT'] }], modelValue: {} },
      global: { plugins: [i18n] },
    })
    expect(wrapper.get('h3').text()).toBe('novel')
    expect(wrapper.get('li').text()).toContain('novel.thing')
  })
})

describe('RolePermissionMatrix, editable', () => {
  it('has a switch for an on/off permission and a choice of scope for a scoped one', () => {
    const wrapper = make({ editable: true })
    expect(row(wrapper, 'member.view').find('input[role="switch"]').exists()).toBe(true)
    expect(row(wrapper, 'employee.view').findComponent(BaseSelect).exists()).toBe(true)
    expect(row(wrapper, 'employee.view').find('input[role="switch"]').exists()).toBe(false)
  })

  it('names every control for assistive technology by the permission it changes', () => {
    const wrapper = make({ editable: true })
    expect(row(wrapper, 'member.view').get('label').text()).toBe('Xem danh sách thành viên')
    expect(row(wrapper, 'employee.view').get('label').text()).toBe('Phạm vi của quyền: Xem hồ sơ nhân viên')
  })

  it('turns an on/off permission on and off', async () => {
    const wrapper = make({ editable: true, modelValue: { 'role.view': 'TENANT' } })
    await row(wrapper, 'member.view').get('input').setValue(true)
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([{ 'role.view': 'TENANT', 'member.view': 'TENANT' }])

    await row(wrapper, 'role.view').get('input').setValue(false)
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([{}])
  })

  it('sets the scope of a scoped permission, or takes it away with "none"', () => {
    const wrapper = make({ editable: true, modelValue: { 'employee.view': 'OWN' } })
    const select = row(wrapper, 'employee.view').findComponent(BaseSelect)
    expect(select.props('modelValue')).toBe('OWN')

    select.vm.$emit('update:modelValue', 'TENANT')
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([{ 'employee.view': 'TENANT' }])
    select.vm.$emit('update:modelValue', 'none')
    expect(wrapper.emitted('update:modelValue')?.at(-1)).toEqual([{}])
  })

  it('offers "none" and the scopes the permission allows, no more', () => {
    const wrapper = mount(RolePermissionMatrix, {
      props: { catalog: [{ code: 'employee.view', module: 'employee', description: 'x', scoped: true, allowed_scopes: ['OWN', 'TENANT'] }], modelValue: {}, editable: true },
      global: { plugins: [i18n] },
    })
    const options = wrapper.findComponent(BaseSelect).props('options') as Array<{ value: string }>
    expect(options.map((option) => option.value)).toEqual(['none', 'OWN', 'TENANT'])
  })

  it('does not change what it was given: it asks for the new value', async () => {
    const given = { 'member.view': 'TENANT' as DataScope }
    const wrapper = make({ editable: true, modelValue: given })
    await row(wrapper, 'member.view').get('input').setValue(false)
    expect(given).toEqual({ 'member.view': 'TENANT' })
  })

  it('marks the rows that differ from what is saved, and only those', () => {
    const wrapper = make({ editable: true, baseline: { 'member.view': 'TENANT', 'employee.view': 'OWN' }, modelValue: { 'member.view': 'TENANT', 'employee.view': 'DEPARTMENT', 'role.view': 'TENANT' } })
    expect(row(wrapper, 'member.view').text()).not.toContain('Đã đổi')
    expect(row(wrapper, 'employee.view').text()).toContain('Đã đổi')
    expect(row(wrapper, 'role.view').text()).toContain('Đã đổi')
    expect(row(wrapper, 'employee.salary.view').text()).not.toContain('Đã đổi')
  })

  it('stacks the control under the name on a phone (flex column below the sm breakpoint)', () => {
    const wrapper = make({ editable: true })
    expect(row(wrapper, 'member.view').classes()).toEqual(expect.arrayContaining(['flex-col', 'sm:flex-row']))
  })
})
