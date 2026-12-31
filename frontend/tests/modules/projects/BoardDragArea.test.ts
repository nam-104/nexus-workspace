import { DragDropProvider } from '@dnd-kit/vue'
import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import BoardDragArea from '@/modules/projects/components/board/BoardDragArea.vue'
import { CARD, COLUMN } from '@/modules/projects/components/board/useBoardDrag'

const area = () => {
  const wrapper = mount(BoardDragArea)
  const report = (event: string, detail: unknown) => wrapper.findComponent(DragDropProvider).vm.$emit(event as never, detail as never)
  return { wrapper, report }
}
const at = (y: number) => ({ center: { x: 0, y } })
const over = (target: unknown, y = 0) => ({ operation: { source: { id: 'a' }, target, shape: { current: at(y) } } })

describe('BoardDragArea', () => {
  it.each([
    ['the upper half', 90, false],
    ['the lower half', 110, true],
  ])('tells when the lifted card is over %s of another', (_, y, below) => {
    const { wrapper, report } = area()
    report('dragOver', over({ id: 'b', type: CARD, shape: at(100) }, y))
    expect(wrapper.emitted('overCard')).toEqual([['a', 'b', below]])
    expect(wrapper.emitted('overColumn')).toBeUndefined()
  })

  it('tells the column whose free room it is over, and nothing over itself or over nothing', () => {
    const { wrapper, report } = area()
    report('dragOver', over({ id: 'y', type: COLUMN }))
    report('dragOver', over({ id: 'a', type: CARD, shape: at(0) }))
    report('dragOver', over(null))
    expect(wrapper.emitted('overColumn')).toEqual([['a', 'y']])
    expect(wrapper.emitted('overCard')).toBeUndefined()
  })

  it('tells a drop from a drag given up', () => {
    const { wrapper, report } = area()
    report('dragEnd', { canceled: true })
    expect([wrapper.emitted('cancel'), wrapper.emitted('drop')]).toEqual([[[]], undefined])
    report('dragEnd', { canceled: false })
    expect(wrapper.emitted('drop')).toEqual([[]])
  })
})
