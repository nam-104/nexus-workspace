import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import BaseButton from '@/components/ui/BaseButton.vue'

const button = (props: Record<string, unknown> = {}, slot = 'Save') => mount(BaseButton, { props, slots: { default: slot } })

describe('BaseButton', () => {
  it('renders its slot in a native button that does not submit forms by default', () => {
    const wrapper = button()
    expect(wrapper.element.tagName).toBe('BUTTON')
    expect(wrapper.text()).toBe('Save')
    expect(wrapper.attributes('type')).toBe('button')
  })

  it('can be a submit button', () => {
    expect(button({ type: 'submit' }).attributes('type')).toBe('submit')
  })

  it.each([
    ['primary', 'bg-primary'],
    ['secondary', 'border-line-strong'],
    ['danger', 'bg-danger'],
    ['ghost', 'bg-transparent'],
  ])('%s variant uses its token classes', (variant, expected) => {
    expect(button({ variant }).classes()).toContain(expected)
  })

  it('uses the danger contrast token for text on a danger button', () => {
    expect(button({ variant: 'danger' }).classes()).toContain('text-danger-contrast')
  })

  it.each([
    ['sm', 'h-8'],
    ['md', 'h-9'],
    ['lg', 'h-11'],
  ])('%s size', (size, expected) => {
    expect(button({ size }).classes()).toContain(expected)
  })

  it('is square when it only holds an icon', () => {
    const classes = button({ iconOnly: true, size: 'md' }).classes()
    expect(classes).toContain('size-9')
    expect(classes).not.toContain('px-4')
  })

  it('emits click', async () => {
    const wrapper = button()
    await wrapper.trigger('click')
    expect(wrapper.emitted('click')).toHaveLength(1)
  })

  it('does not emit click and is disabled when disabled', async () => {
    const wrapper = button({ disabled: true })
    expect(wrapper.attributes('disabled')).toBeDefined()
    await wrapper.trigger('click')
    expect(wrapper.emitted('click')).toBeUndefined()
  })

  it('is busy, inert and shows a spinner while loading, so it cannot be submitted twice', async () => {
    const wrapper = button({ loading: true })
    expect(wrapper.attributes('aria-busy')).toBe('true')
    expect(wrapper.attributes('disabled')).toBeDefined()
    expect(wrapper.find('svg[aria-hidden="true"]').exists()).toBe(true)
    await wrapper.trigger('click')
    expect(wrapper.emitted('click')).toBeUndefined()
  })

  it('has no busy state and no spinner when idle', () => {
    const wrapper = button()
    expect(wrapper.attributes('aria-busy')).toBeUndefined()
    expect(wrapper.find('svg').exists()).toBe(false)
  })

  it('shows keyboard focus with the shared focus style', () => {
    expect(button().classes()).toContain('focus-ring')
  })
})
