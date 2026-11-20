import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseSwitch from '@/components/ui/BaseSwitch.vue'

const make = (props: Record<string, unknown> = {}) => mount(BaseSwitch, { props: { label: 'Gửi thông báo', ...props } })

describe('BaseSwitch', () => {
  it('is a checkbox with the switch role, named by its label', () => {
    const wrapper = make()
    const input = wrapper.get('input')
    expect(input.attributes('type')).toBe('checkbox')
    expect(input.attributes('role')).toBe('switch')
    expect(wrapper.get('label').attributes('for')).toBe(input.attributes('id'))
    expect(wrapper.get('label').text()).toBe('Gửi thông báo')
  })

  it('shows its value and reports a change', async () => {
    const wrapper = make({ modelValue: true })
    expect((wrapper.get('input').element as HTMLInputElement).checked).toBe(true)
    await wrapper.get('input').setValue(false)
    expect(wrapper.emitted('update:modelValue')).toEqual([[false]])
  })

  it('keeps the label for assistive technology when it is hidden from the screen', () => {
    const wrapper = make({ hideLabel: true })
    expect(wrapper.get('label').classes()).toContain('sr-only')
    expect(wrapper.get('label').text()).toBe('Gửi thông báo')
  })

  it('ties a hint to the switch', () => {
    const wrapper = make({ hint: 'Áp dụng cho mọi người' })
    expect(wrapper.get('input').attributes('aria-describedby')).toBe(wrapper.get('span[id$="-hint"]').attributes('id'))
  })

  it('cannot be changed while disabled', () => {
    expect(make({ disabled: true }).get('input').attributes('disabled')).toBeDefined()
  })
})

describe('BaseSelect with a hidden label', () => {
  const options = [{ value: 'a', label: 'A' }]

  it('takes the label off the screen and keeps it for assistive technology', () => {
    const wrapper = mount(BaseSelect, { props: { label: 'Phạm vi', options, hideLabel: true } })
    expect(wrapper.get('label').classes()).toContain('sr-only')
    expect(wrapper.get('label').text()).toBe('Phạm vi')
  })

  it('shows the label as before by default', () => {
    const wrapper = mount(BaseSelect, { props: { label: 'Phạm vi', options } })
    expect(wrapper.get('label').classes()).not.toContain('sr-only')
  })
})
