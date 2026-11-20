import { beforeEach } from 'vitest'

// jsdom lacks a few browser APIs that reka-ui (Select, Tooltip) relies on.
class ResizeObserverStub {
  observe(): void {}
  unobserve(): void {}
  disconnect(): void {}
}
globalThis.ResizeObserver ??= ResizeObserverStub

const elementPrototype = window.HTMLElement.prototype
elementPrototype.scrollIntoView ??= () => {}
elementPrototype.hasPointerCapture ??= () => false
elementPrototype.setPointerCapture ??= () => {}
elementPrototype.releasePointerCapture ??= () => {}

// A workspace choice (sessionStorage) must not leak from one test into the next.
beforeEach(() => sessionStorage.clear())
