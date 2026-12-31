import { keepPreviousData, useQuery, useQueryClient } from '@tanstack/vue-query'
import { computed, ref, toValue, type MaybeRefOrGetter } from 'vue'
import { findCard, moveCard, replaceCard } from '@/modules/projects/boardOrder'
import { TASKS } from '@/modules/projects/composables/useTasks'
import { projectsApi } from '@/modules/projects/services/projectsApi'
import { tasksApi } from '@/modules/projects/services/tasksApi'
import type { Board, BoardColumn } from '@/modules/projects/types'

type Params = Record<string, string>

// The board of a project: its columns with their first cards, more of a column on demand, and the moves of cards.
export function useBoard(projectId: MaybeRefOrGetter<string>, params: MaybeRefOrGetter<Params>, enabled: MaybeRefOrGetter<boolean>) {
  const client = useQueryClient()
  const key = computed(() => [...TASKS, toValue(projectId), 'board', toValue(params)])

  // How many pages of a column were opened, for each set of filters: reading the board again brings as many back.
  const depth = new Map<string, number>()
  const depthKey = (filters: Params, column: string): string => `${JSON.stringify(filters)} ${column}`
  const page = async (project: string, filters: Params, column: string, number: number, size: number) =>
    (await tasksApi.list({ ...filters, 'filter[project_id]': project, 'filter[column_id]': column, sort: 'position', per_page: size, page: number })).data
  // A card may have changed page between two requests.
  const append = (column: BoardColumn, more: BoardColumn['tasks']): BoardColumn => {
    const cards = new Map([...more, ...column.tasks].map((task) => [task.id, task]))
    return { ...column, tasks: [...new Set([...column.tasks, ...more].map(({ id }) => id))].map((id) => cards.get(id)!) }
  }

  async function read(project: string, filters: Params): Promise<Board> {
    const board = await projectsApi.board(project, filters)
    const columns = await Promise.all(
      board.columns.map(async (column) => {
        const pages = Math.min(depth.get(depthKey(filters, column.id)) ?? 1, Math.ceil(column.total / board.cards_per_column))
        const more = await Promise.all(Array.from({ length: Math.max(0, pages - 1) }, (_, at) => page(project, filters, column.id, at + 2, board.cards_per_column)))
        return append(column, more.flat())
      }),
    )
    return { ...board, columns }
  }

  const query = useQuery({
    queryKey: key,
    enabled: computed(() => toValue(enabled)),
    queryFn: () => read(toValue(projectId), toValue(params)),
    placeholderData: keepPreviousData,
  })

  const moving = ref(0)
  const loadingMore = ref<ReadonlySet<string>>(new Set())
  const failedMore = ref<ReadonlySet<string>>(new Set())
  const withId = (set: ReadonlySet<string>, id: string, on: boolean): ReadonlySet<string> => new Set(on ? [...set, id] : [...set].filter((other) => other !== id))

  // Pages are counted from the server's order, so none is asked for while a move is on its way.
  async function loadMore(columnId: string): Promise<void> {
    if (moving.value > 0 || loadingMore.value.has(columnId) || query.isPlaceholderData.value) return
    const [at, project, filters] = [key.value, toValue(projectId), toValue(params)]
    const size = client.getQueryData<Board>(at)?.cards_per_column
    if (size === undefined) return
    const next = (depth.get(depthKey(filters, columnId)) ?? 1) + 1
    loadingMore.value = withId(loadingMore.value, columnId, true)
    try {
      const more = await page(project, filters, columnId, next, size)
      depth.set(depthKey(filters, columnId), next)
      client.setQueryData<Board>(at, (board) => board && { ...board, columns: board.columns.map((column) => (column.id === columnId ? append(column, more) : column)) })
      failedMore.value = withId(failedMore.value, columnId, false)
    } catch {
      // Already announced by the shared hooks; the column offers to try again.
      failedMore.value = withId(failedMore.value, columnId, true)
    } finally {
      loadingMore.value = withId(loadingMore.value, columnId, false)
    }
  }

  // Moves go to the server one after the other, as each names the card it goes behind and the version of its own card.
  // When one is refused the board goes back to what it was before it, and the ones waiting behind it are dropped.
  let queue: Promise<unknown> = Promise.resolve()
  let round = 0

  // `shown` is called once the board has the card in its new place; the promise ends with the answer of the server.
  async function move(cardId: string, columnId: string, afterId: string | null, shown: () => void): Promise<void> {
    const at = key.value
    moving.value++
    const mine = round
    // An answer already on its way would put the card back for a moment.
    await client.cancelQueries({ queryKey: at, exact: true })
    const before = client.getQueryData<Board>(at)
    client.setQueryData<Board>(at, (board) => board && moveCard(board, cardId, columnId, afterId))
    shown()

    const job = queue.then(async () => {
      const card = findCard(client.getQueryData<Board>(at), cardId)
      if (mine !== round || card === undefined) return
      try {
        const moved = await tasksApi.move(cardId, { column_id: columnId, after_task_id: afterId, board_version: card.board_version })
        client.setQueryData<Board>(at, (board) => board && replaceCard(board, moved))
      } catch (error) {
        round++
        client.setQueryData(at, before)
        throw error
      }
    })
    queue = job.catch(() => undefined)
    try {
      await job
    } finally {
      moving.value--
      if (moving.value === 0) void client.invalidateQueries({ queryKey: TASKS })
    }
  }

  return { query, move, loadMore, loadingMore, failedMore, moving }
}
