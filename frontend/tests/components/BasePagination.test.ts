import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it } from 'vitest'
import BasePagination from '@/components/data-display/BasePagination.vue'
import { i18n } from '@/i18n'

const mounted: Array<{ unmount: () => void }> = []

function make(props: { page: number; perPage: number; total: number; perPageOptions?: readonly number[] }) {
  const wrapper = mount(BasePagination, { props, global: { plugins: [i18n] }, attachTo: document.body })
  mounted.push(wrapper)
  return wrapper
}

type Wrapper = ReturnType<typeof make>

const flush = () => new Promise((resolve) => setTimeout(resolve, 0))
const listOptions = () => [...document.body.querySelectorAll<HTMLElement>('[role="option"]')]

async function open(wrapper: Wrapper): Promise<void> {
  await wrapper.get('[role="combobox"]').trigger('keydown', { key: 'Enter' })
  await flush()
}

function pick(text: string): void {
  listOptions()
    .find((item) => item.textContent?.trim() === text)
    ?.dispatchEvent(new PointerEvent('pointerup', { bubbles: true, pointerType: 'mouse', button: 0 }))
}

afterEach(() => {
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
})

const previous = (wrapper: Wrapper) => wrapper.get('button[aria-label="Trang trước"]')
const next = (wrapper: Wrapper) => wrapper.get('button[aria-label="Trang sau"]')

describe('BasePagination', () => {
  it('is a labelled navigation landmark', () => {
    expect(make({ page: 1, perPage: 20, total: 100 }).get('nav').attributes('aria-label')).toBe('Phân trang')
  })

  it('shows the range and the page out of the page count', () => {
    const wrapper = make({ page: 2, perPage: 20, total: 135 })
    expect(wrapper.text()).toContain('Hiển thị 21–40 trên 135')
    expect(wrapper.text()).toContain('Trang 2 / 7')
  })

  it('cuts the range at the total on the last page', () => {
    expect(make({ page: 7, perPage: 20, total: 135 }).text()).toContain('Hiển thị 121–135 trên 135')
  })

  it('shows one page and "no record" for an empty list', () => {
    const wrapper = make({ page: 1, perPage: 20, total: 0 })
    expect(wrapper.text()).toContain('Không có bản ghi')
    expect(wrapper.text()).toContain('Trang 1 / 1')
  })

  it('counts a partial last page as a page', () => {
    expect(make({ page: 1, perPage: 20, total: 21 }).text()).toContain('Trang 1 / 2')
    expect(make({ page: 1, perPage: 20, total: 20 }).text()).toContain('Trang 1 / 1')
  })

  it('announces the page change politely', () => {
    expect(make({ page: 1, perPage: 20, total: 50 }).get('[aria-live="polite"]').text()).toBe('Trang 1 / 3')
  })

  it('disables Previous on the first page and Next on the last', () => {
    const first = make({ page: 1, perPage: 20, total: 50 })
    expect(previous(first).attributes('disabled')).toBeDefined()
    expect(next(first).attributes('disabled')).toBeUndefined()
    const last = make({ page: 3, perPage: 20, total: 50 })
    expect(previous(last).attributes('disabled')).toBeUndefined()
    expect(next(last).attributes('disabled')).toBeDefined()
  })

  it('disables both with one page only', () => {
    const wrapper = make({ page: 1, perPage: 20, total: 5 })
    expect(previous(wrapper).attributes('disabled')).toBeDefined()
    expect(next(wrapper).attributes('disabled')).toBeDefined()
  })

  it('emits the previous and the next page', async () => {
    const wrapper = make({ page: 2, perPage: 20, total: 100 })
    await previous(wrapper).trigger('click')
    await next(wrapper).trigger('click')
    expect(wrapper.emitted('update:page')).toEqual([[1], [3]])
  })

  it('emits nothing from a disabled button', async () => {
    const wrapper = make({ page: 1, perPage: 20, total: 100 })
    await previous(wrapper).trigger('click')
    expect(wrapper.emitted('update:page')).toBeUndefined()
  })

  it('says the size in the select itself, and names the select for assistive technology only', async () => {
    const wrapper = make({ page: 1, perPage: 50, total: 500 })
    await flush()
    const select = wrapper.get('[role="combobox"]')
    expect(select.text()).toBe('50 / trang')
    const label = wrapper.get(`label[for="${select.attributes('id')}"]`)
    expect(label.text()).toBe('Số dòng mỗi trang')
    expect(label.classes()).toContain('sr-only')
    await open(wrapper)
    const chosen = listOptions().filter((item) => item.getAttribute('aria-selected') === 'true')
    expect(chosen.map((item) => item.textContent?.trim())).toEqual(['50 / trang'])
  })

  it('offers 10, 20, 50 and 100 by default', async () => {
    const wrapper = make({ page: 1, perPage: 20, total: 500 })
    await open(wrapper)
    expect(listOptions().map((item) => item.textContent?.trim())).toEqual(['10 / trang', '20 / trang', '50 / trang', '100 / trang'])
  })

  it('offers the sizes it is given', async () => {
    const wrapper = make({ page: 1, perPage: 5, total: 50, perPageOptions: [5, 15] })
    await open(wrapper)
    expect(listOptions().map((item) => item.textContent?.trim())).toEqual(['5 / trang', '15 / trang'])
  })

  it('emits the size as a number when another is chosen', async () => {
    const wrapper = make({ page: 3, perPage: 20, total: 500 })
    await open(wrapper)
    pick('50 / trang')
    await flush()
    expect(wrapper.emitted('update:perPage')).toEqual([[50]])
  })

  it('emits nothing when the current size is chosen again', async () => {
    const wrapper = make({ page: 3, perPage: 20, total: 500 })
    await open(wrapper)
    pick('20 / trang')
    await flush()
    expect(wrapper.emitted('update:perPage')).toBeUndefined()
  })
})
