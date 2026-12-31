import type { Paginated } from '@/types/api'

const PAGE = 100
const MOST_PAGES = 10

// Every item of a list, page after page, for the choices of a select. Past the first thousand the rest is left out.
export async function readAll<Item>(list: (params: Record<string, string | number>) => Promise<Paginated<Item>>, sort: string): Promise<Item[]> {
  const all: Item[] = []
  for (let page = 1; page <= MOST_PAGES; page++) {
    const { data, meta } = await list({ page, per_page: PAGE, sort })
    all.push(...data)
    if (page * PAGE >= meta.total) break
  }
  return all
}
