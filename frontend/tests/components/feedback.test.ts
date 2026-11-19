import { mount, type VueWrapper } from '@vue/test-utils'
import { Users } from 'lucide-vue-next'
import { h, nextTick } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ConfirmDialog from '@/components/feedback/ConfirmDialog.vue'
import ConfirmHost from '@/components/feedback/ConfirmHost.vue'
import LoadingOverlay from '@/components/feedback/LoadingOverlay.vue'
import ToastContainer from '@/components/feedback/ToastContainer.vue'
import EmptyState from '@/components/data-display/EmptyState.vue'
import { cancelPendingConfirm, confirm } from '@/composables/useConfirm'
import { MAX_TOASTS, TOAST_DURATIONS, useToast } from '@/composables/useToast'
import { router } from '@/app/router'
import { i18n } from '@/i18n'

const mounted: VueWrapper[] = []
const flush = () => new Promise((resolve) => setTimeout(resolve, 20))
const body = () => document.body
const alertDialog = () => body().querySelector('[role="alertdialog"]')
const buttonByText = (text: string) => [...body().querySelectorAll<HTMLButtonElement>('button')].find((button) => button.textContent?.trim() === text)

// reka-ui only reacts to Escape in jsdom after a pointer press inside the layer (see overlays.test.ts).
async function escape(): Promise<void> {
  body().querySelector('[data-dismissable-layer]')?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', button: 0 }))
  await flush()
  window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }))
  await flush()
}

afterEach(() => {
  cancelPendingConfirm()
  useToast().clear()
  mounted.splice(0).forEach((wrapper) => wrapper.unmount())
  document.body.innerHTML = ''
  vi.useRealTimers()
})

describe('ConfirmDialog', () => {
  function dialog(props: Record<string, unknown> = {}) {
    const wrapper = mount(ConfirmDialog, { props: { open: true, title: 'Xoá nhân viên?', message: 'Không thể hoàn tác.', confirmLabel: 'Xoá', cancelLabel: 'Huỷ', ...props }, attachTo: document.body })
    mounted.push(wrapper)
    return wrapper
  }

  it('is an alert dialog named by its title and described by its message', async () => {
    dialog()
    await flush()
    const element = alertDialog()
    expect(element).not.toBeNull()
    expect(body().querySelector(`#${element?.getAttribute('aria-labelledby')}`)?.textContent).toBe('Xoá nhân viên?')
    expect(body().querySelector(`#${element?.getAttribute('aria-describedby')}`)?.textContent).toBe('Không thể hoàn tác.')
  })

  it('shows nothing while closed', async () => {
    dialog({ open: false })
    await flush()
    expect(alertDialog()).toBeNull()
  })

  it('puts the focus on the safe answer (cancel), not on the destructive one', async () => {
    dialog({ danger: true })
    await flush()
    expect(document.activeElement?.textContent?.trim()).toBe('Huỷ')
  })

  it('emits confirm from the confirm button and cancel from the cancel button', async () => {
    const wrapper = dialog()
    await flush()
    buttonByText('Xoá')?.click()
    buttonByText('Huỷ')?.click()
    await flush()
    expect(wrapper.emitted('confirm')).toHaveLength(1)
    expect(wrapper.emitted('cancel')).toHaveLength(1)
  })

  it('cancels on Escape', async () => {
    const wrapper = dialog()
    await flush()
    await escape()
    expect(wrapper.emitted('cancel')).toHaveLength(1)
    expect(wrapper.emitted('confirm')).toBeUndefined()
  })

  it('is not dismissed by a click on the backdrop', async () => {
    const wrapper = dialog()
    await flush()
    body().querySelector('.bg-overlay')?.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'mouse', button: 0 }))
    await flush()
    expect(wrapper.emitted('cancel')).toBeUndefined()
    expect(alertDialog()).not.toBeNull()
  })

  it.each([
    [true, 'bg-danger'],
    [false, 'bg-primary'],
  ])('danger=%s colours the confirm button %s', async (danger, expected) => {
    dialog({ danger })
    await flush()
    expect(buttonByText('Xoá')?.className).toContain(expected)
  })

  it('shows the confirm button as busy and blocks the cancel button while loading', async () => {
    dialog({ loading: true })
    await flush()
    expect(buttonByText('Xoá')?.getAttribute('aria-busy')).toBe('true')
    expect(buttonByText('Huỷ')?.hasAttribute('disabled')).toBe(true)
  })

  it('works without a message', async () => {
    dialog({ message: undefined })
    await flush()
    expect(alertDialog()?.getAttribute('aria-describedby')).toBeNull()
  })
})

