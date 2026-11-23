import { afterEach, describe, expect, it, vi } from 'vitest'
import { useOnline } from '@/composables/useOnline'

const set = (value: boolean) => vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(value)

afterEach(() => vi.restoreAllMocks())

describe('useOnline', () => {
  it('starts from what the browser says', () => {
    set(false)
    expect(useOnline().online.value).toBe(false)
    set(true)
    expect(useOnline().online.value).toBe(true)
  })

  it('follows the offline and online events of the window, for every user of it', () => {
    set(true)
    const first = useOnline()
    const second = useOnline()
    window.dispatchEvent(new Event('offline'))
    expect(first.online.value).toBe(false)
    expect(second.online.value).toBe(false)
    window.dispatchEvent(new Event('online'))
    expect(first.online.value).toBe(true)
  })
})
