import { mount } from '@vue/test-utils'
import { h } from 'vue'
import { describe, expect, it } from 'vitest'
import BaseInput from '@/components/ui/BaseInput.vue'

const input = (props: Record<string, unknown> = {}, attrs: Record<string, unknown> = {}) => mount(BaseInput, { props: { label: 'Name', ...props }, attrs })

describe('BaseInput', () => {
  it('puts the label above and ties it to the input', () => {
    const wrapper = input()
    const label = wrapper.get('label')
    const field = wrapper.get('input')
    expect(label.text()).toBe('Name')
    expect(field.attributes('id')).toBeTruthy()
    expect(label.attributes('for')).toBe(field.attributes('id'))
  })

  it('gives every input its own id', () => {
    // Two inputs in one app (separate mounts would each start counting from zero).
    const wrapper = mount({ render: () => h('div', [h(BaseInput, { label: 'A' }), h(BaseInput, { label: 'B' })]) })
    const [first, second] = wrapper.findAll('input')
    expect(first?.attributes('id')).toBeTruthy()
    expect(first?.attributes('id')).not.toBe(second?.attributes('id'))
  })

  it('marks a required field with a hidden star and the native required attribute', () => {
    const wrapper = input({ required: true })
    expect(wrapper.get('label span').text()).toBe('*')
    expect(wrapper.get('label span').attributes('aria-hidden')).toBe('true')
    expect(wrapper.get('input').attributes('required')).toBeDefined()
  })

  it('has no star when optional', () => {
    expect(input().find('label span').exists()).toBe(false)
  })

  it('follows v-model both ways', async () => {
    const wrapper = input({ modelValue: 'An' })
    expect((wrapper.get('input').element as HTMLInputElement).value).toBe('An')
    await wrapper.get('input').setValue('Anh')
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['Anh'])
  })

  it('takes the type and placeholder', () => {
    const field = input({ type: 'email', placeholder: 'a@b.vn' }).get('input')
    expect(field.attributes('type')).toBe('email')
    expect(field.attributes('placeholder')).toBe('a@b.vn')
  })

  it('shows an error under the field with an icon and words, not only colour', () => {
    const wrapper = input({ error: 'Invalid email' })
    const field = wrapper.get('input')
    const error = wrapper.get('[role="alert"]')
    expect(error.text()).toBe('Invalid email')
    expect(error.find('svg[aria-hidden="true"]').exists()).toBe(true)
    expect(field.attributes('aria-invalid')).toBe('true')
    expect(field.attributes('aria-describedby')).toBe(error.attributes('id'))
    expect(field.classes()).toContain('border-danger')
  })

  it('is valid and uses the neutral border without an error', () => {
    const field = input().get('input')
    expect(field.attributes('aria-invalid')).toBeUndefined()
    expect(field.attributes('aria-describedby')).toBeUndefined()
    expect(field.classes()).toContain('border-line-strong')
  })

  it('describes the field with the hint, and with both when there is an error as well', () => {
    const hinted = input({ hint: 'Shown everywhere' })
    const hint = hinted.get('p')
    expect(hinted.get('input').attributes('aria-describedby')).toBe(hint.attributes('id'))
    const both = input({ hint: 'Shown everywhere', error: 'Required' })
    const ids = (both.get('input').attributes('aria-describedby') ?? '').split(' ')
    expect(ids).toHaveLength(2)
    expect(ids).toContain(both.get('[role="alert"]').attributes('id'))
  })

  it('can be disabled or read-only', () => {
    expect(input({ disabled: true }).get('input').attributes('disabled')).toBeDefined()
    expect(input({ readonly: true }).get('input').attributes('readonly')).toBeDefined()
  })

  it('passes extra attributes to the input, not the wrapper', () => {
    const wrapper = input({}, { autocomplete: 'email', 'data-test': 'x' })
    expect(wrapper.get('input').attributes('autocomplete')).toBe('email')
    expect(wrapper.attributes('autocomplete')).toBeUndefined()
  })
})

describe('BaseInput suffix slot', () => {
  it('puts the slot inside the field and leaves room for it', () => {
    const wrapper = mount(BaseInput, { props: { label: 'Name' }, slots: { suffix: '<button type="button">x</button>' } })
    expect(wrapper.find('button').exists()).toBe(true)
    expect(wrapper.get('input').classes()).toContain('pr-11')
  })

  it('adds nothing without the slot', () => {
    const wrapper = mount(BaseInput, { props: { label: 'Name' } })
    expect(wrapper.find('button').exists()).toBe(false)
    expect(wrapper.get('input').classes()).not.toContain('pr-11')
  })
})