describe('useConfirm with ConfirmHost (the replacement for window.confirm)', () => {
  function host() {
    const wrapper = mount(ConfirmHost, { global: { plugins: [i18n] }, attachTo: document.body })
    mounted.push(wrapper)
    return wrapper
  }

  it('shows nothing until something is asked', async () => {
    host()
    await flush()
    expect(alertDialog()).toBeNull()
  })

  it('resolves true when confirmed', async () => {
    host()
    const answer = confirm({ title: 'Xoá?', confirmLabel: 'Xoá', cancelLabel: 'Thôi' })
    await flush()
    expect(alertDialog()).not.toBeNull()
    buttonByText('Xoá')?.click()
    await expect(answer).resolves.toBe(true)
    await flush()
    expect(alertDialog()).toBeNull()
  })

  it('resolves false when cancelled', async () => {
    host()
    const answer = confirm({ title: 'Xoá?' })
    await flush()
    buttonByText('Huỷ')?.click()
    await expect(answer).resolves.toBe(false)
  })

  it('resolves false on Escape', async () => {
    host()
    const answer = confirm({ title: 'Xoá?' })
    await flush()
    await escape()
    await expect(answer).resolves.toBe(false)
  })

  it('uses the default Vietnamese labels when none are given', async () => {
    host()
    void confirm({ title: 'Xoá?' })
    await flush()
    expect(buttonByText('Xác nhận')).toBeDefined()
    expect(buttonByText('Huỷ')).toBeDefined()
  })

  it('makes a destructive question red', async () => {
    host()
    void confirm({ title: 'Xoá?', danger: true, confirmLabel: 'Xoá' })
    await flush()
    expect(buttonByText('Xoá')?.className).toContain('bg-danger')
  })

  it('answers the older question "no" when a newer one is asked, so no promise is left hanging', async () => {
    host()
    const first = confirm({ title: 'Một?' })
    const second = confirm({ title: 'Hai?' })
    await expect(first).resolves.toBe(false)
    await flush()
    expect(alertDialog()?.textContent).toContain('Hai?')
    buttonByText('Xác nhận')?.click()
    await expect(second).resolves.toBe(true)
  })

  it('answers "no" when the route changes (cancelPendingConfirm)', async () => {
    host()
    const answer = confirm({ title: 'Xoá?' })
    await flush()
    cancelPendingConfirm()
    await expect(answer).resolves.toBe(false)
    await flush()
    expect(alertDialog()).toBeNull()
  })

  it('answers "no" when the user navigates to another page', async () => {
    await router.push('/')
    const answer = confirm({ title: 'Xoá?' })
    await router.push('/playground')
    await expect(answer).resolves.toBe(false)
    await router.push('/')
  })

  it('answers "no" when the host goes away while a question is open', async () => {
    const wrapper = host()
    const answer = confirm({ title: 'Xoá?' })
    await flush()
    wrapper.unmount()
    await expect(answer).resolves.toBe(false)
  })

  it('does nothing when there is no open question', () => {
    expect(() => cancelPendingConfirm()).not.toThrow()
  })
})

