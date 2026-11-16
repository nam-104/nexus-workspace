// The ?sort= syntax of the API (docs/architecture/api-conventions.md, mục 4): comma-separated fields, "-" for descending.
export type SortDirection = 'asc' | 'desc'

export interface SortTerm {
  field: string
  direction: SortDirection
}

export function parseSort(sort: string): SortTerm[] {
  return sort
    .split(',')
    .filter((part) => part !== '')
    .map((part) => (part.startsWith('-') ? { field: part.slice(1), direction: 'desc' } : { field: part, direction: 'asc' }))
}

export function directionOf(sort: string, field: string): SortDirection | null {
  return parseSort(sort).find((term) => term.field === field)?.direction ?? null
}

// True when every term is a field of the whitelist, named once, with at most one "-" in front.
export function isValidSort(sort: string, sortable: readonly string[]): boolean {
  const seen = new Set<string>()
  for (const part of sort.split(',')) {
    const field = part.startsWith('-') ? part.slice(1) : part
    if (field === '' || !sortable.includes(field) || seen.has(field)) return false
    seen.add(field)
  }
  return true
}

// One click on a column title: ascending, then descending, then back to the default order. The API reads an empty sort
// as "the default", so there is no "unsorted" state. When the default order already is the state the click would land
// on, it flips instead, or a column that is the default sort could never be reversed.
export function nextSort(sort: string, field: string, defaultSort: string): string {
  const direction = directionOf(sort, field)
  const next = direction === null ? field : direction === 'asc' ? `-${field}` : defaultSort
  return next === sort ? field : next
}
