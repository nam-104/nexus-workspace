import { mount, type VueWrapper } from '@vue/test-utils'
import { Pencil } from 'lucide-vue-next'
import { defineComponent, h, ref } from 'vue'
import { afterEach, describe, expect, it } from 'vitest'
import BaseDialog from '@/components/ui/BaseDialog.vue'
import BaseDrawer from '@/components/ui/BaseDrawer.vue'
import BaseDropdown from '@/components/ui/BaseDropdown.vue'

const mounted: VueWrapper[] = []
const flush = () => new Promise((resolve) => setTimeout(resolve, 20))
const body = () => document.body

afterEach(() => {
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
  document.body.removeAttribute('style')
})

// A parent that owns the open state and has a button that opens the overlay, like real use.
function host(overlay: typeof BaseDialog | typeof BaseDrawer, props: Record<string, unknown> = {}) {
  const Host = defineComponent({
    setup() {
      const open = ref(false)
      return () =>
        h('div', [
          h('button', { id: 'opener', type: 'button', onClick: () => (open.value = true) }, 'Open'),
          h(overlay as never, { open: open.value, 'onUpdate:open': (value: boolean) => (open.value = value), title: 'Tiêu đề', closeLabel: 'Đóng', ...props }, { default: () => h('input', { id: 'inside' }), footer: () => h('button', { type: 'button' }, 'Lưu') }),
        ])
    },
  })
  const wrapper = mount(Host, { attachTo: document.body })
  mounted.push(wrapper)
  return wrapper
}

const opener = () => document.getElementById('opener') as HTMLButtonElement
async function openIt(wrapper: VueWrapper) {
  await wrapper.get('#opener').trigger('click')
  await flush()
}
// reka-ui listens for Escape on the window, and in jsdom only after the first pointer press inside the layer (as a real
// user would have made one to reach it), so the helper presses first.
const escape = async () => {
  body().querySelector('[data-dismissable-layer]')?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', button: 0 }))
  await flush()
  window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
  await flush()
}
const dialog = () => body().querySelector('[role="dialog"]')

describe.each([
  ['BaseDialog', BaseDialog],
  ['BaseDrawer', BaseDrawer],
] as const)('%s', (_name, overlay) => {
  it('is closed until it is opened', () => {
    host(overlay)
    expect(dialog()).toBeNull()
  })

  it('opens as a dialog named by its title', async () => {
    const wrapper = host(overlay)
    await openIt(wrapper)
    const element = dialog()
    expect(element).not.toBeNull()
    expect(body().querySelector(`#${element?.getAttribute('aria-labelledby')}`)?.textContent).toBe('Tiêu đề')
  })

  it('describes itself when it has a description', async () => {
    const wrapper = host(overlay, { description: 'Mô tả ngắn' })
    await openIt(wrapper)
    expect(body().querySelector(`#${dialog()?.getAttribute('aria-describedby')}`)?.textContent).toBe('Mô tả ngắn')
  })

  it('shows the content and the footer', async () => {
    const wrapper = host(overlay)
    await openIt(wrapper)
    expect(body().querySelector('#inside')).not.toBeNull()
    expect(dialog()?.textContent).toContain('Lưu')
  })

  it('has a close button with an accessible name that closes it', async () => {
    const wrapper = host(overlay)
    await openIt(wrapper)
    const close = body().querySelector<HTMLButtonElement>('button[aria-label="Đóng"]')
    expect(close).not.toBeNull()
    close?.click()
    await flush()
    expect(dialog()).toBeNull()
  })

  it('shows no tooltip on the close button, or its focus would take the first Escape', async () => {
    const wrapper = host(overlay)
    await openIt(wrapper)
    const close = body().querySelector<HTMLButtonElement>('button[aria-label="Đóng"]')
    close?.dispatchEvent(new FocusEvent('focus'))
    await new Promise((resolve) => setTimeout(resolve, 400))
    expect(body().querySelector('[role="tooltip"]')).toBeNull()
  })

  it('closes on Escape and hands the focus back to what opened it', async () => {
    const wrapper = host(overlay)
    opener().focus()
    await openIt(wrapper)
    await escape()
    expect(dialog()).toBeNull()
    expect(document.activeElement).toBe(opener())
  })

  it('moves the focus inside when it opens', async () => {
    const wrapper = host(overlay)
    await openIt(wrapper)
    expect(dialog()?.contains(document.activeElement)).toBe(true)
  })

  it('puts a backdrop behind it', async () => {
    const wrapper = host(overlay)
    await openIt(wrapper)
    expect(body().querySelector('.bg-overlay')).not.toBeNull()
  })

  it('stays above the page and below the toasts (z-50 under z-60)', async () => {
    const wrapper = host(overlay)
    await openIt(wrapper)
    expect(dialog()?.className).toContain('z-50')
  })

  it('has a visible border so a dark theme still shows its edge', async () => {
    const wrapper = host(overlay)
    await openIt(wrapper)
    expect(dialog()?.className).toContain('border-line')
  })
})

