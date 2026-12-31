import { mount, type VueWrapper } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import BaseSelect from '@/components/ui/BaseSelect.vue'

const options = [
  { value: 'hr', label: 'Nhân sự' },
  { value: 'eng', label: 'Kỹ thuật' },
  { value: 'closed', label: 'Đã giải thể', disabled: true },
]

const mounted: VueWrapper[] = []
function select(props: Record<string, unknown> = {}) {
  const wrapper = mount(BaseSelect, { props: { label: 'Phòng ban', options, placeholder: 'Chọn', ...props }, attachTo: document.body })
  mounted.push(wrapper)
  return wrapper
}

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))
const listOptions = () => [...document.body.querySelectorAll<HTMLElement>('[role="option"]')]

async function open(wrapper: VueWrapper): Promise<void> {
  await wrapper.get('[role="combobox"]').trigger('keydown', { key: 'Enter' })
  await flush()
}

afterEach(() => {
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
})

describe('BaseSelect', () => {
  it('puts the label above and ties it to the control', () => {
    const wrapper = select()
    const trigger = wrapper.get('[role="combobox"]')
    expect(wrapper.get('label').text()).toBe('Phòng ban')
    expect(wrapper.get('label').attributes('for')).toBe(trigger.attributes('id'))
  })

  it('follows a label that changes for the value it has', async () => {
    const wrapper = select({ modelValue: 'hr' })
    await wrapper.setProps({ options: [{ value: 'hr', label: 'Con người' }] })
    await flush()
    expect(wrapper.get('[role="combobox"]').text()).toBe('Con người')
  })

  it('shows the placeholder until something is chosen', () => {
    expect(select().get('[role="combobox"]').text()).toContain('Chọn')
  })

  it('shows the label of the current value', async () => {
    const wrapper = select({ modelValue: 'eng' })
    await flush()
    expect(wrapper.get('[role="combobox"]').text()).toContain('Kỹ thuật')
  })

  it('is closed at first and opens from the keyboard with every option', async () => {
    const wrapper = select()
    expect(listOptions()).toHaveLength(0)
    expect(wrapper.get('[role="combobox"]').attributes('aria-expanded')).toBe('false')
    await open(wrapper)
    expect(wrapper.get('[role="combobox"]').attributes('aria-expanded')).toBe('true')
    expect(listOptions().map((option) => option.textContent?.trim())).toEqual(['Nhân sự', 'Kỹ thuật', 'Đã giải thể'])
  })

  it('marks an option as disabled', async () => {
    await open(select())
    expect(listOptions()[2]?.getAttribute('aria-disabled')).toBe('true')
  })

  it('emits the value of the option that is picked', async () => {
    const wrapper = select()
    await open(wrapper)
    listOptions()[1]?.dispatchEvent(new PointerEvent('pointerup', { bubbles: true, pointerType: 'mouse', button: 0 }))
    await flush()
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['eng'])
  })

  it('does not emit for a disabled option', async () => {
    const wrapper = select()
    await open(wrapper)
    listOptions()[2]?.dispatchEvent(new PointerEvent('pointerup', { bubbles: true, pointerType: 'mouse', button: 0 }))
    await flush()
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()
  })

  it('marks a required field with a hidden star', () => {
    const wrapper = select({ required: true })
    expect(wrapper.get('label span').text()).toBe('*')
    expect(wrapper.get('label span').attributes('aria-hidden')).toBe('true')
  })

  it('shows an error with an icon and words, linked to the control', () => {
    const wrapper = select({ error: 'Vui lòng chọn' })
    const trigger = wrapper.get('[role="combobox"]')
    const error = wrapper.get('[role="alert"]')
    expect(error.text()).toBe('Vui lòng chọn')
    expect(error.find('svg[aria-hidden="true"]').exists()).toBe(true)
    expect(trigger.attributes('aria-invalid')).toBe('true')
    expect(trigger.attributes('aria-describedby')).toBe(error.attributes('id'))
    expect(trigger.classes()).toContain('border-danger')
  })

  it('describes the control with the hint', () => {
    const wrapper = select({ hint: 'Phòng hiện tại' })
    expect(wrapper.get('[role="combobox"]').attributes('aria-describedby')).toBe(wrapper.get('p').attributes('id'))
  })

  it('does not open when disabled', async () => {
    const wrapper = select({ disabled: true })
    expect(wrapper.get('[role="combobox"]').attributes('disabled')).toBeDefined()
    await open(wrapper)
    expect(listOptions()).toHaveLength(0)
  })
})
