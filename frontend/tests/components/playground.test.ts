import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import PlaygroundPage from '@/app/pages/PlaygroundPage.vue'
import { i18n } from '@/i18n'
import { STATUS_VARIANT } from '@/types/status'

describe('playground page', () => {
  const wrapper = mount(PlaygroundPage, { global: { plugins: [i18n] }, attachTo: document.body })

  it('shows every shared component of the steps so far', () => {
    const headings = wrapper.findAll('h2').map((heading) => heading.text())
    expect(headings).toEqual(['Nút', 'Nút biểu tượng', 'Ô nhập', 'Lựa chọn', 'Huy hiệu và trạng thái', 'Ảnh đại diện', 'Khung chờ tải', 'Thẻ', 'Hộp thoại, ngăn kéo, menu', 'Hộp xác nhận', 'Thông báo nổi', 'Đang tải vùng nội dung', 'Trạng thái trống'])
  })

  it('shows no untranslated key', () => {
    expect(wrapper.text()).not.toMatch(/\b(playground|status|theme)\.[A-Za-z]/)
  })

  it('shows every business status', () => {
    for (const code of Object.keys(STATUS_VARIANT)) {
      expect(wrapper.text()).toContain((i18n.global.messages.value.vi as { status: Record<string, string> }).status[code])
    }
  })

  it('gives every icon button an accessible name', () => {
    const icons = wrapper.findAll('button').filter((button) => button.text() === '' && button.find('svg').exists())
    expect(icons.length).toBeGreaterThan(5)
    for (const button of icons) expect(button.attributes('aria-label')).toBeTruthy()
  })

  it('switches the theme from the toolbar', async () => {
    await wrapper.get('button[aria-label="Giao diện tối"]').trigger('click')
    expect(document.documentElement.dataset.theme === 'dark' || localStorage.getItem('nexus.theme') === 'dark').toBe(true)
  })
})
