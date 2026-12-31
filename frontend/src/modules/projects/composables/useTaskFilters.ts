import { computed } from 'vue'
import { useFilterText } from '@/composables/useFilterText'
import { useTableQuery } from '@/composables/useTableQuery'
import { TASK_PRIORITIES, TASK_STATUSES } from '@/modules/projects/types'

// filter[sprint_id] of the API for the tasks in no sprint.
export const BACKLOG = 'none'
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

  return { query, text, setText, filters, listParams, filtered: computed(() => Object.keys(filters.value).length > 0), reset }
}

export type TaskFilters = ReturnType<typeof useTaskFilters>
