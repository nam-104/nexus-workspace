// The shape of every list the API answers with (docs/architecture/api-conventions.md, mục 4).
export interface Paginated<T> {
  data: T[]
  meta: { current_page: number; per_page: number; total: number }
}
