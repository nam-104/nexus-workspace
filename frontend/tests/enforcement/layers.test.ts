import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// The layers of the screen, in z-index: a dialog or a drawer (50) is under the toasts (60) and the toasts under the question that
// asks the person to confirm (70). jsdom has no layout, so what covers what cannot be seen in a component test; the source says it.
const read = (path: string): string => readFileSync(resolve(__dirname, '../../src/components', path), 'utf8')
// Only what is in the template counts, not what a comment says about it.
const layers = (source: string): number[] => [...source.replace(/^\s*\/\/.*$/gm, '').matchAll(/\bz-(\d+)\b/g)].map((match) => Number(match[1]))

describe('the order of the layers', () => {
  const dialog = Math.max(...layers(read('ui/BaseDialog.vue')))
  const drawer = Math.max(...layers(read('ui/BaseDrawer.vue')))
  const toast = Math.max(...layers(read('feedback/ToastContainer.vue')))
  const confirm = layers(read('feedback/ConfirmDialog.vue'))

  it('puts the toasts above the dialogs and the drawers', () => {
    expect(toast).toBeGreaterThan(dialog)
    expect(toast).toBeGreaterThan(drawer)
  })

  it('puts the question above every dialog, drawer and toast, both its backdrop and its box, so it can be answered from inside a dialog', () => {
    expect(confirm.length).toBe(2)
    for (const layer of confirm) {
      expect(layer).toBeGreaterThan(dialog)
      expect(layer).toBeGreaterThan(drawer)
      expect(layer).toBeGreaterThan(toast)
    }
  })
})
