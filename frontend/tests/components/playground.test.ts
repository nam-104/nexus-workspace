import { flushPromises, mount } from '@vue/test-utils'
import { h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { describe, expect, it } from 'vitest'
import PlaygroundPage from '@/app/pages/PlaygroundPage.vue'
import { i18n } from '@/i18n'
import { STATUS_VARIANT } from '@/types/status'

describe('playground page', () => {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { render: () => h('div') } }] })
  const wrapper = mount(PlaygroundPage, { global: { plugins: [i18n, router] }, attachTo: document.body })

  it('shows every shared component of the steps so far', () => {
    const headings = wrapper.findAll('h2').map((heading) => heading.text())
    expect(headings).toEqual(['Nút', 'Nút biểu tượng', 'Ô nhập', 'Lựa chọn', 'Huy hiệu và trạng thái', 'Ảnh đại diện', 'Khung chờ tải', 'Thẻ', 'Hộp thoại, ngăn kéo, menu', 'Hộp xác nhận', 'Thông báo nổi', 'Đang tải vùng nội dung', 'Bảng và phân trang', 'Trạng thái trống'])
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

  it('demonstrates the table with the first page of 53 people, sorted by name', () => {
    const table = wrapper.get('table')
    expect(table.findAll('tbody tr')).toHaveLength(20)
    expect(table.get('tbody th').text()).toBe('Nhân viên 01')
    expect(wrapper.text()).toContain('Trang 1 / 3')
    expect(wrapper.text()).toContain('Hiển thị 1–20 trên 53')
  })

  it('keeps the page, sort and filter of the table in the URL', async () => {
    await wrapper.get('button[aria-label="Trang sau"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ page: '2' })
    expect(wrapper.text()).toContain('Trang 2 / 3')
    expect(wrapper.get('tbody th').text()).toBe('Nhân viên 21')

    await wrapper.get('thead th:nth-child(3) button').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ sort: 'email' })
    expect(wrapper.text()).toContain('Trang 1 / 3')

    await router.push({ query: { 'filter[status]': 'ACTIVE' } })
    expect(wrapper.text()).toContain('Hiển thị 1–14 trên 14')
    expect(wrapper.findAll('tbody tr')).toHaveLength(14)
    await router.push({ query: {} })
  })

  it('switches the theme from the toolbar', async () => {
    await wrapper.get('button[aria-label="Giao diện tối"]').trigger('click')
    expect(document.documentElement.dataset.theme === 'dark' || localStorage.getItem('nexus.theme') === 'dark').toBe(true)
  })
})
