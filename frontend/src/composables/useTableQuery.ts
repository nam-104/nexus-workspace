import { computed } from 'vue'
import { useRoute, useRouter, type LocationQuery } from 'vue-router'
import { isValidSort } from '@/utils/tableSort'

// Page, page size, sort and filters of a list live in the URL, so F5, the back button and a shared link keep the
// context. Names follow the API (?filter[status]=ACTIVE&sort=-created_at&page=2&per_page=50), so the same values
// can be sent on as they are. A value that is missing or malformed falls back to its default, it never throws.
export const PER_PAGE_OPTIONS = [10, 20, 50, 100] as const
export const DEFAULT_PER_PAGE = 20

export interface TableQueryOptions {
  // The sort fields the API accepts; with no list, any sort in the URL is kept.
  sortable?: readonly string[]
  // The filter names the API accepts; with no list, any filter[...] in the URL is kept.
  filterable?: readonly string[]
  defaultSort?: string
  defaultPerPage?: number
}

const FILTER_KEY = /^filter\[(.+)\]$/

function first(query: LocationQuery, key: string): string | undefined {
  const value = query[key]
  const single = Array.isArray(value) ? value[0] : value
  return typeof single === 'string' ? single : undefined
}

function positiveInteger(value: string | undefined): number | null {
  return value !== undefined && /^[1-9][0-9]{0,8}$/.test(value) ? Number(value) : null
}

export function useTableQuery(options: TableQueryOptions = {}) {
  const route = useRoute()
  const router = useRouter()
  const defaultSort = options.defaultSort ?? ''
  const defaultPerPage = options.defaultPerPage ?? DEFAULT_PER_PAGE

  const page = computed(() => positiveInteger(first(route.query, 'page')) ?? 1)

  const perPage = computed(() => {
    const value = positiveInteger(first(route.query, 'per_page'))
    return value !== null && (PER_PAGE_OPTIONS as readonly number[]).includes(value) ? value : defaultPerPage
  })

  const sort = computed(() => {
    const value = first(route.query, 'sort')
    if (value === undefined || value === '') return defaultSort
    return options.sortable === undefined || isValidSort(value, options.sortable) ? value : defaultSort
  })

  // The text a person searched for ("?search=an"); the API matches it itself, so it goes on as typed (trimmed).
  const search = computed(() => first(route.query, 'search')?.trim() ?? '')

  const filters = computed(() => {
    const result: Record<string, string> = {}
    for (const key of Object.keys(route.query)) {
      const name = FILTER_KEY.exec(key)?.[1]
      const value = first(route.query, key)
      if (name === undefined || value === undefined || value === '') continue
      if (options.filterable === undefined || options.filterable.includes(name)) result[name] = value
    }
    return result
  })

  // What goes to the API: every value written out, so the request does not depend on the server's defaults.
  const apiParams = computed(() => {
    const params: Record<string, string | number> = { page: page.value, per_page: perPage.value }
    if (sort.value !== '') params.sort = sort.value
    if (search.value !== '') params.search = search.value
    for (const [name, value] of Object.entries(filters.value)) params[`filter[${name}]`] = value
    return params
  })

  // A filter outside the whitelist belongs to another view of the page (the tasks of a project next to its members).
  const isOwnFilter = (key: string): boolean => {
    const name = FILTER_KEY.exec(key)?.[1]
    return name !== undefined && (options.filterable === undefined || options.filterable.includes(name))
  }

  // Writes the next state to the URL. Defaults are left out, to keep links short, and keys the table does not own stay.
  function write(next: { page: number; perPage: number; sort: string; search: string; filters: Record<string, string> }) {
    const query: LocationQuery = {}
    for (const [key, value] of Object.entries(route.query)) {
      if (key !== 'page' && key !== 'per_page' && key !== 'sort' && key !== 'search' && !isOwnFilter(key)) query[key] = value
    }
    if (next.page !== 1) query.page = String(next.page)
    if (next.perPage !== defaultPerPage) query.per_page = String(next.perPage)
    if (next.sort !== defaultSort) query.sort = next.sort
    if (next.search !== '') query.search = next.search
    for (const [name, value] of Object.entries(next.filters)) {
      if (value !== '') query[`filter[${name}]`] = value
    }
    return router.push({ query })
  }

  const current = () => ({ page: page.value, perPage: perPage.value, sort: sort.value, search: search.value, filters: filters.value })

  // Anything that changes which rows are listed starts again from the first page.
  return {
    page,
    perPage,
    sort,
    search,
    filters,
    apiParams,
    setPage: (value: number) => write({ ...current(), page: Math.max(1, Math.floor(value)) }),
    setPerPage: (value: number) => write({ ...current(), perPage: value, page: 1 }),
    setSort: (value: string) => write({ ...current(), sort: value, page: 1 }),
    setSearch: (value: string) => write({ ...current(), search: value.trim(), page: 1 }),
    setFilter: (name: string, value: string | null) => {
      const next = { ...filters.value }
      if (value === null || value === '') delete next[name]
      else next[name] = value
      return write({ ...current(), filters: next, page: 1 })
    },
    reset: () => write({ page: 1, perPage: defaultPerPage, sort: defaultSort, search: '', filters: {} }),
  }
}