describe('useToast', () => {
  it('adds a toast of each kind with its default time', () => {
    const toast = useToast()
    toast.success('a')
    toast.error('b')
    toast.warning('c')
    toast.info('d')
    expect(toast.toasts.value.map((item) => [item.variant, item.duration])).toEqual([
      ['success', TOAST_DURATIONS.success],
      ['error', TOAST_DURATIONS.error],
      ['warning', TOAST_DURATIONS.warning],
      ['info', TOAST_DURATIONS.info],
    ])
  })

  it('keeps errors on screen longest', () => {
    expect(TOAST_DURATIONS.error).toBeGreaterThan(TOAST_DURATIONS.warning)
    expect(TOAST_DURATIONS.warning).toBeGreaterThan(TOAST_DURATIONS.success)
  })

  it('takes a title and its own duration, and returns an id', () => {
    const toast = useToast()
    const id = toast.success('Đã lưu', { title: 'Xong', duration: 0 })
    expect(toast.toasts.value[0]).toMatchObject({ id, title: 'Xong', duration: 0 })
  })

  it('gives each toast its own id', () => {
    const toast = useToast()
    expect(toast.info('a')).not.toBe(toast.info('b'))
  })

  it('dismisses one and clears all', () => {
    const toast = useToast()
    const keep = toast.info('keep')
    const drop = toast.info('drop')
    toast.dismiss(drop)
    expect(toast.toasts.value.map((item) => item.id)).toEqual([keep])
    toast.clear()
    expect(toast.toasts.value).toHaveLength(0)
  })

  it('shows at most five, dropping the oldest first', () => {
    const toast = useToast()
    for (let index = 1; index <= MAX_TOASTS + 2; index++) toast.info(`m${index}`)
    expect(toast.toasts.value).toHaveLength(MAX_TOASTS)
    expect(toast.toasts.value[0]?.message).toBe('m3')
    expect(toast.toasts.value.at(-1)?.message).toBe(`m${MAX_TOASTS + 2}`)
  })
})

describe('ToastContainer', () => {
  beforeEach(() => vi.useFakeTimers())

  function container() {
    const wrapper = mount(ToastContainer, { props: { label: 'Thông báo', dismissLabel: 'Đóng thông báo' }, attachTo: document.body })
    mounted.push(wrapper)
    return wrapper
  }
  const items = (wrapper: VueWrapper) => wrapper.findAll('li')

  it('is a labelled region that sits above dialogs (z-60 over their z-50)', () => {
    const wrapper = container()
    expect(wrapper.get('section').attributes('aria-label')).toBe('Thông báo')
    expect(wrapper.get('section').classes()).toContain('z-60')
  })

  it('shows a message with an icon, hidden from assistive technology, and a dismiss button with a name', async () => {
    const wrapper = container()
    useToast().success('Đã lưu', { title: 'Xong' })
    await nextTick()
    const item = items(wrapper)[0]
    expect(item?.text()).toContain('Xong')
    expect(item?.text()).toContain('Đã lưu')
    expect(item?.get('svg').attributes('aria-hidden')).toBe('true')
    expect(item?.get('button').attributes('aria-label')).toBe('Đóng thông báo')
  })

  it.each([
    ['success', 'status', 'bg-success-soft'],
    ['info', 'status', 'bg-info-soft'],
    ['warning', 'alert', 'bg-warning-soft'],
    ['error', 'alert', 'bg-danger-soft'],
  ] as const)('%s is announced as %s and coloured %s', async (variant, role, expected) => {
    const wrapper = container()
    useToast()[variant]('x')
    await nextTick()
    expect(items(wrapper)[0]?.attributes('role')).toBeUndefined()
    expect(items(wrapper)[0]?.get('[role]').attributes('role')).toBe(role)
    expect(items(wrapper)[0]?.classes()).toContain(expected)
  })

  it('closes by itself after its time', async () => {
    const wrapper = container()
    useToast().success('x')
    await nextTick()
    vi.advanceTimersByTime(TOAST_DURATIONS.success - 1)
    await nextTick()
    expect(items(wrapper)).toHaveLength(1)
    vi.advanceTimersByTime(2)
    await nextTick()
    expect(items(wrapper)).toHaveLength(0)
  })

  it('stays until dismissed when its duration is 0', async () => {
    const wrapper = container()
    useToast().error('x', { duration: 0 })
    await nextTick()
    vi.advanceTimersByTime(60_000)
    await nextTick()
    expect(items(wrapper)).toHaveLength(1)
  })

  it('stops counting while the pointer is on it and continues with the time that was left', async () => {
    const wrapper = container()
    useToast().success('x')
    await nextTick()
    vi.advanceTimersByTime(3000)
    await items(wrapper)[0]?.trigger('mouseenter')
    vi.advanceTimersByTime(60_000)
    await nextTick()
    expect(items(wrapper)).toHaveLength(1)
    await items(wrapper)[0]?.trigger('mouseleave')
    vi.advanceTimersByTime(TOAST_DURATIONS.success - 3000 - 1)
    await nextTick()
    expect(items(wrapper)).toHaveLength(1)
    vi.advanceTimersByTime(2)
    await nextTick()
    expect(items(wrapper)).toHaveLength(0)
  })

  it('also stops counting while the keyboard focus is inside', async () => {
    const wrapper = container()
    useToast().success('x')
    await nextTick()
    await items(wrapper)[0]?.trigger('focusin')
    vi.advanceTimersByTime(60_000)
    await nextTick()
    expect(items(wrapper)).toHaveLength(1)
    await items(wrapper)[0]?.trigger('focusout')
    vi.advanceTimersByTime(TOAST_DURATIONS.success + 1)
    await nextTick()
    expect(items(wrapper)).toHaveLength(0)
  })

  it('closes when its dismiss button is pressed', async () => {
    const wrapper = container()
    useToast().error('x')
    useToast().info('y')
    await nextTick()
    await items(wrapper)[0]?.get('button').trigger('click')
    expect(items(wrapper)).toHaveLength(1)
    expect(items(wrapper)[0]?.text()).toContain('y')
  })

  it('shows toasts in the order they were raised', async () => {
    const wrapper = container()
    useToast().info('một')
    useToast().info('hai')
    await nextTick()
    expect(items(wrapper).map((item) => item.text())).toEqual([expect.stringContaining('một'), expect.stringContaining('hai')])
  })
})

