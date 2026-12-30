import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import BaseTextarea from '@/components/ui/BaseTextarea.vue'

const area = (props: Record<string, unknown> = {}, attrs: Record<string, unknown> = {}) => mount(BaseTextarea, { props: { label: 'Note', ...props }, attrs })

describe('BaseTextarea', () => {
  it('ties the label to the box and hands other attributes to it', () => {
    const wrapper = area({ rows: 6 }, { maxlength: 50 })
    const box = wrapper.get('textarea')
    expect(wrapper.get('label').attributes('for')).toBe(box.attributes('id'))
    expect(box.attributes('rows')).toBe('6')
    expect(box.attributes('maxlength')).toBe('50')
  })

  it('follows v-model both ways, line breaks included', async () => {
    const wrapper = area({ modelValue: 'a\nb' })
    expect(wrapper.get('textarea').element.value).toBe('a\nb')
    await wrapper.get('textarea').setValue('c\nd')
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['c\nd'])
  })

  it('says the error in words and describes the box by the error and the hint', () => {
    const wrapper = area({ error: 'Too long', hint: 'Up to 5000' })
    const box = wrapper.get('textarea')
    expect(wrapper.get('[role="alert"]').text()).toBe('Too long')
    expect(box.attributes('aria-invalid')).toBe('true')
    const ids = box.attributes('aria-describedby')!.split(' ')
    expect(ids.map((id) => wrapper.get(`[id="${id}"]`).text())).toEqual(['Too long', 'Up to 5000'])
    expect(area().get('textarea').attributes('aria-describedby')).toBeUndefined()
  })
})
