import { Accessibility, PointerActivationConstraints, PointerSensor, type DragDropManagerInput } from '@dnd-kit/dom'
import { useDroppable } from '@dnd-kit/vue'
import { useSortable } from '@dnd-kit/vue/sortable'
import type { Ref } from 'vue'

// The only files that know the drag library are this one and BoardDragArea. It follows the pointer, scrolls and draws the
// lifted card; the order of the cards stays with the board, so the library is kept from moving elements itself: left to it,
// a drag given up over another column leaves the card there. The keyboard and what a screen reader hears are the board's too.
export const CARD = 'card'
export const COLUMN = 'column'

// Parts of a card that are pressed, not dragged, carry this attribute.
const NO_DRAG = '[data-no-drag]'

// A mouse lifts a card once it moves; a finger has to rest on it first, so that swiping still scrolls.
export const sensors: DragDropManagerInput['sensors'] = [
  PointerSensor.configure({
    activationConstraints: (event) =>
      event.pointerType === 'touch' ? [new PointerActivationConstraints.Delay({ value: 250, tolerance: 8 })] : [new PointerActivationConstraints.Distance({ value: 5 })],
    preventActivation: (event) => event.target instanceof Element && event.target.closest(NO_DRAG) !== null,
  }),
]

export const plugins: DragDropManagerInput['plugins'] = (defaults) => defaults.filter((plugin) => plugin !== Accessibility)

interface DragCard {
  id: () => string
  index: () => number
  column: () => string
  fixed: () => boolean
  element: Ref<HTMLElement | null>
}

export function useDragCard({ id, index, column, fixed, element }: DragCard): void {
  useSortable({ id, index, group: column, type: CARD, accept: CARD, element, disabled: () => ({ draggable: fixed(), droppable: false }), plugins: [] })
}

// Under the cards: a column is only aimed at where it has none.
export function useDropColumn(id: () => string, element: Ref<HTMLElement | null>): void {
  useDroppable({ id, element, type: COLUMN, accept: CARD, collisionPriority: -1 })
}
