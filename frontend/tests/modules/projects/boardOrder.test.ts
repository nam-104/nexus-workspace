import { describe, expect, it } from 'vitest'
import { arrange, moveCard, orderOf, overCard, overColumn, placeOf, replaceCard, step, type BoardOrder } from '@/modules/projects/boardOrder'
import { board } from '../../support/projects'

const ORDER: BoardOrder = [
  { id: 'x', cards: ['a', 'b', 'c'] },
  { id: 'y', cards: ['d', 'e'] },
  { id: 'z', cards: [] },
]
const cards = (order: BoardOrder) => order.map((column) => column.cards.join(''))

describe('boardOrder: where a card goes', () => {
  it.each([
    ['a', 'c', false, ['bca', 'de', '']],
    ['c', 'a', true, ['cab', 'de', '']],
    ['a', 'd', false, ['bc', 'ade', '']],
    ['a', 'd', true, ['bc', 'dae', '']],
    ['a', 'e', true, ['bc', 'dea', '']],
    ['a', 'a', true, ['abc', 'de', '']],
    ['a', 'gone', true, ['abc', 'de', '']],
    ['gone', 'a', true, ['abc', 'de', '']],
  ])('%s over the card %s (lower half: %s)', (card, target, below, expected) => {
    expect(cards(overCard(ORDER, card, target, below))).toEqual(expected)
  })

  it.each([
    ['a', 'z', ['bc', 'de', 'a']],
    ['a', 'y', ['bc', 'dea', '']],
    ['a', 'x', ['bca', 'de', '']],
    ['a', 'gone', ['abc', 'de', '']],
  ])('%s over the free room of %s', (card, column, expected) => {
    expect(cards(overColumn(ORDER, card, column))).toEqual(expected)
  })

  it.each([
    ['b', 'up', ['bac', 'de', '']],
    ['b', 'down', ['acb', 'de', '']],
    ['a', 'up', ['abc', 'de', '']],
    ['c', 'down', ['abc', 'de', '']],
    ['b', 'right', ['ac', 'dbe', '']],
    ['c', 'right', ['ab', 'dec', '']],
    ['e', 'right', ['abc', 'd', 'e']],
    ['d', 'left', ['dabc', 'e', '']],
    ['a', 'left', ['abc', 'de', '']],
    ['gone', 'left', ['abc', 'de', '']],
  ] as const)('%s one step %s', (card, direction, expected) => {
    expect(cards(step(ORDER, card, direction))).toEqual(expected)
  })

  it('leaves the order it was given as it was', () => {
    step(ORDER, 'a', 'right')
    expect(cards(ORDER)).toEqual(['abc', 'de', ''])
    expect(placeOf(ORDER, 'e')).toEqual({ column: 1, index: 1 })
    expect(placeOf(ORDER, 'gone')).toBeNull()
  })
})

describe('boardOrder: the board', () => {
  const at = (value: ReturnType<typeof board>) => value.columns.map(({ total, tasks }) => `${total}:${tasks.map(({ id }) => id).join(',')}`)

  it.each([
    ['c-review', 't-7', ['1:t-3', '2:t-7,t-1', '9:t-9']],
    ['c-review', null, ['1:t-3', '2:t-1,t-7', '9:t-9']],
    ['c-done', 'not-loaded', ['1:t-3', '1:t-7', '10:t-9,t-1']],
    ['c-gone', null, ['2:t-1,t-3', '1:t-7', '9:t-9']],
  ])('puts a card in %s behind %s and counts it there', (column, after, expected) => {
    expect(at(moveCard(board(), 't-1', column, after))).toEqual(expected)
  })

  it('gives the card the status of its new column', () => {
    expect(moveCard(board(), 't-1', 'c-review', null).columns[1]!.tasks[0]).toMatchObject({ id: 't-1', column_id: 'c-review', status: 'IN_REVIEW' })
  })

  it('keeps a board that has no such card, and swaps one card for its newer self', () => {
    const now = board()
    expect(moveCard(now, 'gone', 'c-review', null)).toBe(now)
    const newer = { ...now.columns[1]!.tasks[0]!, board_version: 9 }
    expect(replaceCard(now, newer).columns.map(({ tasks }) => tasks.map((task) => task.board_version))).toEqual([[4, 4], [9], [4]])
    expect(at(arrange(now, orderOf(now)))).toEqual(at(now))
  })
})