describe('LoadingOverlay', () => {
  function overlay(active: boolean) {
    const wrapper = mount(LoadingOverlay, { props: { active, label: 'Đang tải' }, slots: { default: () => h('button', { type: 'button' }, 'Sửa') } })
    mounted.push(wrapper)
    return wrapper
  }

  it('shows only its content when it is not loading', () => {
    const wrapper = overlay(false)
    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    expect(wrapper.attributes('aria-busy')).toBeUndefined()
    expect(wrapper.find('[inert]').exists()).toBe(false)
  })

  it('covers just its own region, announces the label and is busy while loading', () => {
    const wrapper = overlay(true)
    expect(wrapper.attributes('aria-busy')).toBe('true')
    expect(wrapper.get('[role="status"]').text()).toBe('Đang tải')
    expect(wrapper.get('[role="status"]').classes()).toContain('absolute')
  })

  it('makes the content underneath inert, so it cannot be clicked or tabbed into', () => {
    const wrapper = overlay(true)
    expect(wrapper.get('[inert]').text()).toBe('Sửa')
  })

  it('follows the rounded corners of its container, so the cover does not stick out', () => {
    const wrapper = overlay(true)
    expect(wrapper.classes()).toContain('rounded-[inherit]')
    expect(wrapper.get('[role="status"]').classes()).toContain('rounded-[inherit]')
  })

  it('has a visible spinner that is hidden from assistive technology', () => {
    expect(overlay(true).get('svg').attributes('aria-hidden')).toBe('true')
  })
})

describe('EmptyState', () => {
  const state = (props: Record<string, unknown> = {}, slots: Record<string, () => unknown> = {}) => mount(EmptyState, { props: { title: 'Chưa có nhân viên', ...props }, slots: slots as never })

  it('shows the title and a default icon', () => {
    const wrapper = state()
    expect(wrapper.get('h3').text()).toBe('Chưa có nhân viên')
    expect(wrapper.get('svg').attributes('aria-hidden')).toBe('true')
  })

  it('shows a description when there is one', () => {
    expect(state({ description: 'Thêm người đầu tiên.' }).text()).toContain('Thêm người đầu tiên.')
    expect(state().find('p').exists()).toBe(false)
  })

  it('takes its own icon', () => {
    expect(state().get('svg').classes()).toContain('lucide-inbox')
    expect(state({ icon: Users }).get('svg').classes()).toContain('lucide-users')
  })

  it('shows the action only when it is given', () => {
    const wrapper = state({}, { action: () => h('button', { type: 'button' }, 'Thêm') })
    expect(wrapper.get('button').text()).toBe('Thêm')
    expect(state().find('button').exists()).toBe(false)
  })
})
