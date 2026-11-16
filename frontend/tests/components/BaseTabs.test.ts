import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import BaseTabs from '@/components/ui/BaseTabs.vue'

const items = [
  { value: 'profile', label: 'Hồ sơ' },
  { value: 'contract', label: 'Hợp đồng' },
  { value: 'history', label: 'Lịch sử', disabled: true },
]

function tabs(modelValue = 'profile') {
  return mount(BaseTabs, {
    props: { items, modelValue, label: 'Thông tin nhân viên' },
    slots: { profile: 'Nội dung hồ sơ', contract: 'Nội dung hợp đồng', history: 'Nội dung lịch sử' },
    attachTo: document.body,
  })
}

describe('BaseTabs', () => {
  it('is a tab list named by its label', () => {
    const list = tabs().get('[role="tablist"]')
    expect(list.attributes('aria-label')).toBe('Thông tin nhân viên')
    expect(list.findAll('[role="tab"]').map((tab) => tab.text())).toEqual(['Hồ sơ', 'Hợp đồng', 'Lịch sử'])
  })

  it('selects the current tab and shows only its panel', () => {
    const wrapper = tabs('contract')
    const tabsList = wrapper.findAll('[role="tab"]')
    expect(tabsList.map((tab) => tab.attributes('aria-selected'))).toEqual(['false', 'true', 'false'])
    // The other panels stay in the DOM but are hidden.
    const visible = wrapper.findAll('[role="tabpanel"]').filter((panel) => !panel.element.hasAttribute('hidden'))
    expect(visible).toHaveLength(1)
    expect(visible[0]?.text()).toBe('Nội dung hợp đồng')
  })

  it('links each tab to its panel', () => {
    const wrapper = tabs()
    const tab = wrapper.get('[role="tab"][aria-selected="true"]')
    const panel = wrapper.get('[role="tabpanel"]:not([hidden])')
    expect(panel.attributes('aria-labelledby')).toBe(tab.attributes('id'))
  })

  it('emits the tab that is activated', async () => {
    const wrapper = tabs()
    await wrapper.findAll('[role="tab"]')[1]?.trigger('mousedown', { button: 0 })
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['contract'])
  })

  it('activates a tab when keyboard focus reaches it (the arrow keys move focus; Playwright covers them in 13.8)', async () => {
    const wrapper = tabs()
    ;(wrapper.findAll('[role="tab"]')[1]?.element as HTMLElement).focus()
    await new Promise((resolve) => setTimeout(resolve, 20))
    expect(wrapper.emitted('update:modelValue')?.[0]).toEqual(['contract'])
  })

  it('does not select a disabled tab', async () => {
    const wrapper = tabs()
    const disabled = wrapper.findAll('[role="tab"]')[2]
    expect(disabled?.attributes('disabled')).toBeDefined()
    await disabled?.trigger('mousedown', { button: 0 })
    expect(wrapper.emitted('update:modelValue')).toBeUndefined()
  })

  it('scrolls sideways only, with no vertical scrollbar from the overlapping underline', () => {
    const classes = tabs().get('[role="tablist"]').classes()
    expect(classes).toContain('overflow-x-auto')
    expect(classes).toContain('overflow-y-hidden')
  })

  it('marks the active tab with the primary colour', () => {
    expect(tabs().get('[role="tab"][aria-selected="true"]').classes()).toContain('data-[state=active]:border-primary')
  })
})