describe('BaseDialog specifics', () => {
  it('closes on a click on the backdrop', async () => {
    const wrapper = host(BaseDialog)
    await openIt(wrapper)
    body().querySelector('.bg-overlay')?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', button: 0 }))
    await flush()
    body().querySelector('.bg-overlay')?.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    await flush()
    expect(dialog()).toBeNull()
  })

  it('can ignore the backdrop (closeOnOverlay off) but still closes on Escape', async () => {
    const wrapper = host(BaseDialog, { closeOnOverlay: false })
    await openIt(wrapper)
    body().querySelector('.bg-overlay')?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', button: 0 }))
    await flush()
    expect(dialog()).not.toBeNull()
    await escape()
    expect(dialog()).toBeNull()
  })

  it('is held open when it is not dismissible: no Escape, no backdrop click, no close button', async () => {
    const wrapper = host(BaseDialog, { dismissible: false })
    await openIt(wrapper)
    expect(body().querySelector('button[aria-label="Đóng"]')).toBeNull()
    body().querySelector('.bg-overlay')?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', button: 0 }))
    await flush()
    body().querySelector('.bg-overlay')?.dispatchEvent(new MouseEvent('click', { bubbles: true }))
    await flush()
    expect(dialog()).not.toBeNull()
    // A real key press can be cancelled; the shared helper's event cannot, which would hide what is tested here.
    body().querySelector('[data-dismissable-layer]')?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', button: 0 }))
    await flush()
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }))
    await flush()
    expect(dialog()).not.toBeNull()
  })

  it.each([
    ['sm', 'max-w-sm'],
    ['md', 'max-w-lg'],
    ['lg', 'max-w-2xl'],
  ])('%s size', async (size, expected) => {
    const wrapper = host(BaseDialog, { size })
    await openIt(wrapper)
    expect(dialog()?.className).toContain(expected)
  })

  it('locks the page scroll while it is open and releases it after', async () => {
    const wrapper = host(BaseDialog)
    await openIt(wrapper)
    expect(document.body.style.overflow).toBe('hidden')
    await escape()
    await new Promise((resolve) => setTimeout(resolve, 100))
    expect(document.body.style.overflow).not.toBe('hidden')
  })
})

describe('BaseDrawer specifics', () => {
  it.each([
    ['left', 'left-0'],
    ['right', 'right-0'],
  ])('comes from the %s edge', async (side, expected) => {
    const wrapper = host(BaseDrawer, { side })
    await openIt(wrapper)
    expect(dialog()?.className).toContain(expected)
    expect(dialog()?.getAttribute('data-side')).toBe(side)
  })

  it('comes from the right by default', async () => {
    const wrapper = host(BaseDrawer)
    await openIt(wrapper)
    expect(dialog()?.getAttribute('data-side')).toBe('right')
  })
})

describe('BaseDropdown', () => {
  const items = [
    { value: 'view', label: 'Xem' },
    { value: 'edit', label: 'Sửa', icon: Pencil },
    { value: 'lock', label: 'Khoá', disabled: true },
    { value: 'delete', label: 'Xoá', danger: true },
  ]

  function dropdown() {
    const wrapper = mount(BaseDropdown, { props: { items }, slots: { default: () => h('button', { type: 'button', 'aria-label': 'Menu' }, 'Mở') }, attachTo: document.body })
    mounted.push(wrapper)
    return wrapper
  }

  const menuItems = () => [...body().querySelectorAll<HTMLElement>('[role="menuitem"]')]
  async function open(wrapper: VueWrapper) {
    await wrapper.get('button').trigger('keydown', { key: 'Enter' })
    await flush()
  }

  it('is closed until it is opened, and the trigger says it has a menu', () => {
    const wrapper = dropdown()
    expect(body().querySelector('[role="menu"]')).toBeNull()
    expect(wrapper.get('button').attributes('aria-haspopup')).toBe('menu')
  })

  it('opens from the keyboard with every item', async () => {
    const wrapper = dropdown()
    await open(wrapper)
    expect(menuItems().map((item) => item.textContent?.trim())).toEqual(['Xem', 'Sửa', 'Khoá', 'Xoá'])
  })

  it('marks the disabled item and colours the dangerous one', async () => {
    const wrapper = dropdown()
    await open(wrapper)
    expect(menuItems()[2]?.getAttribute('aria-disabled')).toBe('true')
    expect(menuItems()[3]?.className).toContain('text-danger-ink')
  })

  it('shows an icon, hidden from assistive technology, where an item has one', async () => {
    const wrapper = dropdown()
    await open(wrapper)
    expect(menuItems()[1]?.querySelector('svg')?.getAttribute('aria-hidden')).toBe('true')
    expect(menuItems()[0]?.querySelector('svg')).toBeNull()
  })

  it('emits the value of the item that is chosen and closes', async () => {
    const wrapper = dropdown()
    await open(wrapper)
    menuItems()[1]?.click()
    await flush()
    expect(wrapper.emitted('select')?.[0]).toEqual(['edit'])
    expect(body().querySelector('[role="menu"]')).toBeNull()
  })

  it('does not emit for a disabled item', async () => {
    const wrapper = dropdown()
    await open(wrapper)
    menuItems()[2]?.click()
    await flush()
    expect(wrapper.emitted('select')).toBeUndefined()
  })

  it('closes on Escape', async () => {
    const wrapper = dropdown()
    await open(wrapper)
    await escape()
    expect(body().querySelector('[role="menu"]')).toBeNull()
  })

  it('has a visible border and sits above the page', async () => {
    const wrapper = dropdown()
    await open(wrapper)
    const menu = body().querySelector('[role="menu"]')
    expect(menu?.className).toContain('border-line')
    expect(menu?.className).toContain('z-50')
  })
})
