import { mount, type VueWrapper } from '@vue/test-utils'
import { h } from 'vue'
import { afterEach, describe, expect, it } from 'vitest'
import BaseTooltip from '@/components/ui/BaseTooltip.vue'

const mounted: VueWrapper[] = []
function tooltip(props: Record<string, unknown> = {}) {
  const wrapper = mount(BaseTooltip, { props: { text: 'Hướng dẫn', delay: 0, ...props }, slots: { default: () => h('button', { type: 'button' }, 'Mở') }, attachTo: document.body })
  mounted.push(wrapper)
  return wrapper
}
const wait = () => new Promise((resolve) => setTimeout(resolve, 30))

afterEach(() => {
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
})

describe('BaseTooltip', () => {
  it('renders the trigger itself, with nothing extra around it', () => {
    const wrapper = tooltip()
    expect(wrapper.get('button').text()).toBe('Mở')
    expect(document.body.querySelector('[role="tooltip"]')).toBeNull()
  })

  it('shows its text when the trigger gets keyboard focus', async () => {
    const wrapper = tooltip()
    await wrapper.get('button').trigger('focus')
    await wait()
    expect(document.body.querySelector('[role="tooltip"]')?.textContent).toContain('Hướng dẫn')
  })

  it('shows nothing when it is disabled', async () => {
    const wrapper = tooltip({ disabled: true })
    await wrapper.get('button').trigger('focus')
    await wait()
    expect(document.body.querySelector('[role="tooltip"]')).toBeNull()
  })

  it('describes the trigger with the tooltip while it is open', async () => {
    const wrapper = tooltip()
    await wrapper.get('button').trigger('focus')
    await wait()
    expect(wrapper.get('button').attributes('aria-describedby')).toBeTruthy()
  })

  it('hides again on blur', async () => {
    const wrapper = tooltip()
    await wrapper.get('button').trigger('focus')
    await wait()
    await wrapper.get('button').trigger('blur')
    await wait()
    expect(document.body.querySelector('[role="tooltip"]')).toBeNull()
  })

  it('hides on Escape', async () => {
    const wrapper = tooltip()
    await wrapper.get('button').trigger('focus')
    await wait()
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
    await wait()
    expect(document.body.querySelector('[role="tooltip"]')).toBeNull()
  })
})
