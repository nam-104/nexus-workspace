import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { useCountdown } from '@/composables/useCountdown'

function host() {
  let countdown!: ReturnType<typeof useCountdown>
  const wrapper = mount(defineComponent({ setup: () => { countdown = useCountdown(); return () => h('div') } }))
  return { wrapper, countdown }
}

beforeEach(() => vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] }))
afterEach(() => vi.useRealTimers())

describe('useCountdown', () => {
  it('counts down in whole seconds and stops at zero', () => {
    const { countdown } = host()
    countdown.start(3)
    expect(countdown.seconds.value).toBe(3)
    vi.advanceTimersByTime(1000)
    expect(countdown.seconds.value).toBe(2)
    vi.advanceTimersByTime(5000)
    expect(countdown.seconds.value).toBe(0)
    expect(vi.getTimerCount()).toBe(0)
  })

  it('rounds a fraction up and treats a negative wait as none', () => {
    const { countdown } = host()
    countdown.start(1.2)
    expect(countdown.seconds.value).toBe(2)
    countdown.start(-5)
    expect(countdown.seconds.value).toBe(0)
    expect(vi.getTimerCount()).toBe(0)
  })

  it('starts over instead of running two timers', () => {
    const { countdown } = host()
    countdown.start(10)
    countdown.start(2)
    expect(vi.getTimerCount()).toBe(1)
    vi.advanceTimersByTime(2000)
    expect(countdown.seconds.value).toBe(0)
  })

  it('stops with the component', () => {
    const { wrapper, countdown } = host()
    countdown.start(10)
    wrapper.unmount()
    expect(vi.getTimerCount()).toBe(0)
  })
})
