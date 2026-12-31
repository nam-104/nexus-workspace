import { computed, type Ref } from 'vue'
import { useFilterText } from '@/composables/useFilterText'
import { useTableQuery } from '@/composables/useTableQuery'
import { TASK_PRIORITIES, TASK_STATUSES, type Sprint } from '@/modules/projects/types'

// filter[sprint_id] of the API for the tasks in no sprint.
export const BACKLOG = 'none'
// The board opens on the running sprint, so there "every sprint" has to be said. The API does not know it, and to the list it
// is the same as no filter.
export const ALL_SPRINTS = 'all'
export const TASK_SORT = '-number'

const UUID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i
const oneOf = (values: readonly string[]) => (value: string) => values.includes(value)

// What the API takes for each filter; it refuses the whole list for anything else.
const VALID: Record<string, (value: string) => boolean> = {
  q: (value) => value.length <= 100,
  sprint_id: (value) => value === BACKLOG || UUID.test(value),
  status: oneOf(TASK_STATUSES),
  assignee_id: (value) => UUID.test(value),
  priority: oneOf(TASK_PRIORITIES),
}

// The filters of the tasks of a project, in the URL and shared by its list and its board. One that was mistyped in a link is
// left out rather than sent.
export function useTaskFilters() {
  const query = useTableQuery({ sortable: ['number', 'title', 'status', 'due_date'], filterable: Object.keys(VALID), defaultSort: TASK_SORT })
  const { text, clear } = useFilterText(query, 'q')

  const filters = computed<Record<string, string>>(() => Object.fromEntries(Object.entries(query.filters.value).filter(([name, value]) => VALID[name]?.(value))))
  const filterParams = computed(() => Object.fromEntries(Object.entries(filters.value).map(([name, value]) => [`filter[${name}]`, value])))
  const listParams = computed<Record<string, string | number>>(() => ({ page: query.page.value, per_page: query.perPage.value, sort: query.sort.value, ...filterParams.value }))

  function reset(): void {
    clear()
    void query.reset()
  }

  function setText(value: string): void {
    text.value = value
  }

  const set = (name: string, value: string | null) => void query.setFilter(name, value)

  return { query, text, setText, set, filters, listParams, filtered: computed(() => Object.keys(filters.value).length > 0), reset }
}

// The sprint a board shows for what the address says; undefined for every task.
export function sprintOnBoard(inAddress: string | undefined, sprints: readonly Sprint[]): string | undefined {
  if (inAddress === ALL_SPRINTS) return undefined
  if (inAddress !== undefined && VALID.sprint_id!(inAddress)) return inAddress
  return sprints.find(({ status }) => status === 'ACTIVE')?.id
}

// The same filters over the board, which starts from the running sprint when there is one.
export function useBoardFilters(sprints: Ref<readonly Sprint[]>) {
  const base = useTaskFilters()
  const filters = computed<Record<string, string>>(() => {
    const sprint = sprintOnBoard(base.query.filters.value.sprint_id, sprints.value)
    const others = Object.fromEntries(Object.entries(base.filters.value).filter(([name]) => name !== 'sprint_id'))
    return sprint === undefined ? others : { ...others, sprint_id: sprint }
  })
  const running = computed(() => sprintOnBoard(undefined, sprints.value))

  return {
    ...base,
    filters,
    boardParams: computed<Record<string, string>>(() => Object.fromEntries(Object.entries(filters.value).map(([name, value]) => [`filter[${name}]`, value]))),
    // Something was chosen, so there is something to reset; and something other than the sprint hides cards.
    filtered: computed(() => Object.keys(base.query.filters.value).length > 0),
    narrowed: computed(() => Object.keys(filters.value).some((name) => name !== 'sprint_id')),
    set: (name: string, value: string | null) => base.set(name, name === 'sprint_id' && value === null && running.value !== undefined ? ALL_SPRINTS : value),
  }
}

export type TaskFilters = Pick<ReturnType<typeof useTaskFilters>, 'text' | 'setText' | 'set' | 'filters' | 'filtered' | 'reset'>
