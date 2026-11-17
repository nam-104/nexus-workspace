import { mount } from '@vue/test-utils'
import { Pencil } from 'lucide-vue-next'
import { afterEach, describe, expect, it } from 'vitest'
import BaseIconButton from '@/components/ui/BaseIconButton.vue'

const mounted: Array<{ unmount: () => void }> = []
function iconButton(props: Record<string, unknown> = {}, attrs: Record<string, unknown> = { 'aria-label': 'Edit' }) {
  const wrapper = mount(BaseIconButton, { props: { icon: Pencil, ...props }, attrs, attachTo: document.body })
  mounted.push(wrapper)
  return wrapper
}

afterEach(() => {
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
})

describe('BaseIconButton', () => {
  it('is a button named by its aria-label, with a hidden icon', () => {
    const wrapper = iconButton()
    const button = wrapper.get('button')
    expect(button.attributes('aria-label')).toBe('Edit')
    expect(button.text()).toBe('')
    expect(button.get('svg').attributes('aria-hidden')).toBe('true')
  })

  it('is square', () => {
    expect(iconButton().get('button').classes()).toContain('size-9')
  })

  it('is a ghost button by default and takes a variant', () => {
    expect(iconButton().get('button').classes()).toContain('bg-transparent')
    expect(iconButton({ variant: 'danger' }).get('button').classes()).toContain('bg-danger')
  })

  it('passes clicks through', async () => {
    let clicks = 0
    const wrapper = iconButton({}, { 'aria-label': 'Edit', onClick: () => clicks++ })
    await wrapper.get('button').trigger('click')
    expect(clicks).toBe(1)
  })

  it('does not click when disabled', async () => {
    let clicks = 0
    const wrapper = iconButton({ disabled: true }, { 'aria-label': 'Edit', onClick: () => clicks++ })
    expect(wrapper.get('button').attributes('disabled')).toBeDefined()
    await wrapper.get('button').trigger('click')
    expect(clicks).toBe(0)
  })

  it('swaps the icon for a spinner while loading', () => {
    const wrapper = iconButton({ loading: true })
    expect(wrapper.get('button').attributes('aria-busy')).toBe('true')
    expect(wrapper.get('svg').classes()).toContain('animate-spin')
  })

  it('shows the label as a tooltip when focused with the keyboard', async () => {
    const wrapper = iconButton()
    await wrapper.get('button').trigger('focus')
    await new Promise((resolve) => setTimeout(resolve, 400))
    expect(document.body.textContent).toContain('Edit')
    expect(document.body.querySelector('[role="tooltip"]')?.textContent).toContain('Edit')
  })

  it('shows no tooltip when it is told not to, and is still named by its aria-label', async () => {
    const wrapper = iconButton({ tooltip: false })
    await wrapper.get('button').trigger('focus')
    await new Promise((resolve) => setTimeout(resolve, 400))
    expect(document.body.querySelector('[role="tooltip"]')).toBeNull()
    expect(wrapper.get('button').attributes('aria-label')).toBe('Edit')
  })
})
