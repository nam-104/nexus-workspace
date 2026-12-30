import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import BaseAvatar from '@/components/data-display/BaseAvatar.vue'
import BaseStatus from '@/components/data-display/BaseStatus.vue'
import BaseBadge from '@/components/ui/BaseBadge.vue'
import BaseSkeleton from '@/components/ui/BaseSkeleton.vue'
import { STATUS_VARIANT, statusVariant, type StatusVariant } from '@/types/status'
import vi from '@/locales/vi.json'

describe('BaseBadge', () => {
  it('renders its slot with the neutral look by default', () => {
    const wrapper = mount(BaseBadge, { slots: { default: 'New' } })
    expect(wrapper.text()).toBe('New')
    expect(wrapper.classes()).toContain('bg-surface-muted')
  })

  it.each([
    ['primary', 'border-primary'],
    ['success', 'bg-success-soft'],
    ['warning', 'bg-warning-soft'],
    ['danger', 'bg-danger-soft'],
    ['info', 'bg-info-soft'],
  ] as const)('%s variant', (variant, expected) => {
    expect(mount(BaseBadge, { props: { variant }, slots: { default: 'x' } }).classes()).toContain(expected)
  })
})

describe('BaseStatus', () => {
  const variants: StatusVariant[] = ['success', 'warning', 'danger', 'info', 'neutral']

  it.each(variants)('%s shows its label and a hidden icon, so colour is not the only signal', (variant) => {
    const wrapper = mount(BaseStatus, { props: { variant, label: 'Label' } })
    expect(wrapper.text()).toBe('Label')
    expect(wrapper.get('svg').attributes('aria-hidden')).toBe('true')
  })

  it('gives each variant its own icon and its own colour group', () => {
    const rendered = variants.map((variant) => mount(BaseStatus, { props: { variant, label: 'x' } }))
    expect(new Set(rendered.map((wrapper) => wrapper.get('svg').html())).size).toBe(5)
    expect(new Set(rendered.map((wrapper) => wrapper.classes().find((name) => name.startsWith('border-')))).size).toBe(5)
  })
})

describe('status variants', () => {
  it('map each business status to one variant', () => {
    expect(statusVariant('ACTIVE')).toBe('success')
    expect(statusVariant('INVITED')).toBe('info')
    expect(statusVariant('SUSPENDED')).toBe('warning')
    expect(statusVariant('TERMINATED')).toBe('danger')
    expect(statusVariant('INACTIVE')).toBe('neutral')
  })

  it('fall back to neutral for an unknown status', () => {
    expect(statusVariant('SOMETHING_NEW')).toBe('neutral')
  })

  it('cover every status the database allows', () => {
    const allowed = ['ACTIVE', 'SUSPENDED', 'PENDING', 'EXPIRED', 'INACTIVE', 'BLOCKED', 'LEAVE', 'TERMINATED', 'INVITED', 'PLANNED', 'ON_HOLD', 'COMPLETED', 'ARCHIVED']
    expect(allowed.filter((code) => !(code in STATUS_VARIANT))).toEqual([])
  })

  it('have a Vietnamese label for each status', () => {
    expect(Object.keys(STATUS_VARIANT).filter((code) => !(code in vi.status))).toEqual([])
  })
})

describe('BaseAvatar', () => {
  it('shows the initials of the first and last word', () => {
    expect(mount(BaseAvatar, { props: { name: 'Nguyễn Văn An' } }).text()).toBe('NA')
  })

  it('shows one initial for a single word and none for an empty name', () => {
    expect(mount(BaseAvatar, { props: { name: 'Minh' } }).text()).toBe('M')
    expect(mount(BaseAvatar, { props: { name: '   ' } }).text()).toBe('')
  })

  it('names the initials for assistive technology', () => {
    expect(mount(BaseAvatar, { props: { name: 'Lê Minh' } }).get('[role="img"]').attributes('aria-label')).toBe('Lê Minh')
  })

  it('shows the picture, with the name as alt text', () => {
    const wrapper = mount(BaseAvatar, { props: { name: 'Lê Minh', src: '/a.png' } })
    expect(wrapper.get('img').attributes('alt')).toBe('Lê Minh')
    expect(wrapper.find('[role="img"]').exists()).toBe(false)
  })

  it('falls back to the initials when the picture fails', async () => {
    const wrapper = mount(BaseAvatar, { props: { name: 'Lê Minh', src: '/missing.png' } })
    await wrapper.get('img').trigger('error')
    expect(wrapper.find('img').exists()).toBe(false)
    expect(wrapper.text()).toBe('LM')
  })

  it('tries a new picture after the previous one failed', async () => {
    const wrapper = mount(BaseAvatar, { props: { name: 'Lê Minh', src: '/missing.png' } })
    await wrapper.get('img').trigger('error')
    await wrapper.setProps({ src: '/new.png' })
    expect(wrapper.get('img').attributes('src')).toBe('/new.png')
  })

  it.each([
    ['sm', 'size-6'],
    ['md', 'size-8'],
    ['lg', 'size-10'],
  ] as const)('%s size', (size, expected) => {
    expect(mount(BaseAvatar, { props: { name: 'A', size } }).classes()).toContain(expected)
  })
})

describe('BaseSkeleton', () => {
  it('is hidden from assistive technology and pulses', () => {
    const wrapper = mount(BaseSkeleton)
    expect(wrapper.attributes('aria-hidden')).toBe('true')
    expect(wrapper.classes()).toContain('animate-pulse')
  })

  it.each([
    ['text', 'h-4'],
    ['block', 'rounded-lg'],
    ['circle', 'rounded-full'],
  ] as const)('%s shape', (shape, expected) => {
    expect(mount(BaseSkeleton, { props: { shape } }).classes()).toContain(expected)
  })

  it('takes a width and height', () => {
    const style = mount(BaseSkeleton, { props: { width: '60%', height: '3rem' } }).attributes('style')
    expect(style).toContain('width: 60%')
    expect(style).toContain('height: 3rem')
  })
})
