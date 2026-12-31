import type { Board, BoardTask } from '@/modules/projects/types'

// Where the cards of a board stand while one is moved, and what a move does to the board that was read. No drag library
// and no Vue in here: the pointer and the keyboard both go through these functions.
export type BoardOrder = readonly { readonly id: string; readonly cards: readonly string[] }[]

export interface CardPlace {
  column: number
  index: number
}

export type Direction = 'up' | 'down' | 'left' | 'right'

export const orderOf = (board: Board): BoardOrder => board.columns.map(({ id, tasks }) => ({ id, cards: tasks.map((task) => task.id) }))

export function placeOf(order: BoardOrder, card: string): CardPlace | null {
  for (const [column, { cards }] of order.entries()) {
    const index = cards.indexOf(card)
    if (index >= 0) return { column, index }
  }
  return null
}

// `index` counts the cards of the column without the one that moves.
export function put(order: BoardOrder, card: string, place: CardPlace): BoardOrder {
  const from = placeOf(order, card)
  if (from === null || (from.column === place.column && from.index === place.index)) return order
  return order.map((column, at) => {
    const cards = column.cards.filter((id) => id !== card)
    if (at === place.column) cards.splice(place.index, 0, card)
    return { id: column.id, cards }
  })
}

// Over another card: in its own column the card takes the place of that one; coming from another column it goes before or
// after it, depending on which half it is over.
export function overCard(order: BoardOrder, card: string, target: string, below: boolean): BoardOrder {
  const from = placeOf(order, card)
  const at = placeOf(order, target)
  if (from === null || at === null || card === target) return order
  return put(order, card, { column: at.column, index: at.index + (from.column !== at.column && below ? 1 : 0) })
}

// Over the room a column has left: behind its last card.
export function overColumn(order: BoardOrder, card: string, columnId: string): BoardOrder {
  const column = order.findIndex(({ id }) => id === columnId)
  if (column < 0) return order
  return put(order, card, { column, index: order[column]!.cards.filter((id) => id !== card).length })
}

// One key press: up and down by one card, left and right to the next column at the same height, or behind its last card.
export function step(order: BoardOrder, card: string, direction: Direction): BoardOrder {
  const from = placeOf(order, card)
  if (from === null) return order
  if (direction === 'up') return from.index === 0 ? order : put(order, card, { ...from, index: from.index - 1 })
  if (direction === 'down') return from.index === order[from.column]!.cards.length - 1 ? order : put(order, card, { ...from, index: from.index + 1 })
  const column = from.column + (direction === 'left' ? -1 : 1)
  const next = order[column]
  return next === undefined ? order : put(order, card, { column, index: Math.min(from.index, next.cards.length) })
}

export const findCard = (board: Board | undefined, card: string): BoardTask | undefined => board?.columns.flatMap(({ tasks }) => tasks).find(({ id }) => id === card)

// The board as an order has it: the same cards elsewhere, each column with as many more or fewer as came or went.
export function arrange(board: Board, order: BoardOrder): Board {
  const cards = new Map(board.columns.flatMap(({ tasks }) => tasks).map((task) => [task.id, task]))
  const lists = new Map(order.map((column) => [column.id, column.cards]))
  return {
    ...board,
    columns: board.columns.map((column) => {
      const tasks = (lists.get(column.id) ?? []).flatMap((id) => cards.get(id) ?? [])
      return { ...column, total: column.total + tasks.length - column.tasks.length, tasks }
    }),
  }
}

// The board once a card is put behind another one of the column (null: on top). It takes the status of the column.
export function moveCard(board: Board, card: string, columnId: string, afterId: string | null): Board {
  const column = board.columns.findIndex(({ id }) => id === columnId)
  const task = findCard(board, card)
  if (column < 0 || task === undefined) return board
  const others = board.columns[column]!.tasks.filter(({ id }) => id !== card)
  const after = others.findIndex(({ id }) => id === afterId)
  const index = afterId === null ? 0 : after < 0 ? others.length : after + 1
  return replaceCard(arrange(board, put(orderOf(board), card, { column, index })), { ...task, column_id: columnId, status: board.columns[column]!.status })
}

export function replaceCard(board: Board, task: BoardTask): Board {
  return { ...board, columns: board.columns.map((column) => (column.tasks.some(({ id }) => id === task.id) ? { ...column, tasks: column.tasks.map((old) => (old.id === task.id ? task : old)) } : column)) }
}
